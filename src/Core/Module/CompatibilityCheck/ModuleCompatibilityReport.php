<?php
/**
 * For the full copyright and license information, please view the
 * docs/licenses/LICENSE.txt file that was distributed with this source code.
 */

declare(strict_types=1);

namespace PrestaShop\PrestaShop\Core\Module\CompatibilityCheck;

use JsonSerializable;

/**
 * Outcome of a module compatibility check, for each checked module.
 *
 * @experimental
 */
final class ModuleCompatibilityReport implements JsonSerializable
{
    public const STATUS_FAILED = 'failed';

    /** The check could not run, which says nothing about the module */
    public const STATUS_NOT_RUN = 'not_run';

    public const STATUS_PASSED = 'passed';

    private const STATUSES = [self::STATUS_FAILED, self::STATUS_NOT_RUN, self::STATUS_PASSED];

    /**
     * @param array<string, array{status: string, reason: string|null, file: string|null, line: int|null}> $modules
     */
    private function __construct(private readonly array $modules)
    {
    }

    /**
     * @param string[] $moduleNames
     */
    public static function create(array $moduleNames, string $status, ?string $reason = null): self
    {
        $report = new self([]);
        foreach ($moduleNames as $moduleName) {
            $report = $report->withModule($moduleName, $status, $reason);
        }

        return $report;
    }

    /**
     * Reads what jsonSerialize() wrote, null when it is not a report.
     */
    public static function fromArray(array $data): ?self
    {
        if (!is_array($data['modules'] ?? null) || $data['modules'] === []) {
            return null;
        }

        $report = new self([]);
        foreach ($data['modules'] as $result) {
            if (!is_string($result['module'] ?? null) || !in_array($result['status'] ?? null, self::STATUSES, true)) {
                return null;
            }
            $report = $report->withModule(
                $result['module'],
                $result['status'],
                isset($result['reason']) ? (string) $result['reason'] : null,
                isset($result['file']) ? (string) $result['file'] : null,
                isset($result['line']) ? (int) $result['line'] : null
            );
        }

        return $report;
    }

    public function withModule(string $moduleName, string $status, ?string $reason = null, ?string $file = null, ?int $line = null): self
    {
        $modules = $this->modules;
        $modules[$moduleName] = ['status' => $status, 'reason' => $reason, 'file' => $file, 'line' => $line];

        return new self($modules);
    }

    /**
     * The results of the other report replace those of this one.
     */
    public function merge(self $report): self
    {
        return new self(array_merge($this->modules, $report->modules));
    }

    /**
     * @return string[]
     */
    public function getModuleNames(): array
    {
        return array_keys($this->modules);
    }

    /**
     * @return string[]
     */
    public function getModuleNamesWithStatus(string $status): array
    {
        return array_keys(array_filter($this->modules, static fn (array $result): bool => $result['status'] === $status));
    }

    public function getStatus(string $moduleName): ?string
    {
        return $this->modules[$moduleName]['status'] ?? null;
    }

    public function getReason(string $moduleName): ?string
    {
        return $this->modules[$moduleName]['reason'] ?? null;
    }

    /**
     * The file at fault, relative to the shop root when it is inside it.
     */
    public function getFile(string $moduleName): ?string
    {
        return $this->modules[$moduleName]['file'] ?? null;
    }

    public function getLine(string $moduleName): ?int
    {
        return $this->modules[$moduleName]['line'] ?? null;
    }

    /**
     * @return array{modules: list<array{module: string, status: string, reason: string|null, file: string|null, line: int|null}>}
     */
    public function jsonSerialize(): array
    {
        $modules = [];
        foreach ($this->modules as $moduleName => $result) {
            $modules[] = ['module' => (string) $moduleName] + $result;
        }

        return ['modules' => $modules];
    }
}
