<?php
/**
 * For the full copyright and license information, please view the
 * docs/licenses/LICENSE.txt file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Tests\Unit\PrestaShopBundle\Command;

use PrestaShop\PrestaShop\Core\Module\CompatibilityCheck\ModuleCheckWorkspace;
use PrestaShop\PrestaShop\Core\Module\CompatibilityCheck\ModuleCompatibilityChecker;
use PrestaShop\PrestaShop\Core\Module\SourceHandler\ModuleZipProvider;
use PrestaShop\PrestaShop\Core\Module\SourceHandler\ZipSourceHandler;
use PrestaShopBundle\Command\ModuleCheckCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Tests\Unit\Core\Module\CompatibilityCheck\ModuleCheckTestCase;

/**
 * The checker runs, with a fake check process.
 */
class ModuleCheckCommandTest extends ModuleCheckTestCase
{
    private CommandTester $tester;

    protected function setUp(): void
    {
        parent::setUp();
        $this->writeModule($this->modulesDir, 'ps_foo');
        $translator = $this->createTranslator();
        $this->tester = new CommandTester(new ModuleCheckCommand(
            new ModuleCompatibilityChecker(new ModuleCheckWorkspace($this->projectDir), $this->modulesDir, $this->projectDir, $translator),
            new ModuleZipProvider(new ZipSourceHandler($this->modulesDir, $translator), new MockHttpClient(), $translator),
            $translator
        ));
    }

    public function testModuleOfAnArchiveIsCheckedAfterTheNamedOnes(): void
    {
        $this->answer('passed');

        $exitCode = $this->tester->execute(['modules' => ['ps_foo'], '--from-zip' => $this->createZip(['ps_new/ps_new.php' => '<?php'])]);

        if (str_contains($this->tester->getDisplay(), 'symbolic links')) {
            $this->markTestSkipped('PHP cannot create a link here.');
        }
        $this->assertSame(Command::SUCCESS, $exitCode, $this->tester->getDisplay());
        $this->assertSame("ps_foo: passed\nps_new: passed", str_replace("\r\n", "\n", trim($this->tester->getDisplay())));
        $this->assertDirectoryDoesNotExist($this->modulesDir . 'ps_new', 'nothing is installed');
    }

    public function testOtherModulesOfTheArchiveAreNamedOutOfTheJsonReport(): void
    {
        $this->answer('passed');

        $this->tester->execute(
            ['--from-zip' => $this->createZip(['ps_new/ps_new.php' => '<?php', 'ps_other/ps_other.php' => '<?php']), '--format' => 'json'],
            ['capture_stderr_separately' => true]
        );

        $this->assertSame('ps_new', json_decode($this->tester->getDisplay(), true)['modules'][0]['module'] ?? null, $this->tester->getDisplay());
        $this->assertStringContainsString('Only the module ps_new of the archive is checked, as it would be the only one installed. Ignored: ps_other.', $this->tester->getErrorOutput());
    }

    public function testPassedModuleExitsWithSuccess(): void
    {
        $this->answer('passed');

        $this->assertSame(Command::SUCCESS, $this->tester->execute(['modules' => ['ps_foo']]));
        $this->assertSame('ps_foo: passed', trim($this->tester->getDisplay()));
    }

    public function testFailedModuleExitsWithFailureAndTellsWhy(): void
    {
        $this->answer('failed');

        $this->assertSame(Command::FAILURE, $this->tester->execute(['modules' => ['ps_foo']]));
        $this->assertSame('ps_foo: failed - Invalid services.yml (modules/ps_foo/config/services.yml:3)', trim($this->tester->getDisplay()));
    }

    public function testCheckThatCouldNotRunNeverExitsWithSuccess(): void
    {
        $this->answer('crash');

        $this->assertSame(ModuleCheckCommand::NOT_RUN, $this->tester->execute(['modules' => ['ps_foo']]));
        $this->assertStringContainsString('ps_foo: not_run - ', $this->tester->getDisplay());
    }

    public function testJsonReport(): void
    {
        $this->answer('fatal:ps_foo');

        $this->tester->execute(['modules' => ['ps_foo'], '--format' => 'json']);

        $this->assertSame(
            ['modules' => [['module' => 'ps_foo', 'status' => 'failed', 'reason' => 'Invalid services.yml', 'file' => 'modules/ps_foo/config/services.yml', 'line' => 3]]],
            json_decode($this->tester->getDisplay(), true)
        );
    }

    public function testJsonReportOfAProcessWritingNonUtf8Output(): void
    {
        $this->answer('crash');

        $this->tester->execute(['modules' => ['ps_foo'], '--format' => 'json']);

        $this->assertSame('not_run', json_decode($this->tester->getDisplay(), true)['modules'][0]['status'] ?? null);
    }

    /**
     * @dataProvider provideInvalidInputs
     */
    public function testInvalidInputIsRefusedWithoutCheck(array $input, string $expectedMessage): void
    {
        $this->assertSame(Command::INVALID, $this->tester->execute($input));
        $this->assertStringContainsString($expectedMessage, $this->tester->getDisplay());
        $this->assertSame([], $this->getRuns());
    }

    public static function provideInvalidInputs(): iterable
    {
        yield 'nothing to check' => [[], 'Give at least one module to check or the --from-zip option.'];
        yield 'missing archive' => [['--from-zip' => '/no/such/archive.zip'], 'Cannot read the zip archive /no/such/archive.zip.'];
        yield 'unknown module' => [['modules' => ['ps_missing']], 'Module ps_missing was not found on disk.'];
        yield 'unknown format' => [['modules' => ['ps_foo'], '--format' => 'xml'], 'The --format option expects one of these values: json / text'];
    }

    public function testInvalidInputIsJsonWithTheJsonFormat(): void
    {
        $this->assertSame(Command::INVALID, $this->tester->execute(['modules' => ['ps_missing'], '--format' => 'json']));
        $this->assertSame(['error' => 'Module ps_missing was not found on disk.'], json_decode($this->tester->getDisplay(), true));
    }
}
