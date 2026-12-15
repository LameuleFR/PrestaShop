<?php
/**
 * For the full copyright and license information, please view the
 * docs/licenses/LICENSE.txt file that was distributed with this source code.
 */

declare(strict_types=1);

namespace PrestaShop\PrestaShop\Adapter\Module\CompatibilityCheck;

use PrestaShop\PrestaShop\Core\Module\CompatibilityCheck\ModuleCheckContext;
use PrestaShop\PrestaShop\Core\Module\CompatibilityCheck\ModuleCheckOutcome;
use PrestaShop\PrestaShop\Core\Module\CompatibilityCheck\ModuleCompatibilityReport;
use ReflectionClass;
use ReflectionException;
use ReflectionFunction;
use Throwable;

/**
 * Records what a check process finds, and which module is at fault when the process fails: paths are written
 * relative to the shop root.
 *
 * @internal
 */
final class ModuleCheckRecorder
{
    // Limits depend on the server, not on the module
    private const RESOURCE_LIMIT = '/^(Maximum execution time|Allowed memory size|Out of memory)/';

    private const ALREADY_DECLARED = '/^Cannot (?:declare (?:class|interface|trait|enum) ([\w\\\\]+),|redeclare (?:function )?([\w\\\\]+)\(\))/';

    private ModuleCheckOutcome $outcome;

    /** @var string[] */
    private readonly array $directories;

    public function __construct(
        private readonly ModuleCheckContext $context,
        private readonly string $projectDir,
    ) {
        $this->outcome = new ModuleCheckOutcome();
        $this->directories = $this->withRealPaths([rtrim($context->modulesDir, '/\\'), rtrim($context->liveModulesDir, '/\\')]);
    }

    public static function describe(Throwable $e): string
    {
        return (string) preg_replace('/\s+/', ' ', trim($e->getMessage()));
    }

    public function getOutcome(): ModuleCheckOutcome
    {
        return $this->outcome;
    }

    /**
     * @return string[]
     */
    public function getPendingModules(): array
    {
        return array_values(array_diff($this->context->moduleNames, $this->outcome->getModuleNames()));
    }

    public function pass(string $moduleName): void
    {
        $this->outcome = $this->outcome->withModule($moduleName, ModuleCompatibilityReport::STATUS_PASSED);
    }

    /**
     * @param array<string, string> $parameters
     */
    public function fail(string $moduleName, ?string $reason, ?string $file, ?int $line, ?string $code = null, array $parameters = []): void
    {
        $this->outcome = $this->outcome->withModule(
            $moduleName,
            ModuleCompatibilityReport::STATUS_FAILED,
            $reason === null ? null : $this->mapPaths($reason),
            $file === null ? null : $this->toShopPath($file),
            $line,
            $code,
            $parameters
        );
    }

    /**
     * The shop cannot start for a reason that says nothing about the modules (database, server).
     */
    public function notRun(string $reason): void
    {
        foreach ($this->getPendingModules() as $moduleName) {
            $this->outcome = $this->outcome->withModule($moduleName, ModuleCompatibilityReport::STATUS_NOT_RUN, $this->mapPaths($reason));
        }
    }

    public function liveFilesLoaded(string $moduleName, string $file): void
    {
        $this->outcome = $this->outcome->withModule(
            $moduleName,
            ModuleCompatibilityReport::STATUS_NOT_RUN,
            null,
            null,
            null,
            ModuleCheckOutcome::REASON_LIVE_FILES_LOADED,
            ['%file%' => $this->toShopPath($file)]
        );
    }

    /**
     * The module checked from now on: if the process is killed, the parent process knows where it was.
     */
    public function checking(?string $moduleName): void
    {
        $this->outcome = $this->outcome->withChecking($moduleName);
    }

    /**
     * PHP was stopped by exit or die.
     *
     * @param string|null $lastIncludedFile The file PHP included last, likely the one that stopped it
     */
    public function stopped(?string $currentModule, ?string $loadingFile, ?string $lastIncludedFile = null): void
    {
        if ($currentModule !== null) {
            // The shop stops the same way when it loads the module
            $this->fail($currentModule, null, $loadingFile, null, ModuleCheckOutcome::REASON_STOPPED_IN_MODULE);

            return;
        }

        $found = $lastIncludedFile === null ? null : $this->findModuleFile([[$lastIncludedFile, null]]);
        // The parent process checks the modules one by one to find the one at fault
        $this->outcome = $this->outcome->withStop(ModuleCheckOutcome::STOP_EXIT, null, $found === null ? null : $this->toShopPath($found[1]));
    }

