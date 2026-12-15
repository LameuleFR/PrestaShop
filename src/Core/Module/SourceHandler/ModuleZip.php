<?php
/**
 * For the full copyright and license information, please view the
 * docs/licenses/LICENSE.txt file that was distributed with this source code.
 */

declare(strict_types=1);

namespace PrestaShop\PrestaShop\Core\Module\SourceHandler;

/**
 * A zip archive of a module on the local disk, given by ModuleZipProvider.
 */
final class ModuleZip
{
    /**
     * @param bool $isDownloaded A temporary copy, removed by ModuleZipProvider::release()
     */
    public function __construct(
        public readonly string $path,
        public readonly string $moduleName,
        public readonly bool $isDownloaded,
    ) {
    }
}
