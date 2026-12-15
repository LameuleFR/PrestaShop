<?php
/**
 * For the full copyright and license information, please view the
 * docs/licenses/LICENSE.txt file that was distributed with this source code.
 */

declare(strict_types=1);

namespace PrestaShop\PrestaShop\Core\Module\CompatibilityCheck;

use FilesystemIterator;
use PrestaShop\PrestaShop\Core\Module\Exception\ModuleCheckUnavailableException;
use PrestaShop\PrestaShop\Core\Module\Exception\ModuleErrorException;
use PrestaShop\PrestaShop\Core\Module\SourceHandler\ModuleZip;
use PrestaShop\PrestaShop\Core\Module\SourceHandler\ZipSourceHandler;
use PrestaShop\PrestaShop\Core\Security\Exception\ZipExtractionException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

/**
 * Checks that modules can be loaded by the shop, without installing them: the containers and the router built with
 * them, their main class, overrides, controllers and templates. This runs their PHP code, against the live database.
 *
 * The check never runs in the calling process: a compile-time fatal error cannot be caught, a loaded class cannot be
 * unloaded and the cache directory is fixed at bootstrap. It runs in another PHP process (bin/module-check), with
 * the enabled modules plus the checked ones, in a temporary cache directory.
 *
 * When a process stops before it can blame a module, each module is checked alone, and one that stops it alone is
 * compared with the shop started without any checked module: at most N + 2 processes for N modules.
 *
 * @experimental
 */
final class ModuleCompatibilityChecker
{
    /** @internal Exit code of bin/module-check started with an invalid workspace */
    public const EXIT_INVALID_WORKSPACE = 64;

    /** @internal Exit code of bin/module-check run by another PHP version than the one of the shop */
    public const EXIT_OTHER_PHP_VERSION = 65;

    private const DOMAIN = 'Admin.Modules.Notification';

    private const OUTPUT_LENGTH = 500;

    /** Building the containers of a shop with many modules needs more than the 128M of a default PHP command line */
    private const MIN_MEMORY_LIMIT = 512 * 1024 * 1024;

    private const MEMORY_LIMIT_ERROR = '/^(Allowed memory size|Out of memory)/';

    private const MEMORY_SIZE_ERROR = '/^Allowed memory size of (\d+) bytes/';

    private readonly Filesystem $filesystem;

    private ModuleCheckOutcome|string|null $shopAlone = null;

    /** @var array<string, string> Extracted files of the archive, by module name */
    private array $stagedModules = [];

    /** @var array<string, string> Copies of modules of the modules directory, by module name */
    private array $copiedModules = [];

    /**
     * @param string[] $enabledModules
     */
    public function __construct(
        private readonly ModuleCheckWorkspace $workspace,
        private readonly string $modulesDir,
        private readonly string $projectDir,
        private readonly TranslatorInterface $translator,
        private readonly int $timeout = 300,
        private readonly array $enabledModules = [],
    ) {
        $this->filesystem = new Filesystem();
    }

