<?php
/**
 * For the full copyright and license information, please view the
 * docs/licenses/LICENSE.txt file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Tests\Unit\Core\Module\CompatibilityCheck;

use PrestaShop\PrestaShop\Core\Module\CompatibilityCheck\ModuleCheckContext;
use PrestaShop\PrestaShop\Core\Module\CompatibilityCheck\ModuleCheckOutcome;
use PrestaShop\PrestaShop\Core\Module\CompatibilityCheck\ModuleCheckWorkspace;
use PrestaShop\PrestaShop\Core\Module\CompatibilityCheck\ModuleCompatibilityReport;
use PrestaShop\PrestaShop\Core\Module\Exception\ModuleCheckUnavailableException;

class ModuleCheckWorkspaceTest extends ModuleCheckTestCase
{
    private ModuleCheckWorkspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workspace = new ModuleCheckWorkspace($this->projectDir);
    }

    public function testProcessWorksInADirectoryOfItsOwn(): void
    {
        $context = $this->workspace->create(['ps_foo'], [], $this->modulesDir);

        $this->assertSame(['ps_foo'], $context->moduleNames);
        $this->assertSame($this->modulesDir, $context->modulesDir);
        $this->assertDirectoryExists($context->getCacheDir());
        $this->assertStringStartsWith($this->projectDir . '/var/module-check/', $context->workspaceDir);
    }

    public function testRemovedWorkspaceLeavesNothingBehind(): void
    {
        $context = $this->workspace->create(['ps_foo'], [], $this->modulesDir);

        $this->workspace->remove($context);

        $this->assertDirectoryDoesNotExist($this->projectDir . '/var/module-check', 'no other check uses it');
    }

    public function testOnlyAWorkspaceDirectoryIsRemoved(): void
    {
        $this->writeModule($this->modulesDir, 'ps_foo');

        $this->workspace->removeDirectory($this->modulesDir . 'ps_foo');

        $this->assertFileExists($this->modulesDir . 'ps_foo/ps_foo.php');
    }

    public function testContextIsReadBackByItsId(): void
    {
        $context = $this->workspace->create(['ps_foo'], [], $this->modulesDir);

        $this->assertEquals($context, $this->workspace->readContext($context->getId()));
        $this->assertNull($this->workspace->readContext('../../modules'));
        $this->assertNull($this->workspace->readContext('0123456789abcdef'));
    }

    public function testOutcomeIsReadBack(): void
    {
        $context = $this->workspace->create(['ps_foo', 'ps_bar'], [], $this->modulesDir);
        $this->assertNull($this->workspace->readOutcome($context), 'no outcome before the process wrote it');

        $this->workspace->writeOutcome($context, (new ModuleCheckOutcome())
            ->withModule('ps_foo', ModuleCompatibilityReport::STATUS_PASSED)
            ->withModule('ps_bar', ModuleCompatibilityReport::STATUS_FAILED, "syntax error, unexpected \xE9", 'modules/ps_bar/ps_bar.php', 3)
            ->withStop(ModuleCheckOutcome::STOP_ERROR, 'Service not found')
            ->withChecking('ps_baz'));

        $outcome = $this->workspace->readOutcome($context);
        $this->assertSame(['ps_foo', 'ps_bar'], $outcome?->getModuleNames());
        $this->assertSame("syntax error, unexpected \u{FFFD}", $outcome->modules['ps_bar']['reason'], 'a message with a non UTF-8 byte is still written');
        $this->assertSame(['kind' => ModuleCheckOutcome::STOP_ERROR, 'reason' => 'Service not found', 'file' => null, 'line' => null], $outcome->stop);
        $this->assertSame('ps_baz', $outcome->checking);
    }

    public function testEmptyOutcomeIsReadBack(): void
    {
        $context = $this->workspace->create([], [], $this->modulesDir);

        $this->workspace->writeOutcome($context, new ModuleCheckOutcome());

        $this->assertEquals(new ModuleCheckOutcome(), $this->workspace->readOutcome($context));
    }

    public function testStagedModuleReplacesTheLiveOneInTheModulesOfTheCheckOnly(): void
    {
        $this->writeModule($this->modulesDir, 'ps_foo', 'v1');
        $this->writeModule($this->modulesDir, 'ps_other', 'live');
        $staged = $this->projectDir . '/var/module-check/0123456789abcdef/staged';
        $this->writeModule($staged, 'ps_foo', 'v2');
        file_put_contents($this->modulesDir . 'index.php', '<?php');

        $context = $this->createWithLinks(['ps_foo'], ['ps_foo' => $staged . '/ps_foo']);

        $this->assertSame('v2', $this->readMarker($context->modulesDir . 'ps_foo/ps_foo.php'));
        $this->assertSame('live', $this->readMarker($context->modulesDir . 'ps_other/ps_other.php'));
        $this->assertFileExists($context->modulesDir . 'index.php');
        $this->assertSame($this->modulesDir, $context->liveModulesDir);
        $this->assertSame('v1', $this->readMarker($this->modulesDir . 'ps_foo/ps_foo.php'), 'the live module does not change');
    }

    public function testStagedModuleReplacesALiveOneDifferingInCaseOnly(): void
    {
        $this->writeModule($this->modulesDir, 'ps_foo', 'v1');
        $staged = $this->projectDir . '/var/module-check/0123456789abcdef/staged';
        $this->writeModule($staged, 'PS_Foo', 'v2');

        $context = $this->createWithLinks(['PS_Foo'], ['PS_Foo' => $staged . '/PS_Foo']);

        $this->assertSame(['PS_Foo'], array_values(array_diff(scandir($context->modulesDir) ?: [], ['.', '..'])));
        $this->assertSame('v2', $this->readMarker($context->modulesDir . 'PS_Foo/PS_Foo.php'));
    }

    public function testRemovingTheWorkspaceNeverRemovesWhatItLinksTo(): void
    {
        $this->writeModule($this->modulesDir, 'ps_other', 'live');
        $staged = $this->projectDir . '/var/module-check/0123456789abcdef/staged';
        $this->writeModule($staged, 'ps_foo', 'v2');
        $context = $this->createWithLinks(['ps_foo'], ['ps_foo' => $staged . '/ps_foo']);

        $this->workspace->remove($context);

        $this->assertDirectoryDoesNotExist($context->workspaceDir);
        $this->assertSame('live', $this->readMarker($this->modulesDir . 'ps_other/ps_other.php'));
        $this->assertFileExists($staged . '/ps_foo/ps_foo.php');
    }

    public function testLeftoverOfAKilledCheckIsRemovedByTheNextOne(): void
    {
        $leftover = $this->workspace->create(['ps_foo'], [], $this->modulesDir);
        touch($leftover->workspaceDir, time() - 7200);

        $this->workspace->create(['ps_foo'], [], $this->modulesDir);

        $this->assertDirectoryDoesNotExist($leftover->workspaceDir);
    }

    /**
     * @param string[] $moduleNames
     * @param array<string, string> $stagedModules
     */
    private function createWithLinks(array $moduleNames, array $stagedModules): ModuleCheckContext
    {
        try {
            return $this->workspace->create($moduleNames, $stagedModules, $this->modulesDir);
        } catch (ModuleCheckUnavailableException $e) {
            // Only where PHP cannot create a link: the check reports not_run there
            $this->markTestSkipped($e->getMessage());
        }
    }
}
