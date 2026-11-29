<?php

namespace App\Services\Work;

use App\Models\WorkOrder;
use App\Models\WorkOrderLocationTarget;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Shared PostgreSQL ROW lock for manual authors and isolated ROW generator.
 * The V14 generator already takes pg_advisory_xact_lock(210014, 14).
 * PostgreSQL sessions cannot pass the same transaction-scoped lock concurrently.
 * Lock must be acquired before inspection_findings/ROW plan row locks.
 */
final class RowPointConflictGuard
{
    public const LOCK_KEY1 = 210014;
    public const LOCK_KEY2 = 14;

    public function lock(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return; // SQLite in-memory regression tests do not have advisory locks.
        }
        if (DB::transactionLevel() < 1) {
            throw new LogicException('ROW lock harus berada dalam transaksi database.');
        }
        DB::select('SELECT pg_advisory_xact_lock(210014, 14)');
    }

    /** Compare resolved ROW target snapshots using one rule across all write paths. */
    public static function targetsConflict(array $a, array $b): bool
    {
        $aKey = (string) ($a['target_key'] ?? '');
        $bKey = (string) ($b['target_key'] ?? '');
        if ($aKey !== '' && $aKey === $bKey) {
            return true;
        }

        // Distinct verified trees may share the same GPS snapshot.
        $bothIdentifiedTrees = ($a['target_type'] ?? null) === WorkOrderLocationTarget::TYPE_VEGETASI
            && ($b['target_type'] ?? null) === WorkOrderLocationTarget::TYPE_VEGETASI
            && str_starts_with($aKey, 'POHON:') && str_starts_with($bKey, 'POHON:');

        return ! $bothIdentifiedTrees
            && ($a['latitude'] ?? null) !== null && ($a['longitude'] ?? null) !== null
            && ($b['latitude'] ?? null) !== null && ($b['longitude'] ?? null) !== null
            && abs((float) $a['latitude'] - (float) $b['latitude']) < 0.0000005
            && abs((float) $a['longitude'] - (float) $b['longitude']) < 0.0000005;
    }

    /** @param array<string, mixed> $target */
    public function assertNoActiveRowAtPoint(array $target): void
    {
        $key = (string) ($target['target_key'] ?? '');
        if ($key === '') {
            throw new LogicException('Identitas titik ROW tidak valid.');
        }
        // All ROW work types, not just the per-subtype unique key.
        $active = WorkOrderLocationTarget::query()->whereNotNull('active_target_key')
            ->whereHas('workOrder', fn ($q) => $q->where('team_type', WorkOrder::TEAM_ROW))
            ->get(['target_key', 'target_type', 'latitude', 'longitude']);

        foreach ($active as $location) {
            if (self::targetsConflict($target, $location->getAttributes())) {
                throw ValidationException::withMessages([
                    'target' => 'Titik ini sudah memiliki WO ROW aktif. Selesaikan atau batalkan WO sebelumnya.',
                ]);
            }
        }
    }
}
