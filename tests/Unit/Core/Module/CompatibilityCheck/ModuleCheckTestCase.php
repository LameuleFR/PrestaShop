<?php
/**
 * For the full copyright and license information, please view the
 * docs/licenses/LICENSE.txt file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Tests\Unit\Core\Module\CompatibilityCheck;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Contracts\Translation\TranslatorInterface;
use ZipArchive;

/**
 * A project directory of its own, with a modules directory and a fake bin/module-check answering what the test
 * tells it (see answer()).
 */
abstract class ModuleCheckTestCase extends TestCase
{
    private const FAKE_PROCESS = <<<'PHP'
<?php
$workspaceDir = dirname(__DIR__) . '/var/module-check/' . $argv[1];
$context = json_decode((string) file_get_contents($workspaceDir . '/context.json'), true);
$names = $context['moduleNames'];
// As the admin container build does for the enabled modules, which the check enables
$enabled = array_merge($names, array_filter(explode(',', (string) @file_get_contents(__DIR__ . '/enabled'))));
foreach ($enabled as $moduleName) {
    foreach (glob($context['modulesDir'] . $moduleName . '/src/Entity/index.php') ?: [] as $file) {
        unlink($file);
    }
}
file_put_contents(__DIR__ . '/runs', implode(',', $names) . '|' . ini_get('memory_limit') . '|' . implode(',', array_keys($context['stagedModules'])) . "\n", FILE_APPEND);
[$answer, $culprit] = explode(':', trim((string) file_get_contents(__DIR__ . '/answer'))) + [1 => null];
$modules = [];
$stop = null;
$write = static function (?string $checking = null) use (&$modules, &$stop, $workspaceDir): void {
    file_put_contents($workspaceDir . '/outcome.json', json_encode(['modules' => (object) $modules, 'stop' => $stop, 'checking' => $checking]));
};
$result = static fn (string $status, ?string $reason = null, ?string $file = null, ?string $code = null): array => ['status' => $status, 'reason' => $reason, 'file' => $file, 'line' => $file === null ? null : 3, 'code' => $code, 'parameters' => []];
$hasCulprit = $culprit === null || in_array($culprit, $names, true);
switch ($answer) {
    case 'crash':
        echo str_repeat('é', 300) . 'PHP Fatal error: out of luck';
        exit(255);
    case 'version':
        exit(65);
    case 'sleep':
        sleep(10);
        break;
    case 'stopped':
        // A module may exit with any code: the outcome comes first
        $modules[$names[0]] = $result('failed', null, 'modules/' . $names[0] . '/' . $names[0] . '.php', 'stopped_in_module');
        $write();
        exit(65);
    case 'shop':
    case 'exit':
    case 'limit':
    case 'die':
        // The shop does not start with the culprit, nothing tells which module it is
        if ($hasCulprit) {
            if ($answer === 'die') {
                exit(1);
            }
            $stop = match ($answer) {
                'shop' => ['kind' => 'error', 'reason' => 'Service "foo" not found', 'file' => 'vendor/symfony/x.php', 'line' => 12],
                'exit' => ['kind' => 'exit', 'reason' => null, 'file' => 'modules/' . $culprit . '/src/Entity/a.php', 'line' => null],
                'limit' => ['kind' => 'limit', 'reason' => 'Allowed memory size of 134217728 bytes exhausted', 'file' => null, 'line' => null],
            };
            $write();
            exit(0);
        }
        break;
}
foreach ($names as $moduleName) {
    if (in_array($answer, ['kill', 'hang'], true) && $moduleName === $culprit) {
        // Killed while checking the culprit, before writing what stopped it
        $write($moduleName);
        $answer === 'kill' ? exit(1) : sleep(10);
    }
    if ($answer === 'fatal' && in_array($culprit, $names, true) && $moduleName !== $culprit) {
        // The process stopped on the fatal error of the culprit
        continue;
    }
    $failed = in_array($answer, ['failed', 'escape'], true) || ($answer === 'fatal' && $moduleName === $culprit);
    $reason = $answer === 'escape' ? "Invalid \e[32mservices.yml\nfile" : 'Invalid services.yml';
    $modules[$moduleName] = $failed ? $result('failed', $reason, 'modules/' . $moduleName . '/config/services.yml') : $result('passed');
}
$write();
PHP;

    protected string $projectDir;

    protected string $modulesDir;

    protected Filesystem $filesystem;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->projectDir = sys_get_temp_dir() . '/ps_module_check_' . bin2hex(random_bytes(4));
        $this->modulesDir = $this->projectDir . '/modules/';
        $this->filesystem->mkdir($this->modulesDir);
        $this->filesystem->dumpFile($this->projectDir . '/bin/module-check', self::FAKE_PROCESS);
    }

    protected function tearDown(): void
    {
        // Links first: a recursive removal must never follow one
        foreach (glob($this->projectDir . '/var/module-check/*/modules/*') ?: [] as $link) {
            @rmdir($link) || @unlink($link);
        }
        $this->filesystem->remove($this->projectDir);
    }

    protected function createTranslator(): TranslatorInterface
    {
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn (string $id, array $parameters = []): string => strtr($id, $parameters));

        return $translator;
    }

    protected function writeModule(string $directory, string $name, string $marker = 'v1'): void
    {
        $this->filesystem->dumpFile($directory . '/' . $name . '/' . $name . '.php', "<?php\n// $marker\n");
    }

    protected function readMarker(string $path): string
    {
        return trim(explode("\n", (string) file_get_contents($path))[1] ?? '', '/ ');
    }

    /**
     * @param array<string, string> $files Content, by path in the archive
     */
    protected function createZip(array $files): string
    {
        $path = $this->projectDir . '/archive-' . bin2hex(random_bytes(4)) . '.zip';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return $path;
    }

    /**
     * passed, failed, escape, fatal:<culprit>, stopped, crash, version or sleep; shop, exit, limit or die[:<culprit>] (stops while
     * the shop starts); kill or hang:<culprit> (killed or never ends while checking it).
     */
    protected function answer(string $answer): void
    {
        file_put_contents($this->projectDir . '/bin/answer', $answer);
    }

    /**
     * @param string[] $moduleNames Modules the fake process treats as enabled
     */
    protected function enable(array $moduleNames): void
    {
        file_put_contents($this->projectDir . '/bin/enabled', implode(',', $moduleNames));
    }

    /**
     * @return string[] Modules of each process started, with its memory limit and the modules it uses copies of
     */
    protected function getRuns(): array
    {
        return array_values(array_filter(explode("\n", (string) @file_get_contents($this->projectDir . '/bin/runs'))));
    }
}