    /**
     * The shop did not start.
     */
    public function exception(Throwable $e): void
    {
        $locations = [];
        for ($exception = $e; $exception !== null; $exception = $exception->getPrevious()) {
            $locations[] = [$exception->getFile(), $exception->getLine()];
            $locations[] = [$exception->getMessage(), null];
            foreach ($exception->getTrace() as $frame) {
                $locations[] = [$frame['file'] ?? '', $frame['line'] ?? null];
            }
        }

        $this->blame(self::describe($e), $locations, null);
    }

    /**
     * @param bool $loadingController The error was raised while a controller of the current module was loaded
     */
    public function fatalError(string $message, string $file, int $line, ?string $currentModule, bool $loadingController = false): void
    {
        if (preg_match(self::RESOURCE_LIMIT, $message)) {
            // The modules checked before used memory and time too: the parent process checks them one by one
            $this->outcome = $this->outcome->withStop(ModuleCheckOutcome::STOP_LIMIT, $message);

            return;
        }

        $fileModule = $this->findModuleFile([[$file, $line]])[0] ?? null;
        if ($currentModule !== null && $fileModule !== null && strcasecmp($fileModule, $currentModule) !== 0) {
            // A fatal error has no trace: the module that loaded the file is only known by its main file
            $this->fail($currentModule, null, $this->context->modulesDir . '/' . $currentModule . '/' . $currentModule . '.php', null, ModuleCheckOutcome::REASON_LOADED_BY_MODULE, [
                '%error%' => $this->mapPaths($message),
                '%file%' => $this->toShopPath($file) . ':' . $line,
                '%module%' => $currentModule,
            ]);

            return;
        }

        $otherModule = $currentModule === null ? null : $this->findDeclaringModule($message, $currentModule);
        if ($otherModule !== null) {
            if ($loadingController) {
                // The shop never loads the controllers of two modules in one request: the module is checked again
                // without the other one
                return;
            }
            // Unlike controllers, the shop loads the main files and the overrides of all its modules together
            $this->fail($currentModule, null, $file, $line, ModuleCheckOutcome::REASON_ALREADY_DECLARED_BY_MODULE, ['%error%' => $this->mapPaths($message), '%module%' => $otherModule]);

            return;
        }

        $this->blame($message, [[$file, $line], [$message, null]], $currentModule);
    }

    /**
     * A failure stops the process: the module at fault fails, the others are checked again in another process.
     *
     * @param list<array{0: string, 1: int|null}> $locations Files or messages that may name a file of a module, with
     *                                                       their line, the place of the failure first
     * @param string|null $currentModule The module being checked: whatever file the failure is in, the module caused it
     */
    private function blame(string $reason, array $locations, ?string $currentModule): void
    {
        $found = $this->findModuleFile($locations);
        $moduleName = $currentModule ?? $found[0] ?? null;
        [$file, $line] = $found === null ? [$locations[0][0], $locations[0][1]] : [$found[1], $found[2]];
        $pending = $this->getPendingModules();

        if ($moduleName === null || (!in_array($moduleName, $pending, true) && in_array($moduleName, $this->context->moduleNames, true))) {
            // The parent process checks the modules one by one to find the one at fault
            $this->outcome = $this->outcome->withStop(ModuleCheckOutcome::STOP_ERROR, $this->mapPaths($reason), $file === '' ? null : $this->toShopPath($file), $line);
        } elseif (in_array($moduleName, $pending, true)) {
            $this->fail($moduleName, $reason, $file, $line);
        } else {
            foreach ($pending as $pendingModule) {
                $this->outcome = $this->outcome->withModule(
                    $pendingModule,
                    ModuleCompatibilityReport::STATUS_NOT_RUN,
                    null,
                    $this->toShopPath($file),
                    $line,
                    ModuleCheckOutcome::REASON_UNCHECKED_MODULE_BREAKS_SHOP,
                    ['%module%' => $moduleName, '%error%' => $this->mapPaths($reason)]
                );
            }
        }
    }

