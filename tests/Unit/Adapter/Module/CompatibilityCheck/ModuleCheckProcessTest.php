<?php
/**
 * For the full copyright and license information, please view the
 * docs/licenses/LICENSE.txt file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Tests\Unit\Adapter\Module\CompatibilityCheck;

use Composer\Autoload\ClassLoader;
use PHPUnit\Framework\TestCase;
use PrestaShop\PrestaShop\Adapter\Module\CompatibilityCheck\ModuleCheckProcess;

class ModuleCheckProcessTest extends TestCase
{
    public function testClassesOfAStagedModuleAreLoadedFromItsFiles(): void
    {
        $loader = new ClassLoader('/shop/vendor');
        $loader->addClassMap([
            'Ps_Linklist' => '/shop/vendor/composer/../../modules/ps_linklist/ps_linklist.php',
            'Ps_Linklistextra' => '/shop/vendor/composer/../../modules/ps_linklistextra/ps_linklistextra.php',
            'Ps_Banner' => '/shop/vendor/composer/../../modules/ps_banner/ps_banner.php',
        ]);
        $loader->setPsr4('PrestaShop\\Module\\LinkList\\', ['/shop/vendor/composer/../../modules/ps_linklist/src']);
        $loader->setPsr4('PrestaShop\\Module\\Banner\\', ['/shop/vendor/composer/../../modules/ps_banner/src']);

        ModuleCheckProcess::redirectClassLoader($loader, ['/shop/modules/ps_linklist' => '/shop/var/module-check/0123456789abcdef/modules/ps_linklist']);

        $this->assertSame([
            'Ps_Linklist' => '/shop/var/module-check/0123456789abcdef/modules/ps_linklist/ps_linklist.php',
            'Ps_Linklistextra' => '/shop/vendor/composer/../../modules/ps_linklistextra/ps_linklistextra.php',
            'Ps_Banner' => '/shop/vendor/composer/../../modules/ps_banner/ps_banner.php',
        ], $loader->getClassMap());
        $this->assertSame(['/shop/var/module-check/0123456789abcdef/modules/ps_linklist/src'], $loader->getPrefixesPsr4()['PrestaShop\\Module\\LinkList\\']);
        $this->assertSame(['/shop/vendor/composer/../../modules/ps_banner/src'], $loader->getPrefixesPsr4()['PrestaShop\\Module\\Banner\\']);
    }
}
