<?php
/**
 * For the full copyright and license information, please view the
 * docs/licenses/LICENSE.txt file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Tests\Unit\Adapter\Module\CompatibilityCheck;

use PHPUnit\Framework\TestCase;
use PrestaShop\PrestaShop\Adapter\Module\CompatibilityCheck\ModuleCheckRunner;

class ModuleCheckRunnerTest extends TestCase
{
    /**
     * A plugin added to the back office only must be added to the list, or the check refuses templates using it.
     */
    public function testBackOfficeSmartyPluginsAreTheOnesOfTheBackOfficeConfiguration(): void
    {
        $configuration = (string) file_get_contents(dirname(__DIR__, 5) . '/config/smartyadmin.config.inc.php');
        preg_match_all("/smartyRegisterFunction\\(\\\$smarty, '(\\w+)', '(\\w+)'/", $configuration, $matches, PREG_SET_ORDER);
        $plugins = [];
        foreach ($matches as [, $type, $name]) {
            $plugins[$type][] = $name;
        }
        $plugins = array_map(static function (array $names): array {
            sort($names);

            return $names;
        }, $plugins);
        ksort($plugins);

        $this->assertNotEmpty($plugins);
        $this->assertSame($plugins, ModuleCheckRunner::BACK_OFFICE_SMARTY_PLUGINS);
    }
}
