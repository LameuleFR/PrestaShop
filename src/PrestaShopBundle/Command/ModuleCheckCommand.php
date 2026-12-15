<?php
/**
 * For the full copyright and license information, please view the
 * docs/licenses/LICENSE.txt file that was distributed with this source code.
 */

declare(strict_types=1);

namespace PrestaShopBundle\Command;

use PrestaShop\PrestaShop\Core\Module\CompatibilityCheck\ModuleCompatibilityChecker;
use PrestaShop\PrestaShop\Core\Module\CompatibilityCheck\ModuleCompatibilityReport;
use PrestaShop\PrestaShop\Core\Module\Exception\ModuleErrorException;
use PrestaShop\PrestaShop\Core\Module\SourceHandler\ModuleZipProvider;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Checks modules without installing them.
 *
 * @experimental The options, the exit codes and the JSON output may change
 */
#[AsCommand(
    name: 'prestashop:module:check',
    description: 'Check that modules can be loaded by the shop, without installing them'
)]
final class ModuleCheckCommand extends Command
{
    /** At least one module could not be checked, none failed */
    public const NOT_RUN = 3;

    private const FORMATS = ['json', 'text'];

    public function __construct(
        private readonly ModuleCompatibilityChecker $checker,
        private readonly ModuleZipProvider $moduleZipProvider,
        private readonly TranslatorInterface $translator,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('modules', InputArgument::IS_ARRAY, 'Modules of the modules directory to check, installed or not')
            ->addOption(
                'from-zip',
                null,
                InputOption::VALUE_REQUIRED,
                'Zip archive (local path or http(s) URL) of a module to check too, a new module or a new version of one of the modules directory'
            )
            ->addOption('format', null, InputOption::VALUE_REQUIRED, sprintf('Output format (%s)', implode(', ', self::FORMATS)), 'text')
            ->setHelp(<<<'HELP'
The check runs in another PHP process, with the enabled modules plus the checked ones and a temporary cache. It builds the admin container, the front legacy container and the router, then for each module: loads its main file and creates its instance (its constructor runs), declares its overrides against the core classes, loads its front and legacy admin controllers, and compiles its Smarty and Twig templates and their copies in the theme, without rendering them.

With --from-zip, the module of the archive is extracted under var/module-check and checked in place of the one of the modules directory, if any: the modules directory does not change.

Nothing is installed, but the PHP code of the modules runs against the live database. A checked or enabled module whose src/Entity directory holds index.php files, which the shop removes from enabled modules, is loaded from a copy.

Not detected: errors in classes only loaded on demand (services and Symfony controllers of src/), in install or upgrade code, or in hooks; a template using a Smarty or Twig plugin registered at runtime fails. The check finds mistakes: it does not protect against a module written to deceive it.

When the check stops before it can tell which module is at fault (crash, exit, memory or time limit), each module is checked alone, and one that stops it alone is compared with the shop started without the checked modules: at most N + 2 processes for N modules.

Each module is passed, failed (with the reason, file and line) or not_run: the check could not run, which says nothing about the module.

Exit code: 0 when every module passed, 1 when at least one failed, 3 when none failed but at least one is not_run, 2 for invalid input (with --format=json, an {"error": "..."} object).
HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $input->getOption('format');
        if (!in_array($format, self::FORMATS, true)) {
            (new SymfonyStyle($input, $output))->error($this->translator->trans(
                'The --format option expects one of these values: %formats%',
                ['%formats%' => implode(' / ', self::FORMATS)],
                'Admin.Modules.Notification'
            ));

            return self::INVALID;
        }

        $moduleNames = (array) $input->getArgument('modules');
        $zipSource = $input->getOption('from-zip');
        $zip = null;
        try {
            if ($moduleNames === [] && $zipSource === null) {
                throw new ModuleErrorException($this->translator->trans('Give at least one module to check or the --from-zip option.', [], 'Admin.Modules.Notification'));
            }
            $zip = $zipSource === null ? null : $this->moduleZipProvider->provide((string) $zipSource);
            $ignoredModules = $zip === null ? [] : $this->moduleZipProvider->getIgnoredModules($zip);
            if ($ignoredModules !== []) {
                // Not on the standard output, which may be JSON
                ($output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output)->writeln('<comment>' . OutputFormatter::escape($this->translator->trans(
                    'Only the module %module% of the archive is checked, as it would be the only one installed. Ignored: %ignored%.',
                    ['%module%' => $zip->moduleName, '%ignored%' => implode(', ', $ignoredModules)],
                    'Admin.Modules.Notification'
                )) . '</comment>');
            }
            $report = $this->checker->check($moduleNames, $zip);
        } catch (ModuleErrorException $e) {
            if ($format === 'json') {
                $output->writeln($this->toJson(['error' => $e->getMessage()]));
            } else {
                (new SymfonyStyle($input, $output))->error($e->getMessage());
            }

            return self::INVALID;
        } finally {
            if ($zip !== null) {
                $this->moduleZipProvider->release($zip);
            }
        }

        if ($format === 'json') {
            $output->writeln($this->toJson($report));
        } else {
            $this->writeText($output, $report);
        }

        if ($report->getModuleNamesWithStatus(ModuleCompatibilityReport::STATUS_FAILED) !== []) {
            return self::FAILURE;
        }

        return $report->getModuleNamesWithStatus(ModuleCompatibilityReport::STATUS_NOT_RUN) !== [] ? self::NOT_RUN : self::SUCCESS;
    }

    private function toJson(mixed $data): string
    {
        // PHP messages may quote non UTF-8 bytes of a module file
        return (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function writeText(OutputInterface $output, ModuleCompatibilityReport $report): void
    {
        $styles = [
            ModuleCompatibilityReport::STATUS_FAILED => 'error',
            ModuleCompatibilityReport::STATUS_NOT_RUN => 'comment',
            ModuleCompatibilityReport::STATUS_PASSED => 'info',
        ];
        foreach ($report->getModuleNames() as $moduleName) {
            $status = (string) $report->getStatus($moduleName);
            $line = sprintf('%s: <%s>%s</>', $moduleName, $styles[$status], $status);
            $reason = $report->getReason($moduleName);
            if ($reason !== null) {
                $line .= ' - ' . OutputFormatter::escape($reason);
            }
            $file = $report->getFile($moduleName);
            if ($file !== null) {
                $line .= sprintf(' (%s%s)', OutputFormatter::escape($file), $report->getLine($moduleName) !== null ? ':' . $report->getLine($moduleName) : '');
            }
            $output->writeln($line);
        }
    }
}
