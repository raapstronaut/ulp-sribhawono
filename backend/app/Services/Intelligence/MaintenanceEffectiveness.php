<?php

namespace App\Services\Intelligence;

use App\Enums\WorkOrderStatus;
use App\Models\WorkOrder;
use App\Services\Incident\IncidentReader;
use App\Services\ShiftService;
use App\Support\PenyulangName;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * WP-08 D4 — evaluasi efektivitas pemeliharaan, DESKRIPTIF saja (bukan klaim sebab-akibat).
 *
 * - Hanya WO berstatus SELESAI (selesai fisik). SELESAI_DITERUSKAN dan DIBATALKAN dilaporkan
 *   terpisah dan tidak dihitung sebagai realisasi.
 * - Satu WO dihitung sekali (per id), sehingga reopen/riwayat status tidak menggandakan hitungan.
 * - WO uji (catatan memuat "UJI INTEGRASI" atau diawali "[DEMO]") dikeluarkan.
 * - Per penyulang: kejadian tervalidasi N hari sebelum vs N hari sesudah penyelesaian PERTAMA
 *   pada periode. Hanya dibandingkan bila jendela sesudah sudah lewat seluruhnya (matang).
 * - Di bawah ambang minimum → DATA_TIDAK_MEMADAI; tidak ada grafik atau angka yang dikarang.
 */
final class MaintenanceEffectiveness
{
    public const VERSION = 'wp08.maintenance_effectiveness.v1';

    public const WINDOW_DAYS = 90;

    /** Ambang development (bukan standar PLN): minimal WO selesai fisik untuk evaluasi. */
    public const MIN_COMPLETED = 10;

    /** Minimal kelompok penyulang dengan jendela matang. */
    public const MIN_MATURE_GROUPS = 3;

    public function __construct(private readonly IncidentReader $incidents) {}

    /** @return array<string, mixed> */
    public function evaluate(CarbonImmutable $from, CarbonImmutable $to, ?string $penyulangId = null, ?CarbonImmutable $asOf = null): array
    {
        $asOf ??= CarbonImmutable::now(ShiftService::TIMEZONE);
        [$fromUtc, $toUtc] = [$from->startOfDay()->utc(), $to->endOfDay()->utc()];
        $scope = fn (): Builder => WorkOrder::query()
            ->when($penyulangId, fn ($q) => $q->where('penyulang_id', $penyulangId))
            ->whereBetween('completed_at', [$fromUtc, $toUtc]);

        $completed = $scope()->where('status', WorkOrderStatus::Selesai->value)->with('penyulang:id,kode_penyulang,nama_penyulang')
            ->orderBy('completed_at')->get()->unique('id');
        $test = $completed->filter(fn (WorkOrder $w) => self::isTest($w->notes));
        $real = $completed->reject(fn (WorkOrder $w) => self::isTest($w->notes))->values();

        $exclusions = [
            'selesai_diteruskan' => $scope()->where('status', WorkOrderStatus::SelesaiDiteruskan->value)->count(),
            'dibatalkan' => WorkOrder::query()->when($penyulangId, fn ($q) => $q->where('penyulang_id', $penyulangId))
                ->where('status', WorkOrderStatus::Dibatalkan->value)->whereBetween('updated_at', [$fromUtc, $toUtc])->count(),
            'uji_integrasi' => $test->count(),
        ];

        $byType = $real->groupBy(fn (WorkOrder $w) => $w->team_type.' · '.$w->work_type)->map->count()->sortDesc()->all();
        $groups = [];
        foreach ($real->groupBy(fn (WorkOrder $w) => PenyulangName::canonical($w->penyulang?->kode_penyulang) ?: '(tanpa penyulang)') as $key => $items) {
            $first = CarbonImmutable::parse($items->first()->completed_at)->setTimezone(ShiftService::TIMEZONE)->startOfDay();
            $beforeFrom = $first->subDays(self::WINDOW_DAYS);
            $afterTo = $first->addDays(self::WINDOW_DAYS);
            $mature = $afterTo->lte($asOf->startOfDay());
            $count = fn (CarbonImmutable $a, CarbonImmutable $b) => count(array_filter(
                $this->incidents->validatedEvents($a->toDateString(), $b->toDateString()),
                fn ($e) => $e['penyulang'] === $key,
            ));
            $groups[] = [
                'penyulang' => $items->first()->penyulang?->nama_penyulang ?? $key,
                'key' => $key,
                'completed' => $items->count(),
                'by_type' => $items->groupBy('team_type')->map->count()->all(),
                'sections' => $items->pluck('section_name')->filter()->unique()->values()->all(),
                'first_completed' => $first->toDateString(),
                'window' => ['before' => [$beforeFrom->toDateString(), $first->subDay()->toDateString()], 'after' => [$first->addDay()->toDateString(), $afterTo->toDateString()]],
                'mature' => $mature,
                'before' => $count($beforeFrom, $first->subDay()),
                'after' => $mature ? $count($first->addDay(), $afterTo) : null,
            ];
        }
        $matureGroups = count(array_filter($groups, fn ($g) => $g['mature']));
        $sufficient = $real->count() >= self::MIN_COMPLETED && $matureGroups >= self::MIN_MATURE_GROUPS;

        return [
            'version' => self::VERSION,
            'status' => $sufficient ? 'DESKRIPTIF' : 'DATA_TIDAK_MEMADAI',
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'window_days' => self::WINDOW_DAYS,
            'thresholds' => ['min_completed' => self::MIN_COMPLETED, 'min_mature_groups' => self::MIN_MATURE_GROUPS, 'status' => 'USULAN_DEVELOPMENT'],
            'completed' => $real->count(),
            'by_type' => $byType,
            'exclusions' => $exclusions,
            'mature_groups' => $matureGroups,
            'groups' => $groups,
            'reason' => $sufficient ? null : sprintf(
                'Realisasi belum cukup untuk evaluasi: %d WO selesai fisik (minimal %d) dan %d penyulang dengan jendela %d hari yang sudah lewat (minimal %d).',
                $real->count(), self::MIN_COMPLETED, $matureGroups, self::WINDOW_DAYS, self::MIN_MATURE_GROUPS,
            ),
            'caveat' => 'Perbandingan sebelum/sesudah bersifat deskriptif. Perubahan jumlah gangguan dapat dipengaruhi cuaca, musim, beban, dan pekerjaan lain; tidak membuktikan sebab-akibat.',
        ];
    }

    public static function isTest(?string $notes): bool
    {
        $notes = (string) $notes;

        return stripos($notes, 'UJI INTEGRASI') !== false || str_starts_with(ltrim($notes), '[DEMO]');
    }
}
