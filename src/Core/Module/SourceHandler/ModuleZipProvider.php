<?php
/**
 * For the full copyright and license information, please view the
 * docs/licenses/LICENSE.txt file that was distributed with this source code.
 */

declare(strict_types=1);

namespace PrestaShop\PrestaShop\Core\Module\SourceHandler;

use PrestaShop\PrestaShop\Core\Module\Exception\ModuleErrorException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use ZipArchive;

/**
 * Gives the zip archive of a module from a local path or an http(s) URL, as the --from-zip option of the module
 * commands takes it.
 */
final class ModuleZipProvider
{
    public function __construct(
        private readonly ZipSourceHandler $zipSourceHandler,
        private readonly HttpClientInterface $httpClient,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * @throws ModuleErrorException When the archive cannot be read or does not hold a module
     */
    public function provide(string $zipSource): ModuleZip
    {
        $isRemote = preg_match('#^https?://#i', $zipSource) === 1;
        $zipPath = $isRemote ? $this->download($zipSource) : $this->getLocalPath($zipSource);

        try {
            if (!$this->zipSourceHandler->canHandle($zipPath)) {
                throw new ModuleErrorException($this->translator->trans('This file does not seem to be a valid module zip', [], 'Admin.Modules.Notification'));
            }
            $moduleName = $this->zipSourceHandler->getModuleName($zipPath);
        } catch (ModuleErrorException $e) {
            if ($isRemote) {
                (new Filesystem())->remove($zipPath);
            }

            throw $e;
        }

        return new ModuleZip($zipPath, $moduleName, $isRemote);
    }

    /**
     * Other modules of the archive, which are neither installed nor checked: only the first one is.
     *
     * @return string[]
     */
    public function getIgnoredModules(ModuleZip $zip): array
    {
        $moduleNames = [];
        $archive = new ZipArchive();
        if ($archive->open($zip->path) === true) {
            for ($i = 0; $i < $archive->numFiles; ++$i) {
                if (preg_match('/^([a-zA-Z0-9_-]+)\/\1\.php$/i', (string) $archive->getNameIndex($i), $matches) && strcasecmp($matches[1], $zip->moduleName) !== 0) {
                    $moduleNames[] = $matches[1];
                }
            }
            $archive->close();
        }

        return array_values(array_unique($moduleNames));
    }

    /**
     * Removes the archive when it was downloaded.
     */
    public function release(ModuleZip $zip): void
    {
        if ($zip->isDownloaded) {
            (new Filesystem())->remove($zip->path);
        }
    }

    /**
     * @throws ModuleErrorException
     */
    private function getLocalPath(string $zipSource): string
    {
        // A stream wrapper (phar://, ftp://...) is not a file on disk
        if (str_contains($zipSource, '://') || !is_file($zipSource) || !is_readable($zipSource)) {
            throw new ModuleErrorException($this->translator->trans(
                'Cannot read the zip archive %path%.',
                ['%path%' => $zipSource],
                'Admin.Modules.Notification'
            ));
        }

        return $zipSource;
    }

    /**
     * @throws ModuleErrorException
     */
    private function download(string $url): string
    {
        $filesystem = new Filesystem();
        $zipPath = $filesystem->tempnam(sys_get_temp_dir(), 'ps_module_', '.zip');

        try {
            $filesystem->dumpFile($zipPath, $this->httpClient->request('GET', $url)->getContent());
        } catch (HttpClientExceptionInterface $e) {
            $filesystem->remove($zipPath);

            throw new ModuleErrorException($this->translator->trans(
                'Cannot download the zip archive %url%. %error%',
                ['%url%' => $url, '%error%' => $e->getMessage()],
                'Admin.Modules.Notification'
            ), 0, $e);
        }

        return $zipPath;
    }
}
