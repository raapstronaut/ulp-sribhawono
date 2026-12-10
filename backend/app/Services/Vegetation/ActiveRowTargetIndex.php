<?php

namespace App\Services\Vegetation;

use App\Services\Work\RowPointConflictGuard;

/**
 * Lookup index over active ROW targets whose answers are identical to checking
 * every target with RowPointConflictGuard::targetsConflict().
 *
 * - Key equality is an exact hash lookup (same as the guard's first rule).
 * - Coordinate rule: the guard conflicts only when |Δlat| < 5e-7, so buckets of
 *   width 1e-6 mean a conflicting pair is always in the same or an adjacent
 *   bucket. Every target in those buckets is passed to the guard itself, so
 *   the tree/tree exemption, legacy keys and inconsistent types follow the guard
 *   exactly. Nothing is pre-filtered by key prefix or type.
 */
final class ActiveRowTargetIndex
{
    public const CONFLICT_SAME_TARGET = 'WO_ROW_AKTIF_POHON_SAMA';

    public const CONFLICT_AT_POINT = 'WO_ROW_AKTIF_DI_TITIK';

    /** @var array<string, true> */
    private array $keys = [];

    /** @var array<int, array<int, array<string, mixed>>> */
    private array $buckets = [];

    private int $count = 0;

    /** @param iterable<array<string, mixed>> $targets */
    public function __construct(iterable $targets)
    {
        foreach ($targets as $target) {
            $this->count++;
            $key = (string) ($target['target_key'] ?? '');
            if ($key !== '') {
                $this->keys[$key] = true;
            }
            if (($target['latitude'] ?? null) !== null && ($target['longitude'] ?? null) !== null) {
                $this->buckets[self::bucket($target['latitude'])][] = $target;
            }
        }
    }

    public function count(): int
    {
        return $this->count;
    }

    /** @param array<string, mixed> $target */
    public function conflict(array $target): ?string
    {
        $key = (string) ($target['target_key'] ?? '');
        if ($key !== '' && isset($this->keys[$key])) {
            return self::CONFLICT_SAME_TARGET;
        }
        if (($target['latitude'] ?? null) === null || ($target['longitude'] ?? null) === null) {
            return null; // The guard never matches by coordinates without both coordinates.
        }
        $bucket = self::bucket($target['latitude']);
        foreach ([$bucket - 1, $bucket, $bucket + 1] as $b) {
            foreach ($this->buckets[$b] ?? [] as $other) {
                if (RowPointConflictGuard::targetsConflict($target, $other)) {
                    return self::CONFLICT_AT_POINT;
                }
            }
        }

        return null;
    }

    private static function bucket(mixed $latitude): int
    {
        return (int) floor((float) $latitude * 1e6);
    }
}
