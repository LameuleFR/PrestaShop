<?php
/**
 * For the full copyright and license information, please view the
 * docs/licenses/LICENSE.txt file that was distributed with this source code.
 */

declare(strict_types=1);

namespace PrestaShop\PrestaShop\Core\Module\Exception;

use PrestaShop\PrestaShop\Core\Exception\CoreException;

/**
 * The server cannot run a module compatibility check, which says nothing about the modules.
 *
 * @internal
 */
class ModuleCheckUnavailableException extends CoreException
{
}
