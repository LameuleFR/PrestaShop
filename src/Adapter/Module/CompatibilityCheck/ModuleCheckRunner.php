<?php
/**
 * For the full copyright and license information, please view the
 * docs/licenses/LICENSE.txt file that was distributed with this source code.
 */

declare(strict_types=1);

namespace PrestaShop\PrestaShop\Adapter\Module\CompatibilityCheck;

use Context;
use Error;
use ErrorException;
use Exception;
use FilesystemIterator;
use Module as LegacyModule;
use PrestaShop\PrestaShop\Adapter\ContainerBuilder as LegacyContainerBuilder;
use PrestaShop\PrestaShop\Adapter\Environment;
use PrestaShop\PrestaShop\Core\Module\CompatibilityCheck\ModuleCheckOutcome;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Smarty;
use SmartyCompilerException;
use SmartyException;
use SplFileInfo;
use Symfony\Component\Routing\RouterInterface;
use Throwable;
use Twig\Environment as TwigEnvironment;
use Twig\Error\Error as TwigError;
use Twig\Loader\ArrayLoader;
use Twig\Source;

/**
 * The checks of a module compatibility check process, whose admin container was just built with the checked modules.
 *
 * @internal
 */
final class ModuleCheckRunner
{
    /** Suffix of the overrides declared under another name, which a fatal error message must not show */
    private const RENAMED_OVERRIDE_SUFFIX = 'ModuleCheckOverride';

    // Needs a web context (controller, cart...) the check does not have
    private const MISSING_CONTEXT_ERROR = '/^Call to a member function \w+\(\) on null$/';

    /**
     * Registered by config/smartyadmin.config.inc.php only. A module template may be rendered in the back office
     * (admin pages, displayAdmin* hooks) as well as in the front office: it is compiled with the plugins of both.
     */
    public const BACK_OFFICE_SMARTY_PLUGINS = [
        'block' => ['addJsDefL'],
        'function' => [
            'addJsDef',
            'convertPrice',
            'convertPriceWithCurrency',
            'displayAddressDetail',
            'displayPrice',
            'displayWtPrice',
            'displayWtPriceWithCurrency',
            'getAdminToken',
            'getHeightSize',
            'getWidthSize',
            'isBrightColor',
            'toolsConvertPrice',
        ],
        'modifier' => ['convertAndFormatPrice', 'secureReferrer'],
    ];

    /** Top-level module directories whose templates are never rendered by the shop */
    private const SKIPPED_DIRECTORIES = ['.git', '_dev', 'node_modules', 'test', 'tests', 'vendor'];

    private static ?string $loadingFile = null;

    private static bool $loadingController = false;

    private static int $renamedOverrides = 0;

    private ?Smarty $smarty = null;

    public function __construct(
        private readonly RouterInterface $router,
        private readonly TwigEnvironment $twig,
    ) {
    }

    /**
     * The file being loaded: a fatal error raised by its code belongs to it, even from eval()'d code.
     */
    public static function getLoadingFile(): ?string
    {
        return self::$loadingFile;
    }

    public static function isLoadingController(): bool
    {
        return self::$loadingController;
    }

    /**
     * Gives back their name to the overrides a PHP message names.
     */
    public static function restoreOverrideNames(string $message): string
    {
        return (string) preg_replace('/(\w+)' . self::RENAMED_OVERRIDE_SUFFIX . '\d+\b/', '$1', $message);
    }

    /**
     * Builds what every request of the shop builds with the modules, besides the admin container.
     *
     * @throws Throwable
     */
    public function checkShop(): void
    {
        $this->router->getRouteCollection();
        // The front office does not boot a Symfony kernel: it builds its own container, from the front services of the modules
        (new LegacyContainerBuilder(new Environment(false, null, 'front')))->buildContainer('front');
    }

    /**
     * Why the module breaks the shop, null when it passed.
     *
     * @return array{reason: string|null, file: string, line: int, code?: string, parameters?: array<string, string>}|null
     */
    public function checkModule(string $moduleName): ?array
    {
        return $this->loadMainClass($moduleName)
            ?? $this->checkOverrides($moduleName)
            ?? $this->loadControllers($moduleName)
            ?? $this->compileTemplates($moduleName);
    }

