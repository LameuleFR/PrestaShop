<?php
/**
 * For the full copyright and license information, please view the
 * docs/licenses/LICENSE.txt file that was distributed with this source code.
 */

declare(strict_types=1);

namespace PrestaShop\PrestaShop\Adapter\Module\CompatibilityCheck;

use AdminKernel;
use Composer\Autoload\ClassLoader;
use LogicException;
use PrestaShop\PrestaShop\Core\Module\CompatibilityCheck\ModuleCheckContext;
use PrestaShop\PrestaShop\Core\Module\CompatibilityCheck\ModuleCheckWorkspace;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Dotenv\Dotenv;
use Throwable;

/**
 * Runs a module compatibility check in the current PHP process, which must be dedicated to it: started by
 * bin/module-check before the PrestaShop bootstrap. The outcome is written whatever happens, even on a fatal error.
 *
 * @internal
 */
final class ModuleCheckProcess
{
    private const FATAL_ERRORS = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

    private readonly ModuleCheckRecorder $recorder;

    private ?string $currentModule = null;

    private bool $finished = false;

    public function __construct(
        private readonly ModuleCheckContext $context,
        private readonly ModuleCheckWorkspace $workspace,
        private readonly string $projectDir,
    ) {
        $this->recorder = new ModuleCheckRecorder($context, $projectDir);
    }

    public static function fromWorkspace(string $projectDir, string $workspaceId): ?self
    {
        $workspace = new ModuleCheckWorkspace($projectDir);
        $context = $workspace->readContext($workspaceId);

        return $context === null ? null : new self($context, $workspace, $projectDir);
    }

    /**
     * Boots PrestaShop on the workspace as bin/console does, then checks the modules.
     */
    public function run(): void
    {
        if (defined('_PS_CACHE_DIR_') || defined('_PS_MODULE_DIR_')) {
            throw new LogicException('A module check must run before the PrestaShop bootstrap.');
        }

        if ($this->context->inTest && !defined('_PS_IN_TEST_')) {
            define('_PS_IN_TEST_', true);
        }
        define('_PS_CACHE_DIR_', $this->context->getCacheDir());
        define('_PS_MODULE_DIR_', $this->context->modulesDir);
        $this->context->activate();
        // Released on shutdown, so that the outcome can still be written once the memory limit is reached
        $memoryReserve = str_repeat(' ', 1 << 20);
        register_shutdown_function(function () use (&$memoryReserve): void {
            $memoryReserve = null;
            $this->shutdown();
        });
        $this->useStagedFiles();

        try {
            require_once $this->projectDir . '/autoload.php';
            (new Dotenv())->usePutenv(false)->loadEnv(_PS_ENV_FILE_PATH_);
            require_once $this->projectDir . '/config/config.inc.php';
        } catch (Throwable $e) {
            // E.g. the database is unreachable: this says nothing about the modules
            $this->recorder->notRun(ModuleCheckRecorder::describe($e));
            $this->finished = true;

            return;
        }

        try {
            $kernel = $this->createKernel();
            // Legacy code reaches the container through the global kernel, as with bin/console
            $GLOBALS['kernel'] = $kernel;
            $kernel->boot();
            /** @var ModuleCheckRunner $runner */
            $runner = $kernel->getContainer()->get(ModuleCheckRunner::class);
            $runner->checkShop();
        } catch (Throwable $e) {
            $this->recorder->exception($e);
            $this->finished = true;

            return;
        }

        $state = $this->saveState();
        foreach ($this->recorder->getPendingModules() as $moduleName) {
            // A module must not change how the next ones are checked (set_time_limit(), error handler...)
            $this->restoreState($state);
            $this->currentModule = $moduleName;
            $this->recorder->checking($moduleName);
            // Read by the parent process if this one is killed or crashes
            $this->workspace->writeOutcome($this->context, $this->recorder->getOutcome());
            $failure = $runner->checkModule($moduleName);
            if ($failure === null) {
                $this->recorder->pass($moduleName);
            } else {
                $this->recorder->fail($moduleName, $failure['reason'], $failure['file'], $failure['line'], $failure['code'] ?? null, $failure['parameters'] ?? []);
            }
        }
        $this->currentModule = null;
        $this->finished = true;
    }

    /**
     * @return array{errorReporting: int, memoryLimit: string, timeLimit: int, errorHandler: callable|null, exceptionHandler: callable|null}
     */
    private function saveState(): array
    {
        $errorHandler = set_error_handler(null);
        restore_error_handler();
        $exceptionHandler = set_exception_handler(null);
        restore_exception_handler();

        return [
            'errorReporting' => error_reporting(),
            'memoryLimit' => (string) ini_get('memory_limit'),
            'timeLimit' => (int) ini_get('max_execution_time'),
            'errorHandler' => $errorHandler,
            'exceptionHandler' => $exceptionHandler,
        ];
    }

    /**
     * @param array{errorReporting: int, memoryLimit: string, timeLimit: int, errorHandler: callable|null, exceptionHandler: callable|null} $state
     */
    private function restoreState(array $state): void
    {
        error_reporting($state['errorReporting']);
        ini_set('memory_limit', $state['memoryLimit']);
        // Also restarts the count of the time spent
        set_time_limit($state['timeLimit']);
        set_error_handler($state['errorHandler']);
        set_exception_handler($state['exceptionHandler']);
    }

