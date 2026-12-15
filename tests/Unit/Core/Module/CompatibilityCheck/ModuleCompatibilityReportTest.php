<?php
/**
 * For the full copyright and license information, please view the
 * docs/licenses/LICENSE.txt file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Tests\Unit\Core\Module\CompatibilityCheck;

use PHPUnit\Framework\TestCase;
use PrestaShop\PrestaShop\Core\Module\CompatibilityCheck\ModuleCompatibilityReport;

class ModuleCompatibilityReportTest extends TestCase
{
    public function testEveryModuleGetsTheStatusItWasCreatedWith(): void
    {
        $report = ModuleCompatibilityReport::create(['ps_foo', 'ps_bar'], ModuleCompatibilityReport::STATUS_NOT_RUN, 'proc_open() is disabled');

        $this->assertSame(['ps_foo', 'ps_bar'], $report->getModuleNamesWithStatus(ModuleCompatibilityReport::STATUS_NOT_RUN));
        $this->assertSame('proc_open() is disabled', $report->getReason('ps_bar'));
        $this->assertNull($report->getFile('ps_bar'));
    }

    public function testFailureKeepsItsFileAndLine(): void
    {
        $report = ModuleCompatibilityReport::create(['ps_foo', 'ps_bar'], ModuleCompatibilityReport::STATUS_PASSED)
            ->withModule('ps_bar', ModuleCompatibilityReport::STATUS_FAILED, 'syntax error', 'modules/ps_bar/ps_bar.php', 12);

        $this->assertSame(['ps_foo'], $report->getModuleNamesWithStatus(ModuleCompatibilityReport::STATUS_PASSED));
        $this->assertSame(ModuleCompatibilityReport::STATUS_FAILED, $report->getStatus('ps_bar'));
        $this->assertSame('modules/ps_bar/ps_bar.php', $report->getFile('ps_bar'));
        $this->assertSame(12, $report->getLine('ps_bar'));
        $this->assertNull($report->getStatus('ps_unknown'));
    }

    public function testMergedResultsReplaceTheOldOnes(): void
    {
        $report = ModuleCompatibilityReport::create(['ps_foo'], ModuleCompatibilityReport::STATUS_NOT_RUN)
            ->merge(ModuleCompatibilityReport::create(['ps_foo', 'ps_bar'], ModuleCompatibilityReport::STATUS_PASSED));

        $this->assertSame(['ps_foo', 'ps_bar'], $report->getModuleNamesWithStatus(ModuleCompatibilityReport::STATUS_PASSED));
    }

    public function testJsonListsOneEntryPerModuleAndIsReadBack(): void
    {
        $report = ModuleCompatibilityReport::create(['ps_foo'], ModuleCompatibilityReport::STATUS_PASSED)
            ->withModule('ps_bar', ModuleCompatibilityReport::STATUS_FAILED, 'Unknown "foo" filter.', 'modules/ps_bar/views/a.html.twig', 3);

        $json = json_decode((string) json_encode($report), true);

        $this->assertSame([
            'modules' => [
                ['module' => 'ps_foo', 'status' => 'passed', 'reason' => null, 'file' => null, 'line' => null],
                ['module' => 'ps_bar', 'status' => 'failed', 'reason' => 'Unknown "foo" filter.', 'file' => 'modules/ps_bar/views/a.html.twig', 'line' => 3],
            ],
        ], $json);
        $this->assertEquals($report, ModuleCompatibilityReport::fromArray($json));
    }

    public function testUnknownStatusIsNotAReport(): void
    {
        $this->assertNull(ModuleCompatibilityReport::fromArray(['modules' => [['module' => 'ps_foo', 'status' => 'ok']]]));
        $this->assertNull(ModuleCompatibilityReport::fromArray(['modules' => [['status' => 'passed']]]));
        $this->assertNull(ModuleCompatibilityReport::fromArray([]), 'e.g. no report file');
        $this->assertNull(ModuleCompatibilityReport::fromArray(['modules' => []]));
    }
}