    /**
     * @return array{reason: string|null, file: string, line: int, code?: string, parameters?: array<string, string>}|null
     */
    private function loadMainClass(string $moduleName): ?array
    {
        $file = _PS_MODULE_DIR_ . $moduleName . '/' . $moduleName . '.php';
        // Same path as Module::getInstanceByName(), so that a class already loaded is not declared again
        $failure = class_exists($moduleName, false) ? null : $this->load($file);
        if ($failure !== null) {
            return $failure;
        }
        if (!class_exists($moduleName, false)) {
            return ['reason' => null, 'file' => $file, 'line' => 0, 'code' => ModuleCheckOutcome::REASON_CLASS_NOT_DECLARED, 'parameters' => ['%class%' => $moduleName]];
        }

        // A constructor that stops PHP (exit) is reported in the main file
        self::$loadingFile = $file;
        try {
            LegacyModule::getInstanceByName($moduleName);
        } catch (ErrorException $e) {
            // The admin kernel turns E_USER_ERROR into an exception, but it stops PHP in the front office
            if ($e->getSeverity() & (E_USER_ERROR | E_RECOVERABLE_ERROR)) {
                return ['reason' => ModuleCheckRecorder::describe($e)] + $this->locateInModule($e, $moduleName);
            }
        } catch (Exception) {
            // A constructor may need a web context (cart, controller) the check does not have
        } catch (Error $e) {
            if (!preg_match(self::MISSING_CONTEXT_ERROR, $e->getMessage())) {
                // E.g. a function, a method or a class the shop does not have any more
                return ['reason' => ModuleCheckRecorder::describe($e)] + $this->locateInModule($e, $moduleName);
            }
        } finally {
            self::$loadingFile = null;
        }

        return null;
    }

    /**
     * Where the module calls the code that failed.
     *
     * @return array{file: string, line: int}
     */
    private function locateInModule(Throwable $e, string $moduleName): array
    {
        // PHP gives the real path of a file loaded through a link
        $moduleDirs = [_PS_MODULE_DIR_ . $moduleName, realpath(_PS_MODULE_DIR_ . $moduleName) ?: _PS_MODULE_DIR_ . $moduleName];
        $moduleDirs = array_map(static fn (string $directory): string => str_replace('\\', '/', $directory) . '/', $moduleDirs);
        foreach ([['file' => $e->getFile(), 'line' => $e->getLine()], ...$e->getTrace()] as $frame) {
            $file = str_replace('\\', '/', $frame['file'] ?? '');
            foreach ($moduleDirs as $moduleDir) {
                if (PHP_OS_FAMILY === 'Windows' ? stripos($file, $moduleDir) === 0 : str_starts_with($file, $moduleDir)) {
                    return ['file' => $file, 'line' => $frame['line'] ?? 0];
                }
            }
        }

        return ['file' => $e->getFile(), 'line' => $e->getLine()];
    }

    /**
     * Declares each override of the module under a name of its own, so that PHP checks it against the core class.
     * An incompatible method is a fatal error: the process reports it on shutdown.
     *
     * @return array{reason: string, file: string, line: int}|null
     */
    private function checkOverrides(string $moduleName): ?array
    {
        foreach ($this->findOverrides(_PS_MODULE_DIR_ . $moduleName . '/override') as $className => $file) {
            if (!class_exists($className . 'Core')) {
                continue;
            }
            $code = $this->renameClass((string) file_get_contents($file), $className, $className . self::RENAMED_OVERRIDE_SUFFIX . ++self::$renamedOverrides);
            if ($code === null) {
                continue;
            }

            self::$loadingFile = $file;
            try {
                eval($code);
            } catch (Throwable $e) {
                return ['reason' => self::restoreOverrideNames(ModuleCheckRecorder::describe($e)), 'file' => $file, 'line' => $e->getLine()];
            } finally {
                self::$loadingFile = null;
            }
        }

        return null;
    }

