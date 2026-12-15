<?php
/**
 * For the full copyright and license information, please view the
 * docs/licenses/LICENSE.txt file that was distributed with this source code.
 */

declare(strict_types=1);

namespace PrestaShop\PrestaShop\Core\Module\CompatibilityCheck;

use PrestaShop\PrestaShop\Core\Module\Exception\ModuleCheckUnavailableException;
use Symfony\Component\Filesystem\Filesystem;
use Throwable;

/**
 * Directories of var/module-check, out of the live shop: one per check process, for its caches, its modules
 * directory, what it checks and what it found, and one per check for the module files it uses instead of the live
 * ones. Each has a random name, so checks never share anything.
 *
 * @internal
 */
final class ModuleCheckWorkspace
{
    private const CONTEXT_FILE = 'context.json';

    private const OUTCOME_FILE = 'outcome.json';

    private const ID_PATTERN = '/^[a-f0-9]{16}$/';

    /** Left behind by a killed process: far longer than any check */
    private const LIFETIME = 3600;

    /** Under the length cmd.exe accepts for one command line */
    private const MAX_COMMAND_LENGTH = 7000;

    private readonly Filesystem $filesystem;

    private readonly string $root;

    public function __construct(string $projectDir)
    {
        $this->filesystem = new Filesystem();
        $this->root = $projectDir . '/var/module-check';
    }

    /**
     * @param string[] $moduleNames
     * @param array<string, string> $stagedModules Files checked instead of the ones of the modules directory, by
     *                                             module name
     *
     * @throws ModuleCheckUnavailableException
     */
    public function create(array $moduleNames, array $stagedModules, string $liveModulesDir): ModuleCheckContext
    {
        $workspaceDir = $this->createDirectory();
        $liveModulesDir = rtrim($liveModulesDir, '/\\') . '/';
        try {
            $this->filesystem->mkdir($workspaceDir . '/cache');
            $modulesDir = $stagedModules === [] ? $liveModulesDir : $this->createModulesDir($workspaceDir . '/modules', $liveModulesDir, $stagedModules) . '/';
            $context = new ModuleCheckContext(
                $moduleNames,
                $stagedModules,
                $workspaceDir,
                $modulesDir,
                $liveModulesDir,
                defined('_PS_IN_TEST_') && _PS_IN_TEST_
            );
            $this->filesystem->dumpFile($workspaceDir . '/' . self::CONTEXT_FILE, json_encode($context->toArray(), JSON_THROW_ON_ERROR));
        } catch (Throwable $e) {
            $this->removeDirectory($workspaceDir);

            throw $e instanceof ModuleCheckUnavailableException ? $e : new ModuleCheckUnavailableException($e->getMessage(), 0, $e);
        }

        return $context;
    }

    public function readContext(string $workspaceId): ?ModuleCheckContext
    {
        if (preg_match(self::ID_PATTERN, $workspaceId) !== 1) {
            return null;
        }

        $workspaceDir = $this->root . '/' . $workspaceId;
        $context = ModuleCheckContext::fromArray($this->readJson($workspaceDir . '/' . self::CONTEXT_FILE));

        return $context !== null && $context->workspaceDir === $workspaceDir ? $context : null;
    }

    public function readOutcome(ModuleCheckContext $context): ?ModuleCheckOutcome
    {
        $data = $this->readJson($context->workspaceDir . '/' . self::OUTCOME_FILE);

        return $data === [] ? null : ModuleCheckOutcome::fromArray($data);
    }

    public function writeOutcome(ModuleCheckContext $context, ModuleCheckOutcome $outcome): void
    {
        // PHP messages may quote non UTF-8 bytes of a module file
        @file_put_contents($context->workspaceDir . '/' . self::OUTCOME_FILE, json_encode($outcome->toArray(), JSON_INVALID_UTF8_SUBSTITUTE));
    }

    public function remove(ModuleCheckContext $context): void
    {
        $this->removeDirectory($context->workspaceDir);
    }

    /**
     * @throws ModuleCheckUnavailableException
     */
    public function createDirectory(): string
    {
        $this->removeExpired();
        $directory = $this->root . '/' . bin2hex(random_bytes(8));
        try {
            $this->filesystem->mkdir($directory);
        } catch (Throwable $e) {
            throw new ModuleCheckUnavailableException($e->getMessage(), 0, $e);
        }

        return $directory;
    }

