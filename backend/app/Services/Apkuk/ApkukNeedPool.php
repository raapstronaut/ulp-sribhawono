<?php

namespace App\Services\Apkuk;

use App\Models\ApkukInternalNeed;
use App\Models\InspectionFinding;
use App\Models\WorkOrder;
use App\Models\WorkOrderApkukTarget;
use App\Services\ApkukCandidateService;
use App\Support\InternalAssetSchema;
use App\Support\PenyulangName;

/**
 * Kolam kandidat read-only untuk kebutuhan APKUK yang dicatat TL (tanpa SPS).
 * Bentuk item sama dengan kolam INSPEKSI agar generator POSKO dan pratinjau memakainya bersama.
 * Target yang ambigu atau tidak aman ditahan dengan alasan; tidak pernah membaca/menulis `apkuks`.
 */
final class ApkukNeedPool
{
    /**
     * Kunci target kebutuhan terbuka (penyulang + tiang) → jumlah. Dipakai kolam INSPEKSI agar
     * temuan dan kebutuhan TL pada tiang yang sama sama-sama ditahan, tidak dipilih diam-diam.
     *
     * @return array<string, int>
     */
    public static function openKeys(): array
    {
        if (! InternalAssetSchema::ready()) {
            return [];
        }
        $keys = [];
        foreach (ApkukInternalNeed::query()->where('status', ApkukInternalNeed::STATUS_TERBUKA)->whereNull('follow_up_work_order_id')->with('penyulang')->get() as $need) {
            if ($need->penyulang !== null && filled($need->penyulang->kode_penyulang)) {
                $key = ApkukCandidateService::targetKey($need->penyulang->kode_penyulang, $need->no_tiang);
                $keys[$key] = ($keys[$key] ?? 0) + 1;
            }
        }

        return $keys;
    }

    /**
     * @return array{by_posko: array<string, array<int, array<string, mixed>>>, held: array<int, array<string, mixed>>, total: int, eligible: int}
     */
    public function evaluate(): array
    {
        if (! InternalAssetSchema::ready()) {
            return ['by_posko' => [], 'held' => [], 'total' => 0, 'eligible' => 0];
        }
        $map = SectionPoskoMap::load();
        $active = WorkOrderApkukTarget::query()->whereNotNull('active_target_key')->pluck('active_target_key')->flip()->all();
        $needs = ApkukInternalNeed::query()
            ->where('status', ApkukInternalNeed::STATUS_TERBUKA)
            ->whereNull('follow_up_work_order_id')
            ->with('penyulang')
            ->orderBy('created_at')->orderBy('id')
            ->get();

        // Temuan INSPEKSI POSKO tervalidasi yang belum menjadi WO, per tiang.
        $findingKeys = [];
        $findings = InspectionFinding::query()
            ->where('validation_status', InspectionFinding::VALIDATION_DISETUJUI)
            ->where('suggested_team_type', WorkOrder::TEAM_POSKO)
            ->whereNull('follow_up_work_order_id')
            ->with('inspection.penyulang')
            ->get();
        foreach ($findings as $finding) {
            $penyulang = $finding->inspection?->penyulang;
            $pole = ApkukCandidateService::normalizePole($finding->apkuk_no_tiang);
            if ($penyulang !== null && filled($penyulang->kode_penyulang) && ! in_array($pole, ['', '-', 'DUMMY'], true) && (int) $finding->apkuk_target_quantity > 0) {
                $findingKeys[ApkukCandidateService::targetKey($penyulang->kode_penyulang, $pole)] = true;
            }
        }
        $needKeys = self::openKeys();

        $held = [];
        $byPosko = [];
        foreach ($needs as $need) {
            $penyulang = $need->penyulang;
            $base = ['need_id' => $need->getKey(), 'finding_id' => null, 'inspection_id' => null, 'no_tiang' => $need->no_tiang, 'section' => $need->section_name, 'penyulang' => $penyulang?->nama_penyulang];
            if ($penyulang === null || ! $penyulang->is_active || ! filled($penyulang->kode_penyulang)) {
                $held[] = $base + ['reason' => 'PENYULANG_TIDAK_AKTIF'];

                continue;
            }
            $key = ApkukCandidateService::targetKey($penyulang->kode_penyulang, $need->no_tiang);
            $reason = match (true) {
                isset($findingKeys[$key]) || ($needKeys[$key] ?? 0) > 1 => 'TEMUAN_GANDA_SATU_TIANG',
                isset($active[$key]) => 'WO_AKTIF',
                default => null,
            };
            if ($reason !== null) {
                $held[] = $base + ['reason' => $reason, 'target_key' => $key];

                continue;
            }
            $mapped = $map->resolve(PenyulangName::canonical($penyulang->kode_penyulang), $need->section_name);
            if ($mapped['posko'] === null) {
                $held[] = $base + ['reason' => $mapped['reason'], 'target_key' => $key];

                continue;
            }
            $byPosko[$mapped['posko']->getKey()][] = $base + [
                'source' => 'TL',
                'need' => $need,
                'posko' => $mapped['posko'],
                'target_key' => $key,
                'section' => $mapped['section'],
                'quantity' => $need->quantity,
                'observed_at' => $need->created_at,
            ];
        }

        return ['by_posko' => $byPosko, 'held' => $held, 'total' => $needs->count(), 'eligible' => array_sum(array_map('count', $byPosko))];
    }
}