    /**
     * @param string[] $moduleNames Modules of the modules directory, installed or not
     * @param ModuleZip|null $zip A module to check from its archive, a new one or a new version of one of the modules
     *                            directory: the version of the archive is the one checked
     *
     * @return ModuleCompatibilityReport One result per module, in the given order, then the one of the archive
     *
     * @throws ModuleErrorException When a module does not exist or the archive cannot be extracted
     */
    public function check(array $moduleNames, ?ModuleZip $zip = null): ModuleCompatibilityReport
    {
        if ($zip !== null) {
            $moduleNames = array_filter($moduleNames, static fn (string $moduleName): bool => strcasecmp($moduleName, $zip->moduleName) !== 0);
        }
        $moduleNames = array_values(array_unique($moduleNames));
        foreach ($moduleNames as $moduleName) {
            if (!ModuleCheckContext::isModuleName($moduleName) || !is_file($this->modulesDir . '/' . $moduleName . '/' . $moduleName . '.php')) {
                throw new ModuleErrorException($this->translator->trans('Module %module% was not found on disk.', ['%module%' => $moduleName], self::DOMAIN));
            }
        }

        $this->shopAlone = null;
        $this->stagedModules = [];
        $this->copiedModules = [];
        $stagingDir = null;
        try {
            $modulesToCopy = $this->findModulesToCopy($moduleNames, $zip?->moduleName);
            if ($zip !== null || $modulesToCopy !== []) {
                $stagingDir = $this->workspace->createDirectory();
            }
            if ($zip !== null) {
                $moduleNames[] = $zip->moduleName;
                $this->extract($zip, $stagingDir . '/staged');
                $this->stagedModules = [$zip->moduleName => $stagingDir . '/staged/' . $zip->moduleName];
            }
            foreach ($modulesToCopy as $moduleName) {
                $this->copiedModules[$moduleName] = $stagingDir . '/copies/' . $moduleName;
                $this->filesystem->mirror($this->modulesDir . '/' . $moduleName, $this->copiedModules[$moduleName]);
            }
            $results = $this->checkModules($moduleNames);
        } catch (ModuleCheckUnavailableException $e) {
            $results = ModuleCompatibilityReport::create($moduleNames, ModuleCompatibilityReport::STATUS_NOT_RUN, $this->translator->trans(
                'The check could not prepare its files (%error%).',
                ['%error%' => $e->getMessage()],
                self::DOMAIN
            ));
        } finally {
            if ($stagingDir !== null) {
                $this->workspace->removeDirectory($stagingDir);
            }
        }

        $report = ModuleCompatibilityReport::create([], ModuleCompatibilityReport::STATUS_NOT_RUN);
        foreach ($moduleNames as $moduleName) {
            $reason = $results->getReason($moduleName);
            $report = $report->withModule(
                $moduleName,
                (string) $results->getStatus($moduleName),
                // A module message may hold terminal escape sequences
                $reason === null ? null : trim((string) preg_replace(['/\x1B\[[0-9;?]*[ -\/]*[@-~]/', '/[\x00-\x1F\x7F]+/'], ['', ' '], $reason)),
                $results->getFile($moduleName),
                $results->getLine($moduleName)
            );
        }

        return $report;
    }

    /**
     * Building the admin container removes the index.php files of the src/Entity directory of the enabled modules,
     * which the check enables: the modules that have some are checked from a copy. A module neither checked nor
     * enabled is never loaded.
     *
     * @param string[] $checkedModules
     *
     * @return string[]
     */
    private function findModulesToCopy(array $checkedModules, ?string $excludedModule): array
    {
        $moduleNames = [];
        foreach (array_unique(array_merge($checkedModules, $this->enabledModules)) as $moduleName) {
            $entityDir = $this->modulesDir . '/' . $moduleName . '/src/Entity';
            if (!ModuleCheckContext::isModuleName($moduleName) || ($excludedModule !== null && strcasecmp($moduleName, $excludedModule) === 0) || !is_dir($entityDir)) {
                continue;
            }
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($entityDir, FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getFilename() === 'index.php') {
                    $moduleNames[] = $moduleName;

                    break;
                }
            }
        }

