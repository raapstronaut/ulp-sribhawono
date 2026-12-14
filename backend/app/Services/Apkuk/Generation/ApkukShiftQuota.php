<?php

namespace App\Services\Apkuk\Generation;

use App\Enums\WorkOrderStatus;
use App\Models\ApkukQuotaLedgerEntry;
use App\Models\ApkukShiftAllocation;
use App\Models\Posko;
use App\Models\WorkOrder;
use App\Models\WorkOrderReschedule;
use App\Services\Apkuk\ApkukSyncLock;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Kuota enam WO PEMASANGAN_APKUK per Posko per shift (keputusan pengguna 29 Okt 2026).
 *
 * - Limpahan sah: WO yang jadwalnya saat ini adalah shift ini karena reschedule DISETUJUI
 *   (approveReschedule memindahkan work_date/shift_code WO yang sama; ID dan histori tetap).
 *   WO yang sekadar belum selesai tetap berada di shift asalnya, sehingga tidak terhitung.
 * - Hanya alokasi rutin generator dan reschedule efektif yang memakai enam slot.
 * - WO manual Admin, P0, reopen, dan penggantian target berada di luar kuota.
 * - Pembatalan/penyelesaian tidak menghapus catatan slot; ledger bersifat append-only.
 */
final class ApkukShiftQuota
{
    public const TARGET_PER_SHIFT = 6;

    /** Ruang kunci advisory dua-int kuota (terpisah dari kunci bigint generator dan ApkukSyncLock). */
    public const LOCK_NAMESPACE = 720_261_029;

