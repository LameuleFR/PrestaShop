<?php
/**
 * For the full copyright and license information, please view the
 * docs/licenses/LICENSE.txt file that was distributed with this source code.
 */

declare(strict_types=1);

namespace PrestaShop\PrestaShop\Core\Module\CompatibilityCheck;

/**
 * What a check process found, written by the process and read by ModuleCompatibilityChecker. The process gives
 * PHP messages as they are and its own reasons as codes, which the checker translates.
 *
 * @internal
 */
final class ModuleCheckOutcome
{
    public const REASON_ALREADY_DECLARED_BY_MODULE = 'already_declared_by_module';

    public const REASON_CLASS_NOT_DECLARED = 'class_not_declared';

    public const REASON_LIVE_FILES_LOADED = 'live_files_loaded';

    public const REASON_LOADED_BY_MODULE = 'loaded_by_module';

    public const REASON_STOPPED_IN_MODULE = 'stopped_in_module';

    public const REASON_UNCHECKED_MODULE_BREAKS_SHOP = 'unchecked_module_breaks_shop';

    /** The process stopped on an error no module could be blamed for */
    public const STOP_ERROR = 'error';

    /** The process was stopped by exit or die while the shop was starting */
    public const STOP_EXIT = 'exit';

    /** The process reached a limit of the server: memory or time */
    public const STOP_LIMIT = 'limit';

    /** The process ended without writing what stopped it */
    public const STOP_CRASH = 'crash';

    private const STATUSES = [
        ModuleCompatibilityReport::STATUS_FAILED,
        ModuleCompatibilityReport::STATUS_NOT_RUN,
        ModuleCompatibilityReport::STATUS_PASSED,
    ];

    private const STOPS = [self::STOP_CRASH, self::STOP_ERROR, self::STOP_EXIT, self::STOP_LIMIT];

    /**
     * @param array<string, array{status: string, reason: string|null, file: string|null, line: int|null, code: string|null, parameters: array<string, string>}> $modules
     * @param array{kind: string, reason: string|null, file: string|null, line: int|null}|null $stop What stopped the
     *                                                                                               process before it
     *                                                                                               could blame a module
     * @param string|null $checking The module the process was checking when it wrote this, null once it ended
     */
    public function __construct(
        public readonly array $modules = [],
        public readonly ?array $stop = null,
        public readonly ?string $checking = null,
    ) {
    }

    /**
     * @param array<string, string> $parameters Parameters of the reason code
     */
    public function withModule(
        string $moduleName,
        string $status,
        ?string $reason = null,
        ?string $file = null,
        ?int $line = null,
        ?string $code = null,
        array $parameters = [],
    ): self {
        $modules = $this->modules;
        $modules[$moduleName] = ['status' => $status, 'reason' => $reason, 'file' => $file, 'line' => $line ?: null, 'code' => $code, 'parameters' => $parameters];

        return new self($modules, $this->stop, $this->checking);
    }

    public function withStop(string $kind, ?string $reason, ?string $file = null, ?int $line = null): self
    {
        return new self($this->modules, ['kind' => $kind, 'reason' => $reason, 'file' => $file, 'line' => $line ?: null], $this->checking);
    }

    public function withChecking(?string $moduleName): self
    {
        return new self($this->modules, $this->stop, $moduleName);
    }

    /**
     * @return string[]
     */
    public function getModuleNames(): array
    {
        return array_map('strval', array_keys($this->modules));
    }

    public static function fromArray(array $data): ?self
    {
        if (!is_array($data['modules'] ?? null)) {
            return null;
        }

        $outcome = new self();
        foreach ($data['modules'] as $moduleName => $result) {
            if (!is_array($result) || !in_array($result['status'] ?? null, self::STATUSES, true)) {
                return null;
            }
            $outcome = $outcome->withModule(
                (string) $moduleName,
                $result['status'],
                self::toNullableString($result['reason'] ?? null),
                self::toNullableString($result['file'] ?? null),
                isset($result['line']) ? (int) $result['line'] : null,
                self::toNullableString($result['code'] ?? null),
                array_map('strval', (array) ($result['parameters'] ?? []))
            );
        }

        $stop = $data['stop'] ?? null;
        if (is_array($stop) && in_array($stop['kind'] ?? null, self::STOPS, true)) {
            $outcome = $outcome->withStop(
                $stop['kind'],
                self::toNullableString($stop['reason'] ?? null),
                self::toNullableString($stop['file'] ?? null),
                isset($stop['line']) ? (int) $stop['line'] : null
            );
        }

        return $outcome->withChecking(self::toNullableString($data['checking'] ?? null));
    }

    public function toArray(): array
    {
        // An empty array would be written as a list
        return ['modules' => (object) $this->modules, 'stop' => $this->stop, 'checking' => $this->checking];
    }

    private static function toNullableString(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }
}