        return $moduleNames;
    }

    /**
     * @throws ModuleErrorException
     */
    private function extract(ModuleZip $zip, string $directory): void
    {
        try {
            // The handler the module manager uses, extracting into the staging directory instead of the modules one
            (new ZipSourceHandler($directory, $this->translator))->handle($zip->path);
        } catch (ModuleErrorException $e) {
            $previous = $e->getPrevious();
            // Its message names the extraction directory, not the archive, and no reason
            if (!$previous instanceof ZipExtractionException || $previous->isInvalidArchive()) {
                throw $e;
            }

            throw new ModuleErrorException($this->translator->trans(
                'The module of the zip archive %path% cannot be extracted (%error%). The archive may be damaged or protected by a password.',
                ['%path%' => $zip->path, '%error%' => $previous->getMessage()],
                self::DOMAIN
            ), 0, $e);
        }
    }

    /**
     * @param string[] $moduleNames
     */
    private function checkModules(array $moduleNames): ModuleCompatibilityReport
    {
        $report = ModuleCompatibilityReport::create([], ModuleCompatibilityReport::STATUS_NOT_RUN);
        $pending = $moduleNames;
        while ($pending !== []) {
            $outcome = $this->run($pending);
            if (is_string($outcome)) {
                return $report->merge(ModuleCompatibilityReport::create($pending, ModuleCompatibilityReport::STATUS_NOT_RUN, $outcome));
            }

            $report = $report->merge($this->toReport($outcome));
            $notReached = array_values(array_diff($pending, $outcome->getModuleNames()));
            if ($notReached !== [] && count($notReached) === count($pending)) {
                return $report->merge($this->isolate($notReached, $outcome));
            }
            // The process stopped once a module failed: the others are checked again without it
            $pending = $notReached;
        }

        return $report;
    }

    /**
     * Nothing tells which module stopped the process: each one is checked alone.
     *
     * @param string[] $moduleNames
     */
    private function isolate(array $moduleNames, ModuleCheckOutcome $outcome): ModuleCompatibilityReport
    {
        if (count($moduleNames) === 1) {
            return $this->judgeAlone($moduleNames[0], $outcome);
        }

        if ($outcome->stop !== null && $outcome->stop['kind'] === ModuleCheckOutcome::STOP_LIMIT) {
            // The shop alone may reach the same limit: no need to check each module then
            $shopAlone = $this->getShopAlone();
            if ($shopAlone instanceof ModuleCheckOutcome && $shopAlone->stop !== null && $shopAlone->stop['kind'] === ModuleCheckOutcome::STOP_LIMIT) {
                return ModuleCompatibilityReport::create($moduleNames, ModuleCompatibilityReport::STATUS_NOT_RUN, $this->describeLimit($shopAlone->stop['reason']));
            }
        }

        $report = ModuleCompatibilityReport::create([], ModuleCompatibilityReport::STATUS_NOT_RUN);
        foreach ($moduleNames as $moduleName) {
            $outcome = $this->run([$moduleName]);
            if (is_string($outcome)) {
                $report = $report->withModule($moduleName, ModuleCompatibilityReport::STATUS_NOT_RUN, $outcome);
            } elseif (in_array($moduleName, $outcome->getModuleNames(), true)) {
                $report = $report->merge($this->toReport($outcome));
            } else {
                $report = $report->merge($this->judgeAlone($moduleName, $outcome));
            }
        }

        return $report;
    }

    /**
     * The process checking the module alone stopped before it could blame it: the module is at fault only when the
     * shop starts without it. A limit of the server only tells the module could not be checked: raising the memory
     * limit helps only when the shop alone reaches it too, a module may legitimately need more.
     */
    private function judgeAlone(string $moduleName, ModuleCheckOutcome $outcome): ModuleCompatibilityReport
    {
        $stop = $outcome->stop;
        if ($stop === null) {
            return ModuleCompatibilityReport::create([$moduleName], ModuleCompatibilityReport::STATUS_NOT_RUN, $this->translator->trans('The check stopped before reaching this module.', [], self::DOMAIN));
        }
        $memoryLimit = $stop['kind'] === ModuleCheckOutcome::STOP_LIMIT && preg_match(self::MEMORY_SIZE_ERROR, (string) $stop['reason'], $matches) ? (int) $matches[1] : null;
        if ($stop['kind'] === ModuleCheckOutcome::STOP_LIMIT && $memoryLimit === null) {
            return ModuleCompatibilityReport::create([$moduleName], ModuleCompatibilityReport::STATUS_NOT_RUN, $this->describeLimit($stop['reason']));
        }

        $shopAlone = $this->getShopAlone();
        if (is_string($shopAlone)) {
            return ModuleCompatibilityReport::create([$moduleName], ModuleCompatibilityReport::STATUS_NOT_RUN, $shopAlone);
        }
        if ($shopAlone->stop !== null && $shopAlone->stop['kind'] === ModuleCheckOutcome::STOP_LIMIT) {
            return ModuleCompatibilityReport::create([$moduleName], ModuleCompatibilityReport::STATUS_NOT_RUN, $this->describeLimit($shopAlone->stop['reason']));
        }
        if ($shopAlone->stop !== null) {
            return ModuleCompatibilityReport::create([$moduleName], ModuleCompatibilityReport::STATUS_NOT_RUN, $this->translator->trans(
                'The shop does not start without the checked modules either: %error%',
                ['%error%' => $shopAlone->stop['reason'] ?? $this->translator->trans('PHP was stopped (exit or die).', [], self::DOMAIN)],
                self::DOMAIN
            ));
        }
        if ($memoryLimit !== null) {
            return ModuleCompatibilityReport::create([$moduleName], ModuleCompatibilityReport::STATUS_NOT_RUN, $this->translator->trans(
                'The module used more than %limit% of memory while it was checked.',
                ['%limit%' => round($memoryLimit / 1024 ** 2) . ' MB'],
                self::DOMAIN
            ));
        }

        $reason = match ($stop['kind']) {
            ModuleCheckOutcome::STOP_EXIT => $this->translator->trans('PHP was stopped (exit or die) while the shop was starting with this module.', [], self::DOMAIN),
            ModuleCheckOutcome::STOP_CRASH => $this->translator->trans('PHP stopped abruptly while the shop was starting with this module (%error%).', ['%error%' => (string) $stop['reason']], self::DOMAIN),
            default => (string) $stop['reason'],
        };
        [$file, $line] = $this->locateInModule($moduleName, $stop['file'], $stop['line'], (string) $stop['reason']);

        return ModuleCompatibilityReport::create([], ModuleCompatibilityReport::STATUS_NOT_RUN)
            ->withModule($moduleName, ModuleCompatibilityReport::STATUS_FAILED, $reason, $file, $line);
    }

    /**
     * Where the module causes a failure found in the shop code: a file of the shop or of a library tells the merchant
     * nothing. A service named by the message is looked for in the service files of the module.
     *
     * @return array{0: string|null, 1: int|null}
     */
    private function locateInModule(string $moduleName, ?string $file, ?int $line, string $reason): array
    {
        $modulesDir = str_replace('\\', '/', rtrim($this->modulesDir, '/\\'));
        $projectDir = str_replace('\\', '/', rtrim($this->projectDir, '/\\')) . '/';
        // As the process writes paths: relative to the shop
        $moduleDir = (str_starts_with($modulesDir . '/', $projectDir) ? substr($modulesDir, strlen($projectDir)) : $modulesDir) . '/' . $moduleName . '/';
        if ($file !== null && stripos($file, $moduleDir) === 0) {
            return [$file, $line];
        }

        $directory = $this->stagedModules[$moduleName] ?? $this->modulesDir . '/' . $moduleName;
        if (preg_match('/service "([^"]+)"/i', $reason, $matches)) {
            $serviceFiles = array_merge(glob($directory . '/config/*.yml') ?: [], glob($directory . '/config/*/*.yml') ?: []);
            foreach ($serviceFiles as $serviceFile) {
                foreach (file($serviceFile) ?: [] as $index => $content) {
                    if (preg_match('/^\s*[\'"]?' . preg_quote($matches[1], '/') . '[\'"]?\s*:/', $content)) {
                        return [$moduleDir . str_replace('\\', '/', substr($serviceFile, strlen($directory) + 1)), $index + 1];
                    }
                }
            }
        }

        return $file === null || str_starts_with($file, 'vendor/') ? [null, null] : [$file, $line];
    }

    private function describeLimit(?string $error): string
    {
        if ($error !== null && preg_match(self::MEMORY_LIMIT_ERROR, $error)) {
            return $this->translator->trans(
                'PHP ran out of memory (%error%). Raise memory_limit in the php.ini of the PHP command line, then check again.',
                ['%error%' => $error],
                self::DOMAIN
            );
        }

        return (string) $error;
    }

    private function getShopAlone(): ModuleCheckOutcome|string
    {
        return $this->shopAlone ??= $this->run([]);
    }

    /**
     * @param string[] $moduleNames
     *
     * @return ModuleCheckOutcome|string What the process found, or why it could not run
     */
    private function run(array $moduleNames): ModuleCheckOutcome|string
    {
        $php = (new PhpExecutableFinder())->find(false);
        if (!function_exists('proc_open') || $php === false) {
            return $this->translator->trans('Your server does not allow PHP to start another process.', [], self::DOMAIN);
        }

        try {
            $context = $this->workspace->create(
                $moduleNames,
                array_intersect_key($this->stagedModules, array_flip($moduleNames)) + $this->copiedModules,
                $this->modulesDir
            );
        } catch (ModuleCheckUnavailableException $e) {
            return $this->translator->trans('The check could not prepare its files (%error%).', ['%error%' => $e->getMessage()], self::DOMAIN);
        }
        // Thousands of cache files: also removed when this process stops before the end of the check
        register_shutdown_function(fn () => $this->workspace->remove($context));

        // Out of the CLI, the PHP binary is searched in the PATH: it must be the version of the shop, or the check tells nothing
        $phpVersion = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        $process = new Process(
            [$php, '-d', 'memory_limit=' . $this->getMemoryLimit(), $this->projectDir . '/bin/module-check', $context->getId(), $phpVersion],
            $this->projectDir,
            null,
            null,
            $this->timeout
        );
        $timedOut = false;
        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            $timedOut = true;
        } catch (Throwable $e) {
            return $e->getMessage();
        } finally {
            $outcome = $this->workspace->readOutcome($context);
            $this->workspace->remove($context);
        }

        if ($timedOut) {
            return $this->describeStop(
                $outcome,
                ModuleCheckOutcome::STOP_LIMIT,
                $this->translator->trans('The check did not finish within its time limit (%seconds% s).', ['%seconds%' => $this->timeout], self::DOMAIN)
            );
        }
        // A module may stop PHP with any exit code: what the process wrote comes first
        if ($outcome !== null && $outcome->checking === null) {
            return $outcome;
        }
        if ($outcome === null && $process->getExitCode() === self::EXIT_OTHER_PHP_VERSION) {
            return $this->translator->trans(
                'The PHP command line of your server (%php%) is not PHP %version%, the version of your shop.',
                ['%php%' => $php, '%version%' => $phpVersion],
                self::DOMAIN
            );
        }

        $output = trim($process->getErrorOutput() . ' ' . $process->getOutput());
        $details = $this->translator->trans('exit code %code%', ['%code%' => (int) $process->getExitCode()], self::DOMAIN)
            . ($output === '' ? '' : ': ' . mb_strcut($output, max(0, strlen($output) - self::OUTPUT_LENGTH)));

        return $this->describeStop($outcome, ModuleCheckOutcome::STOP_CRASH, $details);
    }

    /**
     * The process was killed or crashed without writing what stopped it: the module it was checking, if any, is the
     * one at fault.
     */
    private function describeStop(?ModuleCheckOutcome $outcome, string $kind, string $reason): ModuleCheckOutcome
    {
        $moduleName = $outcome?->checking;
        $outcome = ($outcome ?? new ModuleCheckOutcome())->withChecking(null);
        if ($moduleName === null) {
            return $outcome->withStop($kind, $reason);
        }

        return $kind === ModuleCheckOutcome::STOP_LIMIT
            ? $outcome->withModule($moduleName, ModuleCompatibilityReport::STATUS_NOT_RUN, $reason)
            : $outcome->withModule($moduleName, ModuleCompatibilityReport::STATUS_FAILED, $this->translator->trans(
                'PHP stopped abruptly while the module was checked (%error%).',
                ['%error%' => $reason],
                self::DOMAIN
            ));
    }

    /**
     * The one of this process, but at least MIN_MEMORY_LIMIT.
     */
    private function getMemoryLimit(): string
    {
        $limit = trim((string) ini_get('memory_limit'));
        if ($limit === '' || $limit === '-1') {
            return '-1';
        }

        $bytes = (int) $limit;
        $bytes *= match (strtolower(substr($limit, -1))) {
            'g' => 1024 ** 3,
            'm' => 1024 ** 2,
            'k' => 1024,
            default => 1,
        };

        return (string) max($bytes, self::MIN_MEMORY_LIMIT);
    }

    private function toReport(ModuleCheckOutcome $outcome): ModuleCompatibilityReport
    {
        $report = ModuleCompatibilityReport::create([], ModuleCompatibilityReport::STATUS_NOT_RUN);
        foreach ($outcome->modules as $moduleName => $result) {
            $report = $report->withModule(
                (string) $moduleName,
                $result['status'],
                $result['code'] === null ? $result['reason'] : $this->translateReason($result['code'], $result['parameters']),
                $result['file'],
                $result['line']
            );
        }

        return $report;
    }

    /**
     * @param array<string, string> $parameters
     */
    private function translateReason(string $code, array $parameters): string
    {
        return match ($code) {
            ModuleCheckOutcome::REASON_ALREADY_DECLARED_BY_MODULE => $this->translator->trans('%error%: the module %module% declares it too, and the shop loads both modules in the same requests.', $parameters, self::DOMAIN),
            ModuleCheckOutcome::REASON_CLASS_NOT_DECLARED => $this->translator->trans('The main file of the module does not declare the class %class%.', $parameters, self::DOMAIN),
            ModuleCheckOutcome::REASON_LIVE_FILES_LOADED => $this->translator->trans('The shop loads files of the installed version of the module (%file%) before the check could replace them.', $parameters, self::DOMAIN),
            ModuleCheckOutcome::REASON_LOADED_BY_MODULE => $this->translator->trans('%error% in %file%, loaded by the module %module%.', $parameters, self::DOMAIN),
            ModuleCheckOutcome::REASON_STOPPED_IN_MODULE => $this->translator->trans('PHP was stopped (exit or die) while the module was checked.', [], self::DOMAIN),
            ModuleCheckOutcome::REASON_UNCHECKED_MODULE_BREAKS_SHOP => $this->translator->trans('The module %module%, which is not checked, breaks the shop: %error%', $parameters, self::DOMAIN),
            default => $code,
        };
    }
}
