<?php
/**
 * For the full copyright and license information, please view the
 * docs/licenses/LICENSE.txt file that was distributed with this source code.
 */

declare(strict_types=1);

namespace PrestaShop\PrestaShop\Core\Module\CompatibilityCheck;

/**
 * What a check process checks, and where it works without touching the live shop.
 *
 * Several services of the process (the kernel, the legacy container builder...) create their own module repository:
 * the context is static so that each of them adds the checked modules to the enabled ones.
 *
 * @internal
 */
final class ModuleCheckContext
{
    private const MODULE_NAME_PATTERN = '/^[a-zA-Z0-9_-]+$/';

    private static ?self $current = null;

    /**
     * @param string[] $moduleNames Modules checked as if they were installed and enabled, none to check the shop alone
     * @param array<string, string> $stagedModules Files checked instead of the ones of the modules directory, by
     *                                             module name
     * @param string $modulesDir Modules directory the process loads the modules from
     * @param string $liveModulesDir Modules directory of the shop
     * @param bool $inTest Started by a test: the process uses the test database too
     */
    public function __construct(
        public readonly array $moduleNames,
        public readonly array $stagedModules,
        public readonly string $workspaceDir,
        public readonly string $modulesDir,
        public readonly string $liveModulesDir,
        public readonly bool $inTest = false,
    ) {
    }

    /**
     * The context of the check this process runs, if any.
     */
    public static function current(): ?self
    {
        return self::$current;
    }

    public function activate(): void
    {
        self::$current = $this;
    }

    public static function fromArray(array $data): ?self
    {
        $moduleNames = $data['moduleNames'] ?? null;
        $stagedModules = $data['stagedModules'] ?? null;
        if (!is_array($moduleNames)
            || !is_array($stagedModules)
            || !self::areModuleNames($moduleNames)
            || !self::areModuleNames(array_map('strval', array_keys($stagedModules)))
            || array_filter($stagedModules, 'is_string') !== $stagedModules
            || !is_string($data['workspaceDir'] ?? null)
            || !is_string($data['modulesDir'] ?? null)
            || !is_string($data['liveModulesDir'] ?? null)
        ) {
            return null;
        }

        return new self(
            array_values($moduleNames),
            $stagedModules,
            $data['workspaceDir'],
            $data['modulesDir'],
            $data['liveModulesDir'],
            ($data['inTest'] ?? false) === true
        );
    }

    public function toArray(): array
    {
        return [
            'moduleNames' => $this->moduleNames,
            'stagedModules' => $this->stagedModules,
            'workspaceDir' => $this->workspaceDir,
            'modulesDir' => $this->modulesDir,
            'liveModulesDir' => $this->liveModulesDir,
            'inTest' => $this->inTest,
        ];
    }

    public function getId(): string
    {
        return basename($this->workspaceDir);
    }

    public function getCacheDir(): string
    {
        return $this->workspaceDir . '/cache/';
    }

    /**
     * Same rule as Validate::isModuleName(): the name is a directory of the modules directory.
     */
    public static function isModuleName(mixed $name): bool
    {
        return is_string($name) && preg_match(self::MODULE_NAME_PATTERN, $name) === 1;
    }

    private static function areModuleNames(array $names): bool
    {
        return array_filter($names, self::isModuleName(...)) === $names;
    }
}