    /**
     * @return string|null The other checked module declaring the class or the function the message says is declared
     *                     twice
     */
    private function findDeclaringModule(string $message, string $currentModule): ?string
    {
        if (!preg_match(self::ALREADY_DECLARED, $message, $matches)) {
            return null;
        }

        try {
            $file = $matches[1] !== '' ? (new ReflectionClass($matches[1]))->getFileName() : (new ReflectionFunction($matches[2]))->getFileName();
        } catch (ReflectionException) {
            return null;
        }
        $moduleName = $this->findModuleFile([[(string) $file, null]])[0] ?? null;

        return $moduleName !== null && strcasecmp($moduleName, $currentModule) !== 0 && in_array($moduleName, $this->context->moduleNames, true) ? $moduleName : null;
    }

    /**
     * @param list<array{0: string, 1: int|null}> $locations
     *
     * @return array{0: string, 1: string, 2: int|null}|null The module, its file and the line, from the first location
     *                                                       naming a file of a module
     */
    private function findModuleFile(array $locations): ?array
    {
        $patterns = [];
        foreach ($this->context->stagedModules as $moduleName => $path) {
            foreach ($this->withRealPaths([rtrim($path, '/\\')]) as $stagedPath) {
                $patterns['#' . $this->quotePath($stagedPath) . '/[^\s"\'<>|]+#' . $this->getFlags()] = $moduleName;
            }
        }
        foreach ($this->directories as $directory) {
            $patterns['#' . $this->quotePath($directory) . '/([a-zA-Z0-9_-]+)/[^\s"\'<>|]+#' . $this->getFlags()] = null;
        }

        foreach ($locations as [$text, $line]) {
            foreach ($patterns as $pattern => $moduleName) {
                if (preg_match($pattern, str_replace('\\', '/', $text), $matches)) {
                    return [$moduleName ?? $matches[1], rtrim($matches[0], '.,:;'), $line];
                }
            }
        }

        return null;
    }

    private function toShopPath(string $file): string
    {
        return $this->mapPaths((string) preg_replace('#(?<!^)/{2,}#', '/', str_replace('\\', '/', $file)));
    }

    /**
     * A file of a staged module is written where it would be once installed, and the paths of the shop relative to
     * its root.
     */
    private function mapPaths(string $text): string
    {
        $liveModulesDir = rtrim($this->context->liveModulesDir, '/\\');
        $replacements = [];
        foreach ($this->context->stagedModules as $moduleName => $path) {
            foreach ($this->withRealPaths([rtrim($path, '/\\')]) as $stagedPath) {
                $replacements[$stagedPath] = $liveModulesDir . '/' . $moduleName;
            }
        }
        foreach ($this->directories as $directory) {
            $replacements[$directory] = $liveModulesDir;
        }
        foreach ($this->withRealPaths([rtrim($this->projectDir, '/\\')]) as $projectDir) {
            $replacements[$projectDir] = '';
        }

        foreach ($replacements as $from => $to) {
            $to = str_replace('\\', '/', $to);
            $text = (string) preg_replace_callback(
                // The directory itself too, not the start of a longer name
                '#' . $this->quotePath((string) $from) . '(?![\w-])(?:[\\\\/]+([^\s"\'<>|]*))?#' . $this->getFlags(),
                static function (array $matches) use ($to): string {
                    // PHP and Symfony mix both separators on Windows
                    $rest = str_replace('\\', '/', $matches[1] ?? '');
                    if ($to === '') {
                        return $rest === '' ? '.' : $rest;
                    }

                    return $rest === '' ? $to : $to . '/' . $rest;
                },
                $text
            );
        }

        return $text;
    }

    /**
     * A path whose parts are separated by either separator.
     */
    private function quotePath(string $path): string
    {
        return implode('[\\\\/]+', array_map(
            static fn (string $part): string => preg_quote($part, '#'),
            preg_split('#[\\\\/]+#', rtrim($path, '/\\')) ?: []
        ));
    }

    private function getFlags(): string
    {
        return PHP_OS_FAMILY === 'Windows' ? 'i' : '';
    }

    /**
     * PHP gives a file either by the path it was loaded with or by its real path (symbolic links resolved).
     *
     * @param string[] $paths
     *
     * @return string[]
     */
    private function withRealPaths(array $paths): array
    {
        foreach ($paths as $path) {
            $realPath = realpath($path);
            if ($realPath !== false) {
                $paths[] = $realPath;
            }
        }

        return array_values(array_unique($paths));
    }
}