    /**
     * Kunci transaksi kuota satu shift (tanggal operasional + kode, semua Posko), dilepas saat
     * commit/rollback. Generator dan setiap penempatan WO APKUK biasa ke shift memegangnya selama
     * membaca slot dan menulis WO, sehingga hitungan slot selalu dibaca setelah penulis lain shift
     * itu selesai.
     *
     * Urutan kunci: kunci generator → kunci kuota → ApkukSyncLock::shared. Pemegang kunci kuota tidak
     * pernah menunggu kunci baris WO yang sudah ada, jadi pengubah jadwal boleh mengambilnya setelah
     * mengunci baris WO-nya. Reschedule disetujui (limpahan sah) tidak mengambil kunci ini karena
     * limpahan memang boleh melebihi kuota. SQLite (test) tidak mengenal kunci ini; transaksinya serial.
     */
    public static function lock(string $operationalDate, string $shiftCode): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("SET LOCAL lock_timeout = '".ApkukSyncLock::LOCK_TIMEOUT."'");
        try {
            DB::select('select pg_advisory_xact_lock(?::int, hashtext(?))', [self::LOCK_NAMESPACE, $operationalDate.'|'.$shiftCode]);
        } catch (QueryException $e) {
            // 55P03 = lock_not_available: generator atau penempatan WO lain untuk shift ini belum selesai.
            if ($e->getCode() === '55P03') {
                throw ValidationException::withMessages(['shift_code' => 'Kuota WO APKUK shift ini sedang diproses (generator atau WO lain) lebih dari '.ApkukSyncLock::LOCK_TIMEOUT.'. Tidak ada perubahan; coba lagi.']);
            }
            throw $e;
        }
    }

    /**
     * Dipertahankan sebagai guard kompatibilitas untuk pemanggil lama. WO manual tidak memanggil
     * guard ini pada WP-02; hanya alokasi yang memang menghitung slot yang diperiksa.
     */
    public function assertSlotAvailable(Posko $posko, string $operationalDate, string $shiftCode): void
    {
        $scheduled = $this->scheduled($operationalDate, $shiftCode, $posko->getKey())[$posko->getKey()] ?? null;
        $carry = $scheduled ? $scheduled['carry_over']->count() : 0;
        $other = $scheduled ? $scheduled['existing']->count() : 0;
        if ($carry + $other < self::TARGET_PER_SHIFT) {
            return;
        }

        throw ValidationException::withMessages(['shift_code' => sprintf(
            'Slot rutin WO APKUK Posko %s Shift %s hari operasional %s sudah penuh (kuota %d, terpakai %d: reschedule %d, generator %d). WO manual tetap dapat dibuat di luar kuota.',
            $posko->nama_posko, $shiftCode, CarbonImmutable::parse($operationalDate)->format('d/m/Y'), self::TARGET_PER_SHIFT, $carry + $other, $carry, $other,
        )]);
    }

    /**
     * `existing` hanya generator rutin; `carry_over` hanya reschedule efektif. `manual` dan
     * `outside_quota` disediakan untuk monitor agar total pekerjaan tidak disalahartikan sebagai
     * slot generator.
     *
     * @return array<string, array{carry_over: Collection<int, WorkOrder>, existing: Collection<int, WorkOrder>, manual: Collection<int, WorkOrder>, outside_quota: Collection<int, WorkOrder>}> per posko_id
     */
    public function scheduled(string $operationalDate, string $shiftCode, ?string $poskoId = null): array
    {
        $workOrders = WorkOrder::query()->apkuk()
            ->whereDate('work_date', $operationalDate)
            ->where('shift_code', $shiftCode)
            ->whereNotNull('posko_id')
            ->when($poskoId !== null, fn ($query) => $query->where('posko_id', $poskoId))
            ->with(['reschedules' => fn ($query) => $query->whereIn('status', WorkOrderReschedule::effectiveStatuses())])
            ->orderBy('code')
            ->get();

        $result = [];
        foreach ($workOrders as $workOrder) {
            $result[$workOrder->posko_id] ??= [
                'carry_over' => collect(),
                'existing' => collect(),
                'manual' => collect(),
                'outside_quota' => collect(),
            ];

            if (self::isCarryOver($workOrder)) {
                $result[$workOrder->posko_id]['carry_over']->push($workOrder);
            } elseif ($workOrder->getAttribute('reopened_at') !== null) {
                // WO dibuka kembali (WP-04) di luar kuota generator, apa pun sumber aslinya.
                $result[$workOrder->posko_id]['outside_quota']->push($workOrder);
            } elseif ($workOrder->generation_run_id !== null || $workOrder->source === WorkOrder::SOURCE_SYSTEM) {
                $result[$workOrder->posko_id]['existing']->push($workOrder);
            } elseif ($workOrder->source === WorkOrder::SOURCE_ADMIN_MANUAL) {
                $result[$workOrder->posko_id]['manual']->push($workOrder);
                $result[$workOrder->posko_id]['outside_quota']->push($workOrder);
            } else {
                $result[$workOrder->posko_id]['outside_quota']->push($workOrder);
            }
        }

        // Legacy allocation rows remain evidence that a canceled/completed generator slot was
        // issued, even if the WO is no longer present in the current schedule query.
        if (self::ledgerAvailable()) {
            foreach (ApkukQuotaLedgerEntry::query()
                ->whereDate('operational_date', $operationalDate)
                ->where('shift_code', $shiftCode)
                ->when($poskoId !== null, fn ($query) => $query->where('posko_id', $poskoId))
                ->where('counts_toward_routine', true)
                ->where('allocation_type', self::generatorType())
                ->with('workOrder')
                ->get() as $entry) {
                $result[$entry->posko_id] ??= ['carry_over' => collect(), 'existing' => collect(), 'manual' => collect(), 'outside_quota' => collect()];
                if ($entry->workOrder && ! $result[$entry->posko_id]['existing']->contains('id', $entry->workOrder->id)
                    && ! $result[$entry->posko_id]['carry_over']->contains('id', $entry->workOrder->id)) {
                    $result[$entry->posko_id]['existing']->push($entry->workOrder);
                    // Slot generator asli pada shift ini tetap terhitung sekali; WO yang dibuka kembali
                    // ke shift yang sama tidak ditampilkan dua kali sebagai di luar kuota.
                    $result[$entry->posko_id]['outside_quota'] = $result[$entry->posko_id]['outside_quota']
                        ->reject(fn (WorkOrder $workOrder) => $workOrder->id === $entry->workOrder->id)->values();
                }
            }
        }

        return $result;
    }

    /**
     * Catat satu penggunaan/penempatan tanpa pernah menghapus atau mengurangi entry lama.
     */
    public function record(WorkOrder $workOrder, string $allocationType, string $operationalDate, string $shiftCode, ?string $eventKey = null, ?WorkOrderReschedule $reschedule = null, array $metadata = []): void
    {
        if (! self::ledgerAvailable() || $workOrder->posko_id === null) {
            return;
        }

        $counts = in_array($allocationType, [ApkukQuotaLedgerEntry::GENERATOR, ApkukQuotaLedgerEntry::RESCHEDULE], true);
        ApkukQuotaLedgerEntry::query()->firstOrCreate(
            ['event_key' => $eventKey ?? $allocationType.'|'.$workOrder->getKey().'|'.$operationalDate.'|'.$shiftCode],
            [
                'work_order_id' => $workOrder->getKey(),
                'reschedule_id' => $reschedule?->getKey(),
                'posko_id' => $workOrder->posko_id,
                'operational_date' => $operationalDate,
                'shift_code' => $shiftCode,
                'allocation_type' => $allocationType,
                'quantity' => 1,
                'counts_toward_routine' => $counts,
                'metadata' => $metadata,
                'allocated_at' => now(),
            ],
        );
    }

    public static function ledgerAvailable(): bool
    {
        try {
            return Schema::hasTable('apkuk_quota_ledger_entries');
        } catch (QueryException) {
            return false;
        }
    }

    private static function generatorType(): string
    {
        return ApkukQuotaLedgerEntry::GENERATOR;
    }

    /**
     * Rumus kuota. Tanpa WO lain terjadwal (existing = 0) sama dengan rumus pengguna:
     * new_slots = max(0, 6 − limpahan); shortfall = max(0, 6 − limpahan − baru); overload = max(0, limpahan − 6).
     *
     * @return array{target: int, carry_over: int, existing: int, new_slots: int, new: int, total: int, shortfall: int, overload: int}
     */
    public static function compute(int $carryOver, int $existing, int $newCount): array
    {
        $occupied = $carryOver + $existing;
        $total = $occupied + $newCount;

        return [
            'target' => self::TARGET_PER_SHIFT,
            'carry_over' => $carryOver,
            'existing' => $existing,
            'new_slots' => max(0, self::TARGET_PER_SHIFT - $occupied),
            'new' => $newCount,
            'total' => $total,
            'shortfall' => max(0, self::TARGET_PER_SHIFT - $total),
            'overload' => max(0, $total - self::TARGET_PER_SHIFT),
        ];
    }

    /**
     * Jumlah WO baru yang boleh dibuat: min(slot kosong, kandidat valid).
     */
    public static function newCount(int $carryOver, int $existing, int $eligibleCandidates): int
    {
        return min(max(0, self::TARGET_PER_SHIFT - $carryOver - $existing), max(0, $eligibleCandidates));
    }

    private static function isCarryOver(WorkOrder $workOrder): bool
    {
        $date = $workOrder->work_date?->toDateString();
        // WP-04: reschedule dari siklus sebelum buka kembali tidak berlaku untuk siklus baru.
        $reopenedAt = $workOrder->getAttribute('reopened_at');

        return $workOrder->reschedules->contains(fn (WorkOrderReschedule $reschedule) => ($reopenedAt === null || $reschedule->created_at?->gt($reopenedAt))
            && in_array($reschedule->status, WorkOrderReschedule::effectiveStatuses(), true)
            && $reschedule->proposed_work_date?->toDateString() === $date
            && ($reschedule->proposed_shift_code ?? $workOrder->shift_code) === $workOrder->shift_code);
    }
}
