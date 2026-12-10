<?php

namespace App\Services\Personnel;

/**
 * Header -> canonical field contract for PETUGAS_BOS_RAW. Never inferred:
 * either loaded from verified config (with evidence) or declared explicitly by
 * an operator for a read-only preview (recorded as unverified provenance).
 */
final class SpsPersonnelSourceContract
{
    public const FIELDS = ['identity', 'name', 'role', 'team', 'posko', 'status'];

    public const REQUIRED = ['identity', 'name'];

    public const ORIGIN_CONFIG_VERIFIED = 'CONFIG_VERIFIED';

    public const ORIGIN_CONFIG_UNVERIFIED = 'CONFIG_UNVERIFIED';

    public const ORIGIN_OPERATOR_DECLARED = 'OPERATOR_DECLARED_UNVERIFIED';

    /** @var array<string, string> field => exact header text */
    private array $columns = [];

    /** @var array<string, true> */
    private array $active = [];

    /** @var array<string, true> */
    private array $inactive = [];

    /**
     * @param  array<string, mixed>  $columns
     * @param  array<int, mixed>  $activeValues
     * @param  array<int, mixed>  $inactiveValues
     */
    public function __construct(array $columns, array $activeValues = [], array $inactiveValues = [], private readonly ?string $evidence = null, private readonly bool $operatorDeclared = false)
    {
        foreach (self::FIELDS as $field) {
            $header = $columns[$field] ?? null;
            if (is_string($header) && trim($header) !== '') {
                $this->columns[$field] = trim($header);
            }
        }
        foreach ($activeValues as $v) {
            $this->active[self::status($v)] = true;
        }
        foreach ($inactiveValues as $v) {
            $this->inactive[self::status($v)] = true;
        }
        unset($this->active[''], $this->inactive['']);
    }

    public static function fromConfig(): self
    {
        $c = (array) config('personnel.sps', []);
        $evidence = is_string($c['evidence'] ?? null) && trim($c['evidence']) !== '' ? trim($c['evidence']) : null;

        return new self((array) ($c['columns'] ?? []), (array) ($c['status_values']['active'] ?? []),
            (array) ($c['status_values']['inactive'] ?? []), $evidence);
    }

    /** @return array<int, string> configuration problems; empty means usable */
    public function problems(): array
    {
        $problems = [];
        foreach (self::REQUIRED as $field) {
            if (! isset($this->columns[$field])) {
                $problems[] = "Kolom wajib '{$field}' belum dipetakan ke header PETUGAS_BOS_RAW.";
            }
        }
        $headers = array_map('mb_strtoupper', array_values($this->columns));
        if (count($headers) !== count(array_unique($headers))) {
            $problems[] = 'Satu header dipetakan ke lebih dari satu field.';
        }
        if (array_intersect_key($this->active, $this->inactive) !== []) {
            $problems[] = 'Nilai status yang sama terdaftar sebagai aktif dan nonaktif.';
        }

        return $problems;
    }

    public function origin(): string
    {
        return $this->operatorDeclared ? self::ORIGIN_OPERATOR_DECLARED
            : ($this->evidence !== null && $this->problems() === [] ? self::ORIGIN_CONFIG_VERIFIED : self::ORIGIN_CONFIG_UNVERIFIED);
    }

    /** @return array<string, string> */
    public function columns(): array
    {
        return $this->columns;
    }

    public function hasStatusVocabulary(): bool
    {
        return $this->active !== [] || $this->inactive !== [];
    }

    /** @return bool|null true active, false inactive, null unknown */
    public function statusOf(?string $raw): ?bool
    {
        $key = self::status($raw);

        return isset($this->active[$key]) ? true : (isset($this->inactive[$key]) ? false : null);
    }

    /** @return array<string, mixed> */
    public function describe(): array
    {
        return [
            'sheet' => 'PETUGAS_BOS_RAW',
            'origin' => $this->origin(),
            'evidence' => $this->evidence,
            'columns' => $this->columns,
            'status_values' => ['active' => array_keys($this->active), 'inactive' => array_keys($this->inactive)],
            'problems' => $this->problems(),
        ];
    }

    private static function status(mixed $value): string
    {
        return is_string($value) ? mb_strtoupper(trim((string) preg_replace('/\s+/u', ' ', $value))) : '';
    }
}