    /**
     * Only removes a directory created by createDirectory().
     */
    public function removeDirectory(string $directory): void
    {
        if (dirname($directory) !== $this->root || preg_match(self::ID_PATTERN, basename($directory)) !== 1) {
            return;
        }

        try {
            // The links first, one by one: a recursive removal could follow one and delete a live module
            $this->removeLinks($directory . '/modules');
            $this->filesystem->remove($directory);
        } catch (Throwable) {
            // A leftover only takes some disk space until it expires
        }
        // Only when no other check uses it
        @rmdir($this->root);
    }

    /**
     * The live modules, except the staged ones which replace them, linked rather than copied.
     *
     * @param array<string, string> $stagedModules
     *
     * @throws ModuleCheckUnavailableException
     */
    private function createModulesDir(string $modulesDir, string $liveModulesDir, array $stagedModules): string
    {
        $this->filesystem->mkdir($modulesDir);
        // A module directory may differ in case only: the filesystem may take both for the same one
        $replaced = array_change_key_case($stagedModules);
        $links = [];
        foreach (scandir($liveModulesDir) ?: [] as $entry) {
            if (str_starts_with($entry, '.') || isset($replaced[strtolower($entry)])) {
                continue;
            }
            $path = $liveModulesDir . $entry;
            if (is_dir($path)) {
                $links[$modulesDir . '/' . $entry] = $path;
            } else {
                // index.php
                $this->filesystem->copy($path, $modulesDir . '/' . $entry);
            }
        }
        foreach ($stagedModules as $moduleName => $path) {
            $links[$modulesDir . '/' . $moduleName] = $path;
        }
        $this->linkDirectories($links);

        foreach ($stagedModules as $moduleName => $path) {
            if (realpath($modulesDir . '/' . $moduleName) !== realpath($path)) {
                throw new ModuleCheckUnavailableException(sprintf('The link to the files of %s does not lead to them.', $moduleName));
            }
        }

        return $modulesDir;
    }

    /**
     * @param array<string, string> $links Target, by link
     *
     * @throws ModuleCheckUnavailableException
     */
    private function linkDirectories(array $links): void
    {
        $remaining = $links;
        foreach ($links as $link => $target) {
            if (!function_exists('symlink') || !@symlink($target, $link)) {
                break;
            }
            unset($remaining[$link]);
        }

        // Windows only allows symbolic links with the developer mode, but a junction needs no privilege: one command
        // creates many of them
        if ($remaining !== [] && PHP_OS_FAMILY === 'Windows' && function_exists('exec')) {
            $line = '';
            foreach ($remaining as $link => $target) {
                $command = sprintf('mklink /J %s %s', escapeshellarg(str_replace('/', '\\', $link)), escapeshellarg(str_replace('/', '\\', $target)));
                if ($line !== '' && strlen($line) + strlen($command) > self::MAX_COMMAND_LENGTH) {
                    @exec($line . ' >NUL 2>NUL');
                    $line = '';
                }
                $line .= ($line === '' ? '' : ' & ') . $command;
            }
            @exec($line . ' >NUL 2>NUL');
            $remaining = array_filter($remaining, static fn (string $target, string $link): bool => !is_dir($link), ARRAY_FILTER_USE_BOTH);
        }

        if ($remaining !== []) {
            throw new ModuleCheckUnavailableException(sprintf('Cannot create a link to %s: the server does not allow symbolic links.', reset($remaining)));
        }
    }

    /**
     * @throws ModuleCheckUnavailableException
     */
    private function removeLinks(string $modulesDir): void
    {
        foreach (is_dir($modulesDir) ? scandir($modulesDir) ?: [] : [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $modulesDir . '/' . $entry;
            if (PHP_OS_FAMILY === 'Windows') {
                // rmdir() removes a junction without following it, even when its target is gone (is_dir() is then
                // false). No is_link(): on a junction, it caches a stat that makes is_dir() return false.
                $removed = @rmdir($path) || @unlink($path);
            } else {
                $removed = is_link($path) || is_file($path) ? @unlink($path) : @rmdir($path);
            }

            // A real directory is never emptied: rmdir() refuses it
            if (!$removed) {
                throw new ModuleCheckUnavailableException(sprintf('Cannot remove the link %s.', $path));
            }
        }
    }

    private function readJson(string $path): array
    {
        $content = @file_get_contents($path);

        return $content === false ? [] : (array) json_decode($content, true);
    }

    private function removeExpired(): void
    {
        foreach (glob($this->root . '/*', GLOB_ONLYDIR) ?: [] as $directory) {
            if (@filemtime($directory) < time() - self::LIFETIME) {
                $this->removeDirectory($directory);
            }
        }
    }
}
