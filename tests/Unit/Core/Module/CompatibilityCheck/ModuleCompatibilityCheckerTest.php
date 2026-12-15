<?php
/**
 * For the full copyright and license information, please view the
 * docs/licenses/LICENSE.txt file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Tests\Unit\Core\Module\CompatibilityCheck;

use PrestaShop\PrestaShop\Core\Module\CompatibilityCheck\ModuleCheckWorkspace;
use PrestaShop\PrestaShop\Core\Module\CompatibilityCheck\ModuleCompatibilityChecker;
use PrestaShop\PrestaShop\Core\Module\CompatibilityCheck\ModuleCompatibilityReport;
use PrestaShop\PrestaShop\Core\Module\Exception\ModuleErrorException;
use PrestaShop\PrestaShop\Core\Module\SourceHandler\ModuleZip;
use ZipArchive;

class ModuleCompatibilityCheckerTest extends ModuleCheckTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->writeModule($this->modulesDir, 'ps_foo');
        $this->writeModule($this->modulesDir, 'ps_bar');
    }

    public function testModulesPassingTheCheck(): void
    {
        $this->answer('passed');

        $report = $this->createChecker()->check(['ps_foo', 'ps_bar']);

        $this->assertSame(['ps_foo', 'ps_bar'], $report->getModuleNamesWithStatus(ModuleCompatibilityReport::STATUS_PASSED));
        $this->assertSame(['ps_foo,ps_bar'], $this->getRunModules(), 'one process for all the modules');
        $this->assertDirectoryDoesNotExist($this->projectDir . '/var/module-check', 'the workspace is removed');
    }

    /**
     * @dataProvider provideMemoryLimits
     */
    public function testProcessGetsTheMemoryOfThisOneButAtLeast512M(string $memoryLimit, string $expected): void
    {
        $this->answer('passed');
        $previous = (string) ini_get('memory_limit');
        ini_set('memory_limit', $memoryLimit);
        try {
            $this->createChecker()->check(['ps_foo']);
        } finally {
            ini_set('memory_limit', $previous);
        }

        $this->assertSame(['ps_foo|' . $expected . '|'], $this->getRuns());
    }

    public static function provideMemoryLimits(): iterable
    {
        yield 'default of the command line' => ['128M', '536870912'];
        yield 'more' => ['2G', '2147483648'];
        yield 'unlimited' => ['-1', '-1'];
    }

    /**
     * @dataProvider provideModulesTheShopLoads
     *
     * @param string[] $checkedModules
     * @param string[] $enabledModules
     */
    public function testModuleWithEntityIndexFilesIsCheckedFromACopyWhenTheShopLoadsIt(array $checkedModules, array $enabledModules, string $copiedModules): void
    {
        $this->answer('passed');
        $this->enable($enabledModules);
        $this->filesystem->dumpFile($this->modulesDir . 'ps_bar/src/Entity/index.php', '<?php exit;');

        $report = $this->createChecker(60, $enabledModules)->check($checkedModules);

        if (str_contains((string) $report->getReason('ps_foo'), 'symbolic links')) {
            $this->markTestSkipped('PHP cannot create a link here.');
        }
        $this->assertSame($checkedModules, $report->getModuleNamesWithStatus(ModuleCompatibilityReport::STATUS_PASSED));
        $this->assertSame([$copiedModules], array_map(static fn (string $run): string => explode('|', $run)[2], $this->getRuns()));
        $this->assertFileExists($this->modulesDir . 'ps_bar/src/Entity/index.php', 'the file the shop removes is removed from the copy');
        $this->assertDirectoryDoesNotExist($this->projectDir . '/var/module-check', 'the copy is removed');
    }

    public static function provideModulesTheShopLoads(): iterable
    {
        yield 'checked' => [['ps_foo', 'ps_bar'], [], 'ps_bar'];
        yield 'enabled' => [['ps_foo'], ['ps_bar'], 'ps_bar'];
        yield 'neither checked nor enabled: never loaded' => [['ps_foo'], [], ''];
    }

    public function testModuleKilledWhileCheckedFailsAndTheOthersAreCheckedAgain(): void
    {
        $this->answer('kill:ps_foo');

        $report = $this->createChecker()->check(['ps_foo', 'ps_bar']);

        $this->assertSame(['ps_foo,ps_bar', 'ps_bar'], $this->getRunModules());
        $this->assertSame(ModuleCompatibilityReport::STATUS_FAILED, $report->getStatus('ps_foo'));
        $this->assertSame('PHP stopped abruptly while the module was checked (exit code 1).', $report->getReason('ps_foo'));
        $this->assertSame(ModuleCompatibilityReport::STATUS_PASSED, $report->getStatus('ps_bar'));
    }

    public function testModuleNeverEndingIsNotRunAndNotCheckedAgain(): void
    {
        $this->answer('hang:ps_bar');

        $report = $this->createChecker(2)->check(['ps_foo', 'ps_bar']);

        $this->assertSame(['ps_foo,ps_bar'], $this->getRunModules());
        $this->assertSame(ModuleCompatibilityReport::STATUS_PASSED, $report->getStatus('ps_foo'), 'checked before it');
        $this->assertSame(ModuleCompatibilityReport::STATUS_NOT_RUN, $report->getStatus('ps_bar'));
        $this->assertSame('The check did not finish within its time limit (2 s).', $report->getReason('ps_bar'));
        $this->assertDirectoryDoesNotExist($this->projectDir . '/var/module-check', 'the workspace of the killed process is removed');
    }

    /**
     * @dataProvider provideStopsWhileTheShopStarts
     */
    public function testModuleStoppingTheShopAloneFailsWhenTheShopStartsWithoutIt(string $answer, string $reason, ?string $file): void
    {
        $this->answer($answer . ':ps_bar');

        $report = $this->createChecker()->check(['ps_foo', 'ps_bar']);

        $this->assertSame(['ps_foo,ps_bar', 'ps_foo', 'ps_bar', ''], $this->getRunModules(), 'each module alone, then the shop without them');
        $this->assertSame(ModuleCompatibilityReport::STATUS_PASSED, $report->getStatus('ps_foo'));
        $this->assertSame(ModuleCompatibilityReport::STATUS_FAILED, $report->getStatus('ps_bar'));
        $this->assertSame($reason, $report->getReason('ps_bar'));
        $this->assertSame($file, $report->getFile('ps_bar'));
    }

    public static function provideStopsWhileTheShopStarts(): iterable
    {
        yield 'error naming no module' => ['shop', 'Service "foo" not found', null];
        yield 'exit' => ['exit', 'PHP was stopped (exit or die) while the shop was starting with this module.', 'modules/ps_bar/src/Entity/a.php'];
        yield 'crash' => ['die', 'PHP stopped abruptly while the shop was starting with this module (exit code 1).', null];
    }

    public function testServiceNamedByTheErrorIsFoundInTheModule(): void
    {
        $this->answer('shop:ps_foo');
        $this->filesystem->dumpFile($this->modulesDir . 'ps_foo/config/admin/services.yml', "services:\n  'foo':\n    class: Foo\n");

        $report = $this->createChecker()->check(['ps_foo']);

        $this->assertSame(['ps_foo', ''], $this->getRunModules());
        $this->assertSame('modules/ps_foo/config/admin/services.yml', $report->getFile('ps_foo'));
        $this->assertSame(2, $report->getLine('ps_foo'));
    }

    public function testModuleReachingALimitAloneIsNotRunAndTheOthersPass(): void
    {
        $this->answer('limit:ps_bar');

        $report = $this->createChecker()->check(['ps_foo', 'ps_bar']);

        $this->assertSame(['ps_foo,ps_bar', '', 'ps_foo', 'ps_bar'], $this->getRunModules());
        $this->assertSame(ModuleCompatibilityReport::STATUS_PASSED, $report->getStatus('ps_foo'));
        $this->assertSame(ModuleCompatibilityReport::STATUS_NOT_RUN, $report->getStatus('ps_bar'));
        $this->assertSame('The module used more than 128 MB of memory while it was checked.', $report->getReason('ps_bar'));
    }

    /**
     * @dataProvider provideMemoryExhaustions
     */
    public function testMemoryLimitIsToRaiseOnlyWhenTheShopAloneReachesIt(string $answer, string $reason): void
    {
        $this->answer($answer);

        $report = $this->createChecker()->check(['ps_foo']);

        $this->assertSame(['ps_foo', ''], $this->getRunModules());
        $this->assertSame(ModuleCompatibilityReport::STATUS_NOT_RUN, $report->getStatus('ps_foo'));
        $this->assertSame($reason, $report->getReason('ps_foo'));
    }

    public static function provideMemoryExhaustions(): iterable
    {
        yield 'by the module' => ['limit:ps_foo', 'The module used more than 128 MB of memory while it was checked.'];
        yield 'by the shop alone too' => ['limit', 'PHP ran out of memory (Allowed memory size of 134217728 bytes exhausted). Raise memory_limit in the php.ini of the PHP command line, then check again.'];
    }

    public function testLimitReachedByTheShopAloneIsNotCheckedModuleByModule(): void
    {
        $this->answer('limit');

        $report = $this->createChecker()->check(['ps_foo', 'ps_bar']);

        $this->assertSame(['ps_foo,ps_bar', ''], $this->getRunModules());
        $this->assertSame(['ps_foo', 'ps_bar'], $report->getModuleNamesWithStatus(ModuleCompatibilityReport::STATUS_NOT_RUN));
    }

    public function testProcessesAreBoundedByTheNumberOfModulesPlusTwo(): void
    {
        $this->writeModule($this->modulesDir, 'ps_baz');
        $this->answer('die');

        $report = $this->createChecker()->check(['ps_foo', 'ps_bar', 'ps_baz']);

        $this->assertSame(['ps_foo,ps_bar,ps_baz', 'ps_foo', '', 'ps_bar', 'ps_baz'], $this->getRunModules(), 'the shop alone once');
        $this->assertSame(['ps_foo', 'ps_bar', 'ps_baz'], $report->getModuleNamesWithStatus(ModuleCompatibilityReport::STATUS_NOT_RUN), 'the shop does not start without them either');
    }

    public function testControlCharactersOfAReasonAreRemoved(): void
    {
        $this->answer('escape');

        $report = $this->createChecker()->check(['ps_foo']);

        $this->assertSame('Invalid services.yml file', $report->getReason('ps_foo'));
    }

    public function testFailureComesWithItsReasonAndFile(): void
    {
        $this->answer('failed');

        $report = $this->createChecker()->check(['ps_foo']);

        $this->assertSame(ModuleCompatibilityReport::STATUS_FAILED, $report->getStatus('ps_foo'));
        $this->assertSame('Invalid services.yml', $report->getReason('ps_foo'));
        $this->assertSame('modules/ps_foo/config/services.yml', $report->getFile('ps_foo'));
        $this->assertSame(3, $report->getLine('ps_foo'));
    }

    public function testModulesNotReachedAfterAFatalErrorAreCheckedAgainWithoutTheFailedOne(): void
    {
        $this->answer('fatal:ps_foo');

        $report = $this->createChecker()->check(['ps_foo', 'ps_bar']);

        $this->assertSame(['ps_foo,ps_bar', 'ps_bar'], $this->getRunModules());
        $this->assertSame(ModuleCompatibilityReport::STATUS_FAILED, $report->getStatus('ps_foo'));
        $this->assertSame(ModuleCompatibilityReport::STATUS_PASSED, $report->getStatus('ps_bar'));
        $this->assertSame(['ps_foo', 'ps_bar'], $report->getModuleNames(), 'results in the order of the modules');
    }

    public function testModuleIsNotBlamedWhenTheShopDoesNotStartWithoutIt(): void
    {
        $this->answer('shop');

        $report = $this->createChecker()->check(['ps_foo']);

        $this->assertSame(['ps_foo', ''], $this->getRunModules());
        $this->assertSame(ModuleCompatibilityReport::STATUS_NOT_RUN, $report->getStatus('ps_foo'));
        $this->assertSame('The shop does not start without the checked modules either: Service "foo" not found', $report->getReason('ps_foo'));
    }

    public function testReasonOfTheProcessIsTranslated(): void
    {
        $this->answer('stopped');

        $report = $this->createChecker()->check(['ps_foo']);

        $this->assertSame(ModuleCompatibilityReport::STATUS_FAILED, $report->getStatus('ps_foo'));
        $this->assertSame('PHP was stopped (exit or die) while the module was checked.', $report->getReason('ps_foo'), 'its exit code is not taken for the one of another PHP version');
    }

    public function testCheckThatCouldNotRunIsNeverReportedAsPassed(): void
    {
        $this->answer('crash');

        $report = $this->createChecker()->check(['ps_foo']);

        $this->assertSame(ModuleCompatibilityReport::STATUS_NOT_RUN, $report->getStatus('ps_foo'));
        $reason = (string) $report->getReason('ps_foo');
        $this->assertStringEndsWith('PHP Fatal error: out of luck', $reason);
        $this->assertTrue(mb_check_encoding($reason, 'UTF-8'), 'the output is cut between characters');
    }

    public function testPhpCommandLineOfAnotherVersionDoesNotCheck(): void
    {
        $this->answer('version');

        $report = $this->createChecker()->check(['ps_foo']);

        $this->assertSame(ModuleCompatibilityReport::STATUS_NOT_RUN, $report->getStatus('ps_foo'));
        $this->assertStringContainsString('is not PHP ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, (string) $report->getReason('ps_foo'));
    }

    public function testCheckTakingTooLongIsNotRun(): void
    {
        $this->answer('sleep');

        $report = $this->createChecker(1)->check(['ps_foo']);

        $this->assertSame(ModuleCompatibilityReport::STATUS_NOT_RUN, $report->getStatus('ps_foo'));
        $this->assertSame('The check did not finish within its time limit (1 s).', $report->getReason('ps_foo'));
    }

    public function testModuleOfAnArchiveIsCheckedWithoutChangingTheModulesDirectory(): void
    {
        $this->answer('passed');
        $zipPath = $this->createZip(['ps_new/ps_new.php' => "<?php\n// v2\n"]);

        $report = $this->createChecker()->check(['ps_foo'], new ModuleZip($zipPath, 'ps_new', false));

        $this->assertSame(['ps_foo', 'ps_new'], $report->getModuleNames());
        if ($report->getStatus('ps_new') === ModuleCompatibilityReport::STATUS_NOT_RUN && str_contains((string) $report->getReason('ps_new'), 'symbolic links')) {
            $this->markTestSkipped('PHP cannot create a link here.');
        }
        $this->assertSame(['ps_foo,ps_new'], $this->getRunModules());
        $this->assertSame(ModuleCompatibilityReport::STATUS_PASSED, $report->getStatus('ps_new'));
        $this->assertDirectoryDoesNotExist($this->modulesDir . 'ps_new');
        $this->assertDirectoryDoesNotExist($this->projectDir . '/var/module-check', 'the extracted files are removed');
    }

    public function testArchiveThatCannotBeExtractedIsNamedWithTheReason(): void
    {
        $path = $this->projectDir . '/encrypted.zip';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('ps_new/ps_new.php', '<?php');
        // libzip may be built without encryption
        if (!$zip->setEncryptionName('ps_new/ps_new.php', ZipArchive::EM_AES_256, 'secret')) {
            $this->markTestSkipped('This PHP cannot write an encrypted archive.');
        }
        $zip->close();

        try {
            $this->createChecker()->check([], new ModuleZip($path, 'ps_new', false));
            $this->fail('An archive that cannot be extracted is refused');
        } catch (ModuleErrorException $e) {
            $this->assertStringStartsWith('The module of the zip archive ' . $path . ' cannot be extracted (', $e->getMessage());
            $this->assertStringNotContainsString('var/module-check', $e->getMessage());
        }
        $this->assertSame([], $this->getRuns());
        $this->assertDirectoryDoesNotExist($this->projectDir . '/var/module-check');
    }

    public function testArchiveVersionReplacesTheNamedModule(): void
    {
        $this->answer('passed');
        $zipPath = $this->createZip(['PS_Foo/PS_Foo.php' => "<?php\n// v2\n"]);

        $report = $this->createChecker()->check(['ps_foo', 'ps_bar'], new ModuleZip($zipPath, 'PS_Foo', false));

        $this->assertSame(['ps_bar', 'PS_Foo'], $report->getModuleNames());
    }

    /**
     * @dataProvider provideUnknownModules
     */
    public function testUnknownModuleIsRefusedBeforeAnyCheck(string $moduleName): void
    {
        $this->expectException(ModuleErrorException::class);

        try {
            $this->createChecker()->check(['ps_foo', $moduleName]);
        } finally {
            $this->assertSame([], $this->getRuns());
        }
    }

    public static function provideUnknownModules(): iterable
    {
        yield 'not on disk' => ['ps_missing'];
        yield 'path' => ['../../config'];
    }

    public function testCheckProcessKnowsItsExitCodesBeforeTheAutoloader(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 5) . '/bin/module-check');

        $this->assertStringContainsString('exit(' . ModuleCompatibilityChecker::EXIT_OTHER_PHP_VERSION . ');', $script);
    }

    /**
     * @param string[] $enabledModules
     */
    private function createChecker(int $timeout = 60, array $enabledModules = []): ModuleCompatibilityChecker
    {
        return new ModuleCompatibilityChecker(new ModuleCheckWorkspace($this->projectDir), $this->modulesDir, $this->projectDir, $this->createTranslator(), $timeout, $enabledModules);
    }

    /**
     * @return string[]
     */
    private function getRunModules(): array
    {
        return array_map(static fn (string $run): string => explode('|', $run)[0], $this->getRuns());
    }
}
