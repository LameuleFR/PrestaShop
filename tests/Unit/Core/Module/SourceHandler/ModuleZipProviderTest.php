<?php
/**
 * For the full copyright and license information, please view the
 * docs/licenses/LICENSE.txt file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Tests\Unit\Core\Module\SourceHandler;

use PrestaShop\PrestaShop\Core\Module\Exception\ModuleErrorException;
use PrestaShop\PrestaShop\Core\Module\SourceHandler\ModuleZipProvider;
use PrestaShop\PrestaShop\Core\Module\SourceHandler\ZipSourceHandler;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\Unit\Core\Module\CompatibilityCheck\ModuleCheckTestCase;

class ModuleZipProviderTest extends ModuleCheckTestCase
{
    public function testLocalArchiveIsUsedWhereItIs(): void
    {
        $zipPath = $this->createZip(['ps_foo/ps_foo.php' => '<?php']);
        $provider = $this->createProvider();

        $zip = $provider->provide($zipPath);
        $provider->release($zip);

        $this->assertSame([$zipPath, 'ps_foo', false], [$zip->path, $zip->moduleName, $zip->isDownloaded]);
        $this->assertFileExists($zipPath, 'a local archive is never removed');
    }

    public function testDownloadedArchiveIsRemovedOnceReleased(): void
    {
        $content = (string) file_get_contents($this->createZip(['ps_foo/ps_foo.php' => '<?php']));
        $provider = $this->createProvider(new MockHttpClient(new MockResponse($content)));

        $zip = $provider->provide('https://example.com/ps_foo.zip');
        $this->assertSame(['ps_foo', true], [$zip->moduleName, $zip->isDownloaded]);
        $this->assertFileExists($zip->path);

        $provider->release($zip);
        $this->assertFileDoesNotExist($zip->path);
    }

    public function testOtherModulesOfTheArchiveAreNamed(): void
    {
        $provider = $this->createProvider();
        $zip = $provider->provide($this->createZip(['ps_foo/ps_foo.php' => '<?php', 'ps_bar/ps_bar.php' => '<?php', '__MACOSX/a' => '']));

        $this->assertSame('ps_foo', $zip->moduleName);
        $this->assertSame(['ps_bar'], $provider->getIgnoredModules($zip));
    }

    /**
     * @dataProvider provideInvalidSources
     */
    public function testInvalidSourceIsRefused(string $source, string $expectedMessage): void
    {
        file_put_contents($this->projectDir . '/not-a-zip.zip', 'text');
        $this->expectException(ModuleErrorException::class);
        $this->expectExceptionMessage($expectedMessage);

        $this->createProvider(new MockHttpClient(new MockResponse('', ['http_code' => 404])))->provide(strtr($source, ['%dir%' => $this->projectDir]));
    }

    public static function provideInvalidSources(): iterable
    {
        yield 'missing file' => ['%dir%/missing.zip', '/missing.zip.'];
        yield 'stream wrapper' => ['phar://%dir%/a.zip', 'Cannot read the zip archive phar://'];
        yield 'not a zip' => ['%dir%/not-a-zip.zip', 'This file does not seem to be a valid module zip'];
        yield 'download error' => ['https://example.com/missing.zip', 'Cannot download the zip archive https://example.com/missing.zip.'];
    }

    private function createProvider(?MockHttpClient $httpClient = null): ModuleZipProvider
    {
        $translator = $this->createTranslator();

        return new ModuleZipProvider(new ZipSourceHandler($this->modulesDir, $translator), $httpClient ?? new MockHttpClient(), $translator);
    }
}