    /**
     * @return string|null The code to eval(), null when it does not declare the class
     */
    private function renameClass(string $code, string $className, string $newName): ?string
    {
        $renamed = false;
        $afterClassKeyword = false;
        $result = '';
        foreach (token_get_all($code) as $token) {
            [$id, $text] = is_array($token) ? $token : [null, $token];
            if ($id === T_OPEN_TAG) {
                // eval() takes code without it, and the lines of a fatal error must stay those of the file
                $text = str_repeat("\n", substr_count($text, "\n"));
            }
            if ($afterClassKeyword && !in_array($id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                // Not the name of an anonymous class nor the "class" of Foo::class
                if ($id === T_STRING && !$renamed && strcasecmp($text, $className) === 0) {
                    $text = $newName;
                    $renamed = true;
                }
                $afterClassKeyword = false;
            }
            if ($id === T_CLASS) {
                $afterClassKeyword = true;
            }
            $result .= $text;
        }

        return $renamed ? $result : null;
    }

    /**
     * Loads the front controllers and the legacy admin controllers, as the dispatcher does.
     *
     * @return array{reason: string, file: string, line: int}|null
     */
    private function loadControllers(string $moduleName): ?array
    {
        foreach (['front', 'admin'] as $type) {
            foreach (glob(_PS_MODULE_DIR_ . $moduleName . '/controllers/' . $type . '/*.php') ?: [] as $file) {
                $name = basename($file, '.php');
                if ($name === 'index') {
                    continue;
                }
                $className = $type === 'front' ? $moduleName . $name . 'ModuleFrontController' : preg_replace('/(?<!Controller)$/', 'Controller', $name);
                // Two modules may declare the same admin controller: only one is loaded per request
                if (class_exists($className, false)) {
                    continue;
                }
                self::$loadingController = true;
                try {
                    $failure = $this->load($file);
                } finally {
                    self::$loadingController = false;
                }
                if ($failure !== null) {
                    return $failure;
                }
            }
        }

        return null;
    }

    /**
     * Compiles the templates of the module and their copies in the theme, without rendering them.
     *
     * @return array{reason: string, file: string, line: int}|null
     */
    private function compileTemplates(string $moduleName): ?array
    {
        $directories = [_PS_MODULE_DIR_ . $moduleName, _PS_THEME_DIR_ . 'modules/' . $moduleName];
        // @phpstan-ignore notIdentical.alwaysTrue
        if (_PS_PARENT_THEME_DIR_ !== '') {
            $directories[] = _PS_PARENT_THEME_DIR_ . 'modules/' . $moduleName;
        }

        foreach ($directories as $directory) {
            foreach ($this->findTemplates($directory) as $file) {
                try {
                    if (str_ends_with($file, '.tpl')) {
                        $this->getSmarty()->createTemplate('file:' . $file)->compileTemplateSource();
                    } else {
                        $this->compileTwigTemplate($file);
                    }
                } catch (TwigError $e) {
                    return ['reason' => $e->getRawMessage(), 'file' => $file, 'line' => max(0, $e->getTemplateLine())];
                } catch (SmartyCompilerException $e) {
                    return ['reason' => ModuleCheckRecorder::describe($e), 'file' => $file, 'line' => $e->getLine()];
                } catch (SmartyException $e) {
                    return ['reason' => ModuleCheckRecorder::describe($e), 'file' => $file, 'line' => 0];
                } catch (Throwable $e) {
                    return ['reason' => ModuleCheckRecorder::describe($e), 'file' => $e->getFile(), 'line' => $e->getLine()];
                }
            }
        }

        return null;
    }

    /**
     * @return array{reason: string, file: string, line: int}|null
     */
    private function load(string $file): ?array
    {
        self::$loadingFile = $file;
        try {
            require_once $file;
        } catch (Throwable $e) {
            return ['reason' => ModuleCheckRecorder::describe($e), 'file' => $e->getFile(), 'line' => $e->getLine()];
        } finally {
            self::$loadingFile = null;
        }

        return null;
    }

    /**
     * The other templates a template uses (extends, include) are only loaded when it is rendered.
     */
    private function compileTwigTemplate(string $file): void
    {
        $code = (string) file_get_contents($file);
        $loader = $this->twig->getLoader();
        // The compiler asks the loader for the cache key of the template, whatever its path
        $this->twig->setLoader(new ArrayLoader([$file => $code]));
        try {
            $this->twig->compileSource(new Source($code, $file, $file));
        } finally {
            $this->twig->setLoader($loader);
        }
    }

    private function getSmarty(): Smarty
    {
        if ($this->smarty === null) {
            $this->smarty = Context::getContext()->smarty;
            $this->smarty->force_compile = true;
            foreach (self::BACK_OFFICE_SMARTY_PLUGINS as $type => $names) {
                foreach ($names as $name) {
                    if (!isset($this->smarty->registered_plugins[$type][$name])) {
                        // Only compiled, never rendered
                        $this->smarty->registerPlugin($type, $name, static fn (): string => '');
                    }
                }
            }
        }

        return $this->smarty;
    }

    /**
     * @return array<string, string> Path of each override, by class name
     */
    private function findOverrides(string $directory): array
    {
        $overrides = [];
        foreach (['classes', 'controllers'] as $type) {
            if (!is_dir($directory . '/' . $type)) {
                continue;
            }

            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory . '/' . $type, FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() === 'php' && $file->getBasename() !== 'index.php') {
                    $overrides[$file->getBasename('.php')] = $file->getPathname();
                }
            }
        }

        return $overrides;
    }

    /**
     * @return string[] Smarty and Twig templates, sorted
     */
    private function findTemplates(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }

        $directoryIterator = new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            static fn (SplFileInfo $current, string $key, RecursiveDirectoryIterator $iterator): bool => !$iterator->hasChildren()
                || $iterator->getSubPath() !== ''
                || !in_array(strtolower($current->getFilename()), self::SKIPPED_DIRECTORIES, true)
        );
        $templates = [];
        foreach (new RecursiveIteratorIterator($directoryIterator) as $file) {
            if (str_ends_with($file->getFilename(), '.tpl') || str_ends_with($file->getFilename(), '.twig')) {
                $templates[] = $file->getPathname();
            }
        }
        sort($templates);

        return $templates;
    }
}
