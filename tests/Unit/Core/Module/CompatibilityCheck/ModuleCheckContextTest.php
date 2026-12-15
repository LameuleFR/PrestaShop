<?php
/**
 * For the full copyright and license information, please view the
 * docs/licenses/LICENSE.txt file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Tests\Unit\Core\Module\CompatibilityCheck;

use PHPUnit\Framework\TestCase;
use PrestaShop\PrestaShop\Core\Module\CompatibilityCheck\ModuleCheckContext;
use ReflectionProperty;

class ModuleCheckContextTest extends TestCase
{
    public function testItIsReadBackFromItsArray(): void
    {
        $context = $this->createContext(['ps_foo', 'ps_bar']);

        $this->assertEquals($context, ModuleCheckContext::fromArray($context->toArray()));
        $this->assertSame('0123456789abcdef', $context->getId());
        $this->assertSame('/shop/var/module-check/0123456789abcdef/cache/', $context->getCacheDir());
    }

    public function testShopAloneIsChecked(): void
    {
        $context = $this->createContext([]);

        $this->assertEquals($context, ModuleCheckContext::fromArray($context->toArray()));
    }

    /**
     * @dataProvider provideInvalidData
     */
    public function testInvalidDataIsRefused(array $changes): void
    {
        $this->assertNull(ModuleCheckContext::fromArray(array_merge($this->createContext(['ps_foo'])->toArray(), $changes)));
    }

    public static function provideInvalidData(): iterable
    {
        yield 'no module list' => [['moduleNames' => null]];
        yield 'path as a module name' => [['moduleNames' => ['../../config']]];
        yield 'missing directory' => [['modulesDir' => null]];
    }

    public function testCurrentContextIsTheActivatedOne(): void
    {
        $context = $this->createContext(['ps_foo']);

        $context->activate();

        try {
            $this->assertSame($context, ModuleCheckContext::current());
        } finally {
            // Only a check process has a context: the next tests must not see it
            (new ReflectionProperty(ModuleCheckContext::class, 'current'))->setValue(null, null);
        }
    }

    public function testModuleNameFollowsTheRuleOfTheModulesDirectory(): void
    {
        $this->assertTrue(ModuleCheckContext::isModuleName('ps_foo-2'));
        $this->assertFalse(ModuleCheckContext::isModuleName('.module-check'));
        $this->assertFalse(ModuleCheckContext::isModuleName('../ps_foo'));
        $this->assertFalse(ModuleCheckContext::isModuleName(12));
    }

    /**
     * @param string[] $moduleNames
     */
    private function createContext(array $moduleNames): ModuleCheckContext
    {
        return new ModuleCheckContext($moduleNames, [], '/shop/var/module-check/0123456789abcdef', '/shop/modules/', '/shop/modules/', true);
    }
}