    /**
     * The autoloader of the shop maps the classes of the modules its composer.json requires to their installed files:
     * a staged module must use its own.
     */
    private function useStagedFiles(): void
    {
        $directories = [];
        foreach (array_keys($this->context->stagedModules) as $moduleName) {
            $directories[$this->context->liveModulesDir . $moduleName] = $this->context->modulesDir . $moduleName;
        }
        if ($directories === []) {
            return;
        }

        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            self::redirectClassLoader($loader, $directories);
        }

        // Too late to redirect them (the "files" of composer.json): the check would see the installed version, unless
        // it is the same, as for a copy
        foreach (get_included_files() as $file) {
            foreach ($directories as $liveDirectory => $directory) {
                $redirected = self::getRedirectedPath($file, [$liveDirectory => $directory]);
                if ($redirected !== null && @md5_file($redirected) !== md5_file($file)) {
                    $this->recorder->liveFilesLoaded(basename($liveDirectory), $file);
                }
            }
        }
    }

    /**
     * @param array<string, string> $directories Directory to use, by directory to replace
     */
    public static function redirectClassLoader(ClassLoader $loader, array $directories): void
    {
        $classMap = [];
        foreach ($loader->getClassMap() as $className => $file) {
            $redirected = self::getRedirectedPath($file, $directories);
            if ($redirected !== null) {
                $classMap[$className] = $redirected;
            }
        }
        $loader->addClassMap($classMap);

        foreach ($loader->getPrefixesPsr4() as $prefix => $paths) {
            $redirected = array_map(static fn (string $path): string => self::getRedirectedPath($path, $directories) ?? $path, $paths);
            if ($redirected !== $paths) {
                $loader->setPsr4($prefix, $redirected);
            }
        }
        foreach ($loader->getPrefixes() as $prefix => $paths) {
            $redirected = array_map(static fn (string $path): string => self::getRedirectedPath($path, $directories) ?? $path, $paths);
            if ($redirected !== $paths) {
                $loader->set($prefix, $redirected);
            }
        }
    }

    /**
     * @param array<string, string> $directories
     */
    private static function getRedirectedPath(string $path, array $directories): ?string
    {
        $path = self::normalizePath($path);
        foreach ($directories as $from => $to) {
            $from = self::normalizePath($from);
            $isInside = PHP_OS_FAMILY === 'Windows' ? stripos($path . '/', $from . '/') === 0 : str_starts_with($path . '/', $from . '/');
            if ($isInside) {
                return rtrim($to, '/\\') . substr($path, strlen($from));
            }
        }

        return null;
    }

    /**
     * Composer writes paths like vendor/composer/../../modules/foo.
     */
    private static function normalizePath(string $path): string
    {
        $parts = [];
        foreach (explode('/', rtrim(str_replace('\\', '/', $path), '/')) as $index => $part) {
            if ($part === '..' && count($parts) > 1 && end($parts) !== '..') {
                array_pop($parts);
            } elseif ($part !== '.' && ($part !== '' || $index === 0)) {
                $parts[] = $part;
            }
        }

        return implode('/', $parts);
    }

    /**
     * The admin kernel, whose boot compiles the container with the services, the entities and the controllers of the
     * modules, in the cache directory of the workspace.
     */
    private function createKernel(): AdminKernel
    {
        return new class(_PS_ENV_, false, $this->context->getCacheDir()) extends AdminKernel {
            public function __construct(string $environment, bool $debug, private readonly string $checkCacheDir)
            {
                parent::__construct($environment, $debug);
            }

            public function getCacheDir(): string
            {
                return $this->checkCacheDir . $this->getAppId();
            }

            protected function build(ContainerBuilder $container): void
            {
                parent::build($container);
                $container->addCompilerPass(new class() implements CompilerPassInterface {
                    public function process(ContainerBuilder $container): void
                    {
                        // It only logs its errors: it would tell nothing about the modules
                        $container->removeDefinition('config_builder.warmer');
                    }
                });
            }
        };
    }

    private function shutdown(): void
    {
        $error = error_get_last();
        if (!$this->finished) {
            if ($error !== null && ($error['type'] & self::FATAL_ERRORS)) {
                [$file, $line] = $this->locateEvaluatedCode($error['file'], $error['line']);
                $this->recorder->fatalError(ModuleCheckRunner::restoreOverrideNames($error['message']), $file, $line, $this->currentModule, ModuleCheckRunner::isLoadingController());
            } else {
                $includedFiles = get_included_files();
                $this->recorder->stopped($this->currentModule, ModuleCheckRunner::getLoadingFile(), end($includedFiles) ?: null);
            }
        }

        $this->recorder->checking(null);
        $this->workspace->writeOutcome($this->context, $this->recorder->getOutcome());
    }

    /**
     * PHP names eval()'d code "file.php(20) : eval()'d code", with its own lines.
     *
     * @return array{0: string, 1: int}
     */
    private function locateEvaluatedCode(string $file, int $line): array
    {
        if (!preg_match('/^(.+)\((\d+)\) : eval\(\)\'d code$/', $file, $matches)) {
            return [$file, $line];
        }
        if (realpath($matches[1]) === realpath(__DIR__ . '/ModuleCheckRunner.php')) {
            // An incompatible override fails in the eval()'d copy that checks it, whose lines are those of the file
            return [ModuleCheckRunner::getLoadingFile() ?? $matches[1], $line];
        }

        return [$matches[1], (int) $matches[2]];
    }
}
