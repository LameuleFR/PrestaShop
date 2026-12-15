<?php
/**
 * For the full copyright and license information, please view the
 * docs/licenses/LICENSE.txt file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Tests\Unit\Adapter\Module\CompatibilityCheck;

use PHPUnit\Framework\TestCase;
use PrestaShop\PrestaShop\Adapter\Module\CompatibilityCheck\ModuleCheckRecorder;
use PrestaShop\PrestaShop\Core\Module\CompatibilityCheck\ModuleCheckContext;
use PrestaShop\PrestaShop\Core\Module\CompatibilityCheck\ModuleCheckOutcome;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

class ModuleCheckRecorderTest extends TestCase
{
    private string $projectDir;

    private ModuleCheckRecorder $recorder;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/ps_module_check_' . bin2hex(random_bytes(4));
        (new Filesystem())->mkdir($this->projectDir . '/modules');
        $this->recorder = $this->createRecorder(['mc_foo', 'mc_foobar', 'mc_bar']);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectDir);
    }

    public function testFailureNamesTheFileRelativeToTheShop(): void
    {
        $this->recorder->fail('mc_foo', 'Bad ' . $this->projectDir . '\\modules/mc_foo\\a.php', $this->projectDir . '\\modules//mc_foo\\a.php', 4);

        $this->assertResult('mc_foo', 'failed', 'Bad modules/mc_foo/a.php', 'modules/mc_foo/a.php', 4);
    }

    public function testFatalErrorInAModuleFileBlamesThatModuleOnly(): void
    {
        $this->recorder->fatalError('Cannot redeclare mc_foobar::a()', $this->projectDir . '/modules/mc_foobar/mc_foobar.php', 7, null);

        $this->assertResult('mc_foobar', 'failed', 'Cannot redeclare mc_foobar::a()', 'modules/mc_foobar/mc_foobar.php', 7);
        $this->assertSame(['mc_foo', 'mc_bar'], $this->recorder->getPendingModules(), 'checked again in another process');
    }

    public function testFatalErrorInAnotherModuleFileBlamesTheModuleBeingChecked(): void
    {
        $this->recorder->pass('mc_foo');

        $this->recorder->fatalError('Cannot declare class Ps_Other, because the name is already in use', $this->projectDir . '/modules/ps_other/ps_other.php', 32, 'mc_bar');

        $result = $this->recorder->getOutcome()->modules['mc_bar'] ?? [];
        $this->assertSame(['failed', 'modules/mc_bar/mc_bar.php', null, ModuleCheckOutcome::REASON_LOADED_BY_MODULE], [$result['status'] ?? null, $result['file'] ?? null, $result['line'] ?? null, $result['code'] ?? null]);
        $this->assertSame([
            '%error%' => 'Cannot declare class Ps_Other, because the name is already in use',
            '%file%' => 'modules/ps_other/ps_other.php:32',
            '%module%' => 'mc_bar',
        ], $result['parameters'] ?? null);
        $this->assertSame(['mc_foobar'], $this->recorder->getPendingModules());
    }

    public function testFailureFoundInTheTraceBlamesTheModuleCallingTheBrokenCode(): void
    {
        $exception = $this->throwFrom($this->projectDir . '/modules/mc_bar/mc_bar.php');

        $this->recorder->exception(new RuntimeException('Invalid service', 0, $exception));

        $this->assertResult('mc_bar', 'failed', 'Invalid service', 'modules/mc_bar/mc_bar.php', 2);
    }

    public function testModuleThatIsNotCheckedStopsTheCheck(): void
    {
        $this->recorder->exception(new RuntimeException('The file "' . $this->projectDir . '/modules/ps_other/config/services.yml" does not contain valid YAML.'));

        $outcome = $this->recorder->getOutcome();
        $this->assertSame(['mc_foo', 'mc_foobar', 'mc_bar'], $outcome->getModuleNames());
        $this->assertSame('not_run', $outcome->modules['mc_foo']['status']);
        $this->assertSame(ModuleCheckOutcome::REASON_UNCHECKED_MODULE_BREAKS_SHOP, $outcome->modules['mc_foo']['code']);
        $this->assertSame(['%module%' => 'ps_other', '%error%' => 'The file "modules/ps_other/config/services.yml" does not contain valid YAML.'], $outcome->modules['mc_foo']['parameters']);
        $this->assertSame('modules/ps_other/config/services.yml', $outcome->modules['mc_foo']['file']);
    }

    public function testFailureNoModuleExplainsIsLeftToTheParentProcess(): void
    {
        $this->recorder->exception(new RuntimeException('Service "foo" not found'));

        $outcome = $this->recorder->getOutcome();
        $this->assertSame([], $outcome->getModuleNames());
        $this->assertSame(ModuleCheckOutcome::STOP_ERROR, $outcome->stop['kind'] ?? null);
        $this->assertSame('Service "foo" not found', $outcome->stop['reason'] ?? null);
    }

    public function testFatalErrorWithoutModuleFileBlamesTheModuleBeingChecked(): void
    {
        $this->recorder->fatalError('Class "Foo" not found', $this->projectDir . '/classes/Foo.php', 3, 'mc_bar');

        $this->assertResult('mc_bar', 'failed', 'Class "Foo" not found', 'classes/Foo.php', 3);
    }

    public function testResourceLimitSaysNothingAboutTheModules(): void
    {
        $this->recorder->pass('mc_foo');

        $this->recorder->fatalError('Allowed memory size of 134217728 bytes exhausted', $this->projectDir . '/modules/mc_bar/mc_bar.php', 3, 'mc_bar');

        $this->assertResult('mc_foo', 'passed', null, null, null);
        $this->assertSame(['mc_foobar', 'mc_bar'], $this->recorder->getPendingModules(), 'checked one by one by the parent process');
        $this->assertSame(ModuleCheckOutcome::STOP_LIMIT, $this->recorder->getOutcome()->stop['kind'] ?? null);
        $this->assertSame('Allowed memory size of 134217728 bytes exhausted', $this->recorder->getOutcome()->stop['reason'] ?? null);
    }

    public function testExitInAModuleFailsIt(): void
    {
        $this->recorder->stopped('mc_bar', $this->projectDir . '/modules/mc_bar/controllers/front/a.php');

        $outcome = $this->recorder->getOutcome();
        $this->assertSame(['mc_bar'], $outcome->getModuleNames());
        $this->assertSame(ModuleCheckOutcome::REASON_STOPPED_IN_MODULE, $outcome->modules['mc_bar']['code']);
        $this->assertSame('modules/mc_bar/controllers/front/a.php', $outcome->modules['mc_bar']['file']);
    }

    /**
     * @dataProvider provideLastIncludedFiles
     */
    public function testExitWhileTheShopStartsIsLeftToTheParentProcess(string $lastIncludedFile, ?string $expectedFile): void
    {
        $this->recorder->stopped(null, null, $this->projectDir . $lastIncludedFile);

        $outcome = $this->recorder->getOutcome();
        $this->assertSame([], $outcome->getModuleNames());
        $this->assertSame(['kind' => ModuleCheckOutcome::STOP_EXIT, 'reason' => null, 'file' => $expectedFile, 'line' => null], $outcome->stop);
    }

    public static function provideLastIncludedFiles(): iterable
    {
        yield 'file of a module' => ['/modules/mc_bar/src/Entity/index.php', 'modules/mc_bar/src/Entity/index.php'];
        yield 'file of the shop' => ['/vendor/autoload.php', null];
    }

    public function testClassAlreadyDeclaredByAnotherCheckedModuleIsCheckedAgainAlone(): void
    {
        $className = 'McSharedHelper' . bin2hex(random_bytes(4));
        $file = $this->projectDir . '/modules/mc_foo/controllers/front/display.php';
        (new Filesystem())->dumpFile($file, "<?php\nclass $className {}\n");
        require $file;

        $this->recorder->fatalError('Cannot declare class ' . $className . ', because the name is already in use', $this->projectDir . '/modules/mc_bar/controllers/front/display.php', 2, 'mc_bar', true);

        $this->assertSame([], $this->recorder->getOutcome()->getModuleNames());
        $this->assertNull($this->recorder->getOutcome()->stop);
    }

    public function testClassOfAMainFileAlreadyDeclaredByAnotherCheckedModuleFails(): void
    {
        $className = 'McSharedHelper' . bin2hex(random_bytes(4));
        $file = $this->projectDir . '/modules/mc_foo/mc_foo.php';
        (new Filesystem())->dumpFile($file, "<?php\nclass $className {}\n");
        require $file;

        $this->recorder->fatalError('Cannot declare class ' . $className . ', because the name is already in use', $this->projectDir . '/modules/mc_bar/mc_bar.php', 2, 'mc_bar');

        $result = $this->recorder->getOutcome()->modules['mc_bar'] ?? [];
        $this->assertSame(['failed', 'modules/mc_bar/mc_bar.php', 2, ModuleCheckOutcome::REASON_ALREADY_DECLARED_BY_MODULE], [$result['status'] ?? null, $result['file'] ?? null, $result['line'] ?? null, $result['code'] ?? null]);
        $this->assertSame(['%error%' => 'Cannot declare class ' . $className . ', because the name is already in use', '%module%' => 'mc_foo'], $result['parameters'] ?? null);
    }

    public function testClassAlreadyDeclaredByTheShopFailsTheModule(): void
    {
        $this->recorder->fatalError('Cannot declare class Product, because the name is already in use', $this->projectDir . '/modules/mc_bar/classes/Product.php', 2, 'mc_bar');

        $this->assertResult('mc_bar', 'failed', 'Cannot declare class Product, because the name is already in use', 'modules/mc_bar/classes/Product.php', 2);
    }

    public function testModulesDirectoryIsAlsoFoundByItsRealPath(): void
    {
        $link = $this->projectDir . '/linked-modules';
        if (!@symlink($this->projectDir . '/modules', $link)) {
            $this->markTestSkipped('This system does not allow symbolic links.');
        }
        $recorder = new ModuleCheckRecorder(new ModuleCheckContext(['mc_foo'], [], $this->projectDir . '/var/module-check/0123456789abcdef', $link . '/', $link . '/'), $this->projectDir);

        $recorder->fatalError('syntax error', (string) realpath($link) . '/mc_foo/mc_foo.php', 3, null);

        $this->assertSame('failed', $recorder->getOutcome()->modules['mc_foo']['status'] ?? null);
    }

    public function testFileOfAStagedModuleIsWrittenWhereItWouldBeOnceInstalled(): void
    {
        $stagedDir = $this->projectDir . '/var/module-check/fedcba9876543210/staged/mc_new';
        $modulesDir = $this->projectDir . '/var/module-check/0123456789abcdef/modules/';
        $this->recorder = $this->createRecorder(['ps_other', 'mc_new'], ['mc_new' => $stagedDir], $modulesDir);

        $this->recorder->fatalError('syntax error in ' . $stagedDir . '\\views/a.php', $stagedDir . '/views/a.php', 5, null);

        $this->assertResult('mc_new', 'failed', 'syntax error in modules/mc_new/views/a.php', 'modules/mc_new/views/a.php', 5);
    }

    public function testDirectoryOfAStagedModuleEndingAMessageIsWrittenAsInstalled(): void
    {
        $stagedDir = $this->projectDir . '/var/module-check/fedcba9876543210/staged/mc_new';
        $this->recorder = $this->createRecorder(['mc_new'], ['mc_new' => $stagedDir]);

        $this->recorder->fail('mc_new', 'Shop root not found above ' . $stagedDir, null, null);

        $this->assertResult('mc_new', 'failed', 'Shop root not found above modules/mc_new', null, null);
    }

    public function testFileFoundThroughTheModulesDirectoryOfTheCheckIsWrittenAsInstalled(): void
    {
        $modulesDir = $this->projectDir . '/var/module-check/0123456789abcdef/modules/';
        $this->recorder = $this->createRecorder(['ps_other', 'mc_new'], ['mc_new' => $this->projectDir . '/var/module-check/fedcba9876543210/staged/mc_new'], $modulesDir);

        $this->recorder->fatalError('syntax error', $modulesDir . 'ps_other/ps_other.php', 5, null);

        $this->assertResult('ps_other', 'failed', 'syntax error', 'modules/ps_other/ps_other.php', 5);
    }

    public function testInstalledFilesOfAStagedModuleAlreadyLoadedAreReported(): void
    {
        $this->recorder->liveFilesLoaded('mc_foo', $this->projectDir . '/modules/mc_foo/functions.php');

        $outcome = $this->recorder->getOutcome();
        $this->assertSame('not_run', $outcome->modules['mc_foo']['status']);
        $this->assertSame(['%file%' => 'modules/mc_foo/functions.php'], $outcome->modules['mc_foo']['parameters']);
    }

    /**
     * @param string[] $moduleNames
     * @param array<string, string> $stagedModules
     */
    private function createRecorder(array $moduleNames, array $stagedModules = [], ?string $modulesDir = null): ModuleCheckRecorder
    {
        return new ModuleCheckRecorder(new ModuleCheckContext($moduleNames, $stagedModules, $this->projectDir . '/var/module-check/0123456789abcdef', $modulesDir ?? $this->projectDir . '/modules/', $this->projectDir . '/modules/'), $this->projectDir);
    }

    private function throwFrom(string $file): RuntimeException
    {
        (new Filesystem())->dumpFile($file, "<?php\nreturn new RuntimeException('From the module');\n");

        return require $file;
    }

    private function assertResult(string $moduleName, string $status, ?string $reason, ?string $file, ?int $line): void
    {
        $result = $this->recorder->getOutcome()->modules[$moduleName] ?? null;
        $this->assertNotNull($result, $moduleName . ' has no result');
        $this->assertSame([$status, $reason, $file, $line], [$result['status'], $result['reason'], $result['file'], $result['line']]);
    }
}
