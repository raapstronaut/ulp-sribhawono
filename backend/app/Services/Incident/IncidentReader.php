<?php

namespace App\Services\Incident;

use App\Models\IncidentReport;
use App\Models\Penyulang;
use App\Services\ShiftService;
use App\Support\IncidentReportSchema;
use App\Support\PenyulangName;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Pembaca gabungan gangguan: riwayat SPS (`gangguans`, LEGACY_SPS) + laporan internal (INTERNAL).
 *
 * Tiga kelompok selalu dipisah: legacy, internal belum tervalidasi, internal tervalidasi.
 * "Gabungan tervalidasi" = legacy + internal tervalidasi yang TIDAK tumpang tindih dengan legacy
 * (ditautkan TL ke id_gangguan, atau nomor APKT-nya sama dengan id_gangguan SPS) → tanpa hitung ganda.
 * Laporan internal belum tervalidasi tidak pernah masuk angka gabungan maupun label ML.
 */
class IncidentReader
{
    /**
     * @param  array{from: string, to: string, penyulang_id?: ?string, posko_id?: ?string}  $filters  tanggal WIB (Y-m-d)
     * @return array<string, mixed>
     */
    public function summary(array $filters): array
    {
        $legacy = $this->legacyQuery($filters);
        $legacyTotal = empty($filters['posko_id']) ? (clone $legacy)->count() : null;

        $internal = ['unvalidated' => 0, 'validated' => 0, 'rejected' => 0, 'ongoing' => 0, 'overlap' => 0];
        if (IncidentReportSchema::ready()) {
            $base = fn () => $this->internalQuery($filters);
            $internal['unvalidated'] = $base()->whereIn('validation_status', [IncidentReport::VALIDATION_MENUNGGU, IncidentReport::VALIDATION_PERLU_KOREKSI])->count();
            $internal['validated'] = $base()->where('validation_status', IncidentReport::VALIDATION_DISETUJUI)->count();
            $internal['rejected'] = $base()->where('validation_status', IncidentReport::VALIDATION_DITOLAK)->count();
            $internal['ongoing'] = $base()->where('validation_status', '!=', IncidentReport::VALIDATION_DITOLAK)->where('recovery_status', IncidentReport::RECOVERY_BELUM)->count();
            $internal['overlap'] = $this->overlapping($base()->where('validation_status', IncidentReport::VALIDATION_DISETUJUI))->count();
        }

        return [
            'legacy' => $legacyTotal,
            'internal_unvalidated' => $internal['unvalidated'],
            'internal_validated' => $internal['validated'],
            'internal_rejected' => $internal['rejected'],
            'internal_ongoing' => $internal['ongoing'],
            'validated_overlap_legacy' => $internal['overlap'],
            'combined_validated' => $legacyTotal === null ? null : $legacyTotal + $internal['validated'] - $internal['overlap'],
            'posko_filter_note' => empty($filters['posko_id']) ? null : 'Riwayat SPS tidak memiliki POSKO; angka legacy dan gabungan tidak dihitung saat filter POSKO dipakai.',
        ];
    }

    /** Laporan internal tervalidasi yang sudah terwakili di riwayat SPS. */
    public function overlapping(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNotNull('linked_gangguan_id')
            ->orWhereIn('apkt_number', DB::table('gangguans')->select('id_gangguan')));
    }

    /**
     * @param  array{from: string, to: string, penyulang_id?: ?string, posko_id?: ?string, source?: ?string, validation_status?: ?string, recovery_status?: ?string, cause?: ?string}  $filters
     */
    public function internalQuery(array $filters): Builder
    {
        [$from, $to] = self::utcRange($filters['from'], $filters['to']);

        return IncidentReport::query()
            ->whereBetween('occurred_at', [$from, $to])
            ->when($filters['penyulang_id'] ?? null, fn (Builder $q, $id) => $q->where('penyulang_id', $id))
            ->when($filters['posko_id'] ?? null, fn (Builder $q, $id) => $q->where('posko_id', $id))
            ->when($filters['validation_status'] ?? null, fn (Builder $q, $v) => $q->where('validation_status', $v))
            ->when($filters['recovery_status'] ?? null, fn (Builder $q, $v) => $q->where('recovery_status', $v))
            ->when($filters['cause'] ?? null, fn (Builder $q, $v) => $v === '__NONE__' ? $q->whereNull('cause_code') : $q->where('cause_code', $v));
    }

    /**
     * @param  array{from: string, to: string, penyulang_id?: ?string, cause?: ?string}  $filters
     */
    public function legacyQuery(array $filters): \Illuminate\Database\Query\Builder
    {
        $query = DB::table('gangguans')->whereBetween('tanggal_kejadian', [$filters['from'], $filters['to']]);
        if (! empty($filters['penyulang_id']) && ($penyulang = Penyulang::query()->find($filters['penyulang_id'])) !== null) {
            $query->whereIn(DB::raw(PenyulangName::sqlNormalized('penyulang')), PenyulangName::sourceNames($penyulang));
        }
        if (! empty($filters['cause'])) {
            $filters['cause'] === '__NONE__' ? $query->whereNull('penyebab') : $query->where('penyebab', $filters['cause']);
        }

        return $query;
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} rentang tanggal WIB → instan UTC */
    public static function utcRange(string $from, string $to): array
    {
        return [
            CarbonImmutable::parse($from, ShiftService::TIMEZONE)->startOfDay()->utc(),
            CarbonImmutable::parse($to, ShiftService::TIMEZONE)->endOfDay()->utc(),
        ];
    }
}
