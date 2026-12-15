<?php
/**
 * For the full copyright and license information, please view the
 * docs/licenses/LICENSE.txt file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Tests\Integration\Core\Module\CompatibilityCheck;

use PrestaShop\PrestaShop\Core\Module\CompatibilityCheck\ModuleCheckWorkspace;
use PrestaShop\PrestaShop\Core\Module\CompatibilityCheck\ModuleCompatibilityChecker;
use PrestaShop\PrestaShop\Core\Module\CompatibilityCheck\ModuleCompatibilityReport;
use PrestaShop\PrestaShop\Core\Module\SourceHandler\ModuleZip;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use ZipArchive;

/**
 * The real check process, on the test shop: each case is a module breaking the shop in its own way. The modules are
 * written in the modules directory for the test only (git ignores modulecheck_*).
 */
class ModuleCompatibilityCheckerTest extends KernelTestCase
{
    private Filesystem $filesystem;

    /** @var string[] */
    private array $paths = [];

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        self::bootKernel();
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->paths);
        parent::tearDown();
    }

    public function testHealthyModulePasses(): void
    {
        $this->writeModule('modulecheck_healthy', [
            'controllers/front/display.php' => "<?php\nclass Modulecheck_healthyDisplayModuleFrontController extends ModuleFrontController\n{\n}\n",
            // "class Link" in a comment is not the declaration
            'override/classes/Link.php' => "<?php\n/**\n * Override of class Link\n */\nclass Link extends LinkCore\n{\n    public function getModuleCheckValue(): int\n    {\n        return Link::class === 'Link' ? 1 : 0;\n    }\n}\n",
            'views/templates/hook/block.tpl' => "<div>{l s='Hello' mod='modulecheck_healthy'} {displayPrice price=\$price}</div>\n",
            'views/templates/admin/page.html.twig' => "{% extends '@PrestaShop/Admin/layout.html.twig' %}\n{% block content %}{{ 'Hello'|trans({}, 'Admin.Global') }}{% endblock %}\n",
        ], "throw new Exception('Needs a cart');");

        $report = $this->getChecker()->check(['ps_banner', 'modulecheck_healthy']);

        $this->assertSame(['ps_banner', 'modulecheck_healthy'], $report->getModuleNamesWithStatus(ModuleCompatibilityReport::STATUS_PASSED), $this->describe($report));
        $this->assertSame([], glob(_PS_ROOT_DIR_ . '/var/module-check/*') ?: [], 'the workspaces are removed');
    }

    /**
     * @dataProvider provideBrokenModules
     */
    public function testBrokenModuleFailsWithTheFileAtFault(array $files, string $reason, string $file, ?int $line, string $constructorCode = ''): void
    {
        $this->writeModule('modulecheck_broken', $files, $constructorCode);

        $report = $this->getChecker()->check(['ps_banner', 'modulecheck_broken']);

        $this->assertSame(ModuleCompatibilityReport::STATUS_PASSED, $report->getStatus('ps_banner'), $this->describe($report));
        $this->assertFailure($report, 'modulecheck_broken', $reason, $file, $line);
    }

    public static function provideBrokenModules(): iterable
    {
        yield 'admin controller' => [
            ['controllers/admin/AdminModulecheckController.php' => "<?php\nclass AdminModulecheckController extends NoSuchParentController\n{\n}\n"],
            'Class "NoSuchParentController" not found',
            'controllers/admin/AdminModulecheckController.php',
            2,
        ];
        yield 'constructor calling a removed method' => [
            [],
            'Call to undefined method Tools::methodRemovedFromTheCore()',
            'modulecheck_broken.php',
            9,
            'Tools::methodRemovedFromTheCore();',
        ];
        yield 'constructor declaring an incompatible class with eval()' => [
            [],
            'must be compatible with ModuleCore::install()',
            'modulecheck_broken.php',
            9,
            "eval('class ModulecheckEvalChild extends Module { public function install(int \$x) {} }');",
        ];
        yield 'constructor including the main file of another module' => [
            [],
            'Cannot declare class Ps_Banner, because the name is already in use in tests/Resources/modules/ps_banner/ps_banner.php:',
            'modulecheck_broken.php',
            null,
            "require _PS_MODULE_DIR_ . 'ps_banner/ps_banner.php';",
        ];
        yield 'constructor raising E_USER_ERROR' => [
            [],
            'Stopped by the module',
            'modulecheck_broken.php',
            9,
            "trigger_error('Stopped by the module', E_USER_ERROR);",
        ];
        yield 'constructor calling exit' => [
            [],
            'PHP was stopped (exit or die) while the module was checked.',
            'modulecheck_broken.php',
            null,
            'exit;',
        ];
        yield 'front controller' => [
            ['controllers/front/display.php' => "<?php\nclass Modulecheck_brokenDisplayModuleFrontController extends ModuleFrontController\n{\n    public function initContent(int \$wrong): void\n    {\n    }\n}\n"],
            'must be compatible with ModuleFrontControllerCore::initContent()',
            'controllers/front/display.php',
            4,
        ];
        yield 'front services' => [
            ['config/front/services.yml' => "services:\n  - this is not: [ valid\n"],
            'does not contain valid YAML',
            'config/front/services.yml',
            null,
        ];
        yield 'main class' => [
            ['modulecheck_broken.php' => "<?php\nclass Modulecheck_broken extends Module\n{\n    public function broken()\n    {\n        return [1, 2;\n    }\n}\n"],
            'syntax error',
            'modulecheck_broken.php',
            6,
        ];
        yield 'override' => [
            ['override/classes/Link.php' => "<?php\nclass Link extends LinkCore\n{\n    public function getPageLink(array \$controller)\n    {\n        return '';\n    }\n}\n"],
            'Declaration of Link::getPageLink(array $controller) must be compatible with LinkCore::getPageLink',
            'override/classes/Link.php',
            4,
        ];
        yield 'services' => [
            ['config/services.yml' => "services:\n  - this is not: [ valid\n"],
            'does not contain valid YAML',
            'config/services.yml',
            null,
        ];
        yield 'smarty template' => [
            ['views/templates/hook/broken.tpl' => "<p>\n{if \$a}\n  {\$a|no_such_modifier}\n{/if}\n</p>\n"],
            "unknown modifier 'no_such_modifier'",
            'views/templates/hook/broken.tpl',
            3,
        ];
        yield 'twig template' => [
            ['views/templates/admin/broken.html.twig' => "<div>\n{{ product|no_such_filter }}\n</div>\n"],
            'Unknown "no_such_filter" filter.',
            'views/templates/admin/broken.html.twig',
            2,
        ];
    }

    public function testModulesOverridingTheSameClassAreCheckedEach(): void
    {
        foreach (['modulecheck_ova' => 'getModuleCheckA', 'modulecheck_ovb' => 'getModuleCheckB'] as $moduleName => $method) {
            $this->writeModule($moduleName, ['override/classes/Cart.php' => "<?php\nclass Cart extends CartCore\n{\n    public function $method(): int\n    {\n        return 1;\n    }\n}\n"]);
        }

        $report = $this->getChecker()->check(['modulecheck_ova', 'modulecheck_ovb']);

        $this->assertSame(['modulecheck_ova', 'modulecheck_ovb'], $report->getModuleNamesWithStatus(ModuleCompatibilityReport::STATUS_PASSED), $this->describe($report));
    }

    public function testControllersOfTwoModulesDeclaringTheSameClassPass(): void
    {
        foreach (['modulecheck_sha', 'modulecheck_shb'] as $moduleName) {
            $this->writeModule($moduleName, ['controllers/front/display.php' => "<?php\nclass ModulecheckSharedHelper\n{\n}\nclass {$moduleName}DisplayModuleFrontController extends ModuleFrontController\n{\n}\n"]);
        }

        $report = $this->getChecker()->check(['modulecheck_sha', 'modulecheck_shb']);

        $this->assertSame(['modulecheck_sha', 'modulecheck_shb'], $report->getModuleNamesWithStatus(ModuleCompatibilityReport::STATUS_PASSED), $this->describe($report));
    }

    public function testFilesOfTheCheckedModulesDoNotChange(): void
    {
        $this->writeModule('modulecheck_entity', [
            // Removed by the admin container build from the enabled modules, which the check enables
            'src/Entity/index.php' => "<?php\nheader('Location: ../');\nexit;\n",
            'src/Entity/Thing.php' => "<?php\nnamespace ModulecheckEntity\\Entity;\n\nclass Thing\n{\n}\n",
        ]);
        $before = $this->hashFiles(_PS_MODULE_DIR_ . 'modulecheck_entity');

        $report = $this->getChecker()->check(['modulecheck_entity']);

        $this->assertSame(ModuleCompatibilityReport::STATUS_PASSED, $report->getStatus('modulecheck_entity'), $this->describe($report));
        $this->assertSame($before, $this->hashFiles(_PS_MODULE_DIR_ . 'modulecheck_entity'));
        $this->assertArrayHasKey('src/Entity/index.php', $before);
    }

    public function testMainFilesOfTwoModulesDeclaringTheSameClassFail(): void
    {
        foreach (['modulecheck_dupa', 'modulecheck_dupb'] as $moduleName) {
            $class = ucfirst($moduleName);
            $this->writeModule($moduleName, [$moduleName . '.php' => "<?php\nclass ModulecheckDuplicateHelper\n{\n}\nclass $class extends Module\n{\n}\n"]);
        }

        $report = $this->getChecker()->check(['modulecheck_dupa', 'modulecheck_dupb']);

        $this->assertSame(ModuleCompatibilityReport::STATUS_PASSED, $report->getStatus('modulecheck_dupa'), $this->describe($report));
        $this->assertFailure($report, 'modulecheck_dupb', 'the module modulecheck_dupa declares it too', 'modulecheck_dupb.php', 2);
    }

    public function testModuleStoppingTheShopWhileItStartsFails(): void
    {
        // API Platform loads the files of src/Entity while the admin container is built
        $this->writeModule('modulecheck_exit', ['src/Entity/Stop.php' => "<?php\nexit;\n"]);
        $this->writeModule('modulecheck_good', []);

        $report = $this->getChecker()->check(['modulecheck_exit', 'modulecheck_good']);

        $this->assertSame(ModuleCompatibilityReport::STATUS_PASSED, $report->getStatus('modulecheck_good'), $this->describe($report));
        $this->assertFailure($report, 'modulecheck_exit', 'PHP was stopped (exit or die) while the shop was starting with this module.', 'src/Entity/Stop.php', null);
    }

    public function testFailureNoFileExplainsOnlyFailsTheModuleAtFault(): void
    {
        $this->writeModule('modulecheck_badservice', ['config/services.yml' => "services:\n  modulecheck_badservice.thing:\n    class: ArrayObject\n    public: true\n    arguments: ['@modulecheck_missing_service']\n"]);
        $this->writeModule('modulecheck_good', []);

        $report = $this->getChecker()->check(['modulecheck_badservice', 'modulecheck_good']);

        $this->assertSame(ModuleCompatibilityReport::STATUS_PASSED, $report->getStatus('modulecheck_good'), $this->describe($report));
        $this->assertFailure($report, 'modulecheck_badservice', 'modulecheck_missing_service', 'config/services.yml', 2);
    }

    public function testCheckThatCannotFinishIsNotRun(): void
    {
        $container = self::getContainer();
        $checker = new ModuleCompatibilityChecker(
            $container->get(ModuleCheckWorkspace::class),
            $container->getParameter('prestashop.module_dir'),
            $container->getParameter('kernel.project_dir'),
            $container->get('translator'),
            1
        );

        $report = $checker->check(['ps_banner']);

        $this->assertSame(ModuleCompatibilityReport::STATUS_NOT_RUN, $report->getStatus('ps_banner'));
        $this->assertSame('The check did not finish within its time limit (1 s).', $report->getReason('ps_banner'));
    }

    public function testCommandPrintsAJsonReport(): void
    {
        $this->writeModule('modulecheck_twig', ['views/templates/admin/broken.html.twig' => "<div>\n{{ product|no_such_filter }}\n</div>\n"]);
        $tester = new CommandTester((new Application(self::$kernel))->find('prestashop:module:check'));

        $exitCode = $tester->execute(['modules' => ['modulecheck_twig'], '--format' => 'json']);

        $this->assertSame(Command::FAILURE, $exitCode, $tester->getDisplay());
        $this->assertSame(['modules' => [[
            'module' => 'modulecheck_twig',
            'status' => 'failed',
            'reason' => 'Unknown "no_such_filter" filter.',
            'file' => 'tests/Resources/modules/modulecheck_twig/views/templates/admin/broken.html.twig',
            'line' => 2,
        ]]], json_decode($tester->getDisplay(), true));
    }

    /**
     * @dataProvider provideNewVersions
     */
    public function testNewVersionOfAnInstalledModuleIsCheckedInsteadOfTheInstalledOne(array $files, ?string $reason, ?string $file): void
    {
        $zipPath = $this->createZip('ps_banner', $files, _PS_MODULE_DIR_ . 'ps_banner');

        $report = $this->getChecker()->check(['ps_banner'], new ModuleZip($zipPath, 'ps_banner', false));

        $this->assertSame(['ps_banner'], $report->getModuleNames());
        if ($reason === null) {
            $this->assertSame(ModuleCompatibilityReport::STATUS_PASSED, $report->getStatus('ps_banner'), $this->describe($report));
        } else {
            $this->assertFailure($report, 'ps_banner', $reason, $file, 3);
        }
        $this->assertFileDoesNotExist(_PS_MODULE_DIR_ . 'ps_banner/views/templates/hook/new.tpl', 'the installed version does not change');
    }

    public static function provideNewVersions(): iterable
    {
        yield 'compatible' => [['views/templates/hook/new.tpl' => "<p>\n{if \$a}\n  {\$a|escape:'html'}\n{/if}\n</p>\n"], null, null];
        yield 'broken' => [['views/templates/hook/new.tpl' => "<p>\n{if \$a}\n  {\$a|no_such_modifier}\n{/if}\n</p>\n"], "unknown modifier 'no_such_modifier'", 'views/templates/hook/new.tpl'];
    }

    public function testCommandChecksAModuleArchive(): void
    {
        $zipPath = $this->createZip('modulecheck_zip', [
            'modulecheck_zip.php' => "<?php\nclass Modulecheck_zip extends Module\n{\n    public function __construct()\n    {\n        \$this->name = 'modulecheck_zip';\n        parent::__construct();\n        Tools::methodRemovedFromTheCore();\n    }\n}\n",
        ]);
        $tester = new CommandTester((new Application(self::$kernel))->find('prestashop:module:check'));

        $exitCode = $tester->execute(['modules' => ['ps_banner'], '--from-zip' => $zipPath, '--format' => 'json']);

        $this->assertSame(Command::FAILURE, $exitCode, $tester->getDisplay());
        $this->assertSame(['modules' => [
            ['module' => 'ps_banner', 'status' => 'passed', 'reason' => null, 'file' => null, 'line' => null],
            [
                'module' => 'modulecheck_zip',
                'status' => 'failed',
                'reason' => 'Call to undefined method Tools::methodRemovedFromTheCore()',
                'file' => 'tests/Resources/modules/modulecheck_zip/modulecheck_zip.php',
                'line' => 8,
            ],
        ]], json_decode($tester->getDisplay(), true));
        $this->assertDirectoryDoesNotExist(_PS_MODULE_DIR_ . 'modulecheck_zip', 'nothing is installed');
        $this->assertSame([], glob(_PS_ROOT_DIR_ . '/var/module-check/*') ?: [], 'the extracted files are removed');
    }

    /**
     * @param array<string, string> $files Content, by path in the module
     * @param string|null $baseDirectory Directory whose files the archive holds, before the given ones
     */
    private function createZip(string $moduleName, array $files, ?string $baseDirectory = null): string
    {
        $path = sys_get_temp_dir() . '/' . $moduleName . '_' . bin2hex(random_bytes(4)) . '.zip';
        $this->paths[] = $path;
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        if ($baseDirectory !== null) {
            foreach ((new Finder())->files()->in($baseDirectory) as $file) {
                $zip->addFile($file->getPathname(), $moduleName . '/' . str_replace('\\', '/', $file->getRelativePathname()));
            }
        }
        foreach ($files as $file => $content) {
            $zip->addFromString($moduleName . '/' . $file, $content);
        }
        $zip->close();

        return $path;
    }

    private function assertFailure(ModuleCompatibilityReport $report, string $moduleName, string $reason, string $file, ?int $line): void
    {
        $this->assertSame(ModuleCompatibilityReport::STATUS_FAILED, $report->getStatus($moduleName), $this->describe($report));
        $this->assertStringContainsString($reason, (string) $report->getReason($moduleName));
        $this->assertSame('tests/Resources/modules/' . $moduleName . '/' . $file, $report->getFile($moduleName));
        $this->assertSame($line, $report->getLine($moduleName));
    }

    /**
     * @return array<string, string> Hash of each file, by path in the directory
     */
    private function hashFiles(string $directory): array
    {
        $hashes = [];
        foreach ((new Finder())->files()->in($directory)->ignoreDotFiles(false)->sortByName() as $file) {
            $hashes[str_replace('\\', '/', $file->getRelativePathname())] = (string) md5_file($file->getPathname());
        }

        return $hashes;
    }

    private function describe(ModuleCompatibilityReport $report): string
    {
        return (string) json_encode($report, JSON_PRETTY_PRINT);
    }

    private function getChecker(): ModuleCompatibilityChecker
    {
        return self::getContainer()->get(ModuleCompatibilityChecker::class);
    }

    /**
     * @param array<string, string> $files Content, by path in the module
     */
    private function writeModule(string $moduleName, array $files, string $constructorCode = ''): void
    {
        $directory = _PS_MODULE_DIR_ . $moduleName;
        $this->paths[] = $directory;
        $class = ucfirst($moduleName);
        $files += [
            $moduleName . '.php' => "<?php\nclass $class extends Module\n{\n    public function __construct()\n    {\n        \$this->name = '$moduleName';\n        \$this->version = '1.0.0';\n        parent::__construct();\n        $constructorCode\n    }\n}\n",
        ];
        foreach ($files as $file => $content) {
            $this->filesystem->dumpFile($directory . '/' . $file, $content);
        }
    }
}
