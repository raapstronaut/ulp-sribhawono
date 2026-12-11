<?php

namespace App\Services\Sync;

use App\Enums\WorkOrderStatus;
use Illuminate\Support\Facades\DB;

/**
 * Selisih sumber KEYPOINT_RAW terhadap tabel keypoints (sumber SPS_BOS) sebelum upsert. Baca saja.
 * Identitas: legacy_key (PENYULANG + JENIS + NAMA). Dampak perubahan koordinat dipisah: pernah dirujuk
 * temuan, temuan terbuka, WO aktif, dan histori pekerjaan (lokasi temuan/WO tidak ikut berubah).
 */
final class KeypointSyncDiff
{
    public const COMPARED = ['penyulang', 'jenis', 'nama', 'koordinat_raw', 'latitude', 'longitude', 'note', 'source_row_number'];

    public const LOCATION = ['koordinat_raw', 'latitude', 'longitude'];

    /**
     * @param  array<int, array<string, mixed>>  $records
     * @return array{new: array<int, string>, changed: array<string, array<int, string>>, unchanged: int, missing_from_source: array<int, string>, location_changed: array<int, string>, location_impact: array<string, array<int, string>>}
     */
    public static function compare(array $records, string $source): array
    {
        $existing = [];
        foreach (DB::table('keypoints')->where('sumber_input', $source)->whereNotNull('legacy_key')
            ->select(['id', 'legacy_key', ...self::COMPARED])->cursor() as $row) {
            $existing[$row->legacy_key] = (array) $row;
        }

        $new = $changed = $location = [];
        $unchanged = 0;
        $seen = [];
        foreach ($records as $record) {
            $key = $record['legacy_key'];
            $seen[$key] = true;
            if (! isset($existing[$key])) {
                $new[] = $key;

                continue;
            }
            $columns = array_values(array_filter(self::COMPARED,
                fn (string $c) => self::normalize($c, $record[$c] ?? null) !== self::normalize($c, $existing[$key][$c] ?? null)));
            if ($columns === []) {
                $unchanged++;

                continue;
            }
            $changed[$key] = $columns;
            if (array_intersect($columns, self::LOCATION) !== []) {
                $location[$key] = (int) $existing[$key]['id'];
            }
        }

        return [
            'new' => $new,
            'changed' => $changed,
            'unchanged' => $unchanged,
            'missing_from_source' => array_values(array_diff(array_keys($existing), array_keys($seen))),
            'location_changed' => array_keys($location),
            'location_impact' => self::impact($location),
        ];
    }

    /**
     * Dampak perubahan koordinat per kategori (legacy_key, urut). Satu keypoint dapat masuk lebih dari
     * satu kategori.
     * - referenced_by_findings: pernah dirujuk temuan inspeksi/PASILA (status apa pun);
     * - open_findings: temuan inspeksi MENUNGGU_VALIDASI atau DISETUJUI tanpa WO tindak lanjut, atau
     *   temuan PASILA dengan usulan P0 MENUNGGU_ACC;
     * - active_work_orders: WO belum terminal yang menargetkan keypoint (target lokasi KEYPOINT, WO
     *   tindak lanjut temuan inspeksi, atau WO P0 dari temuan yang merujuk keypoint);
     * - work_history: WO terkait yang sudah SELESAI/SELESAI_DITERUSKAN.
     *
     * @param  array<string, int>  $location  legacy_key => keypoint id
     * @return array{referenced_by_findings: array<int, string>, open_findings: array<int, string>, active_work_orders: array<int, string>, work_history: array<int, string>}
     */
    private static function impact(array $location): array
    {
        $result = ['referenced_by_findings' => [], 'open_findings' => [], 'active_work_orders' => [], 'work_history' => []];
        if ($location === []) {
            return $result;
        }
        $byId = array_flip($location);
        $ids = array_values($location);
        $add = function (string $category, int|string $keypointId) use (&$result, $byId): void {
            $key = $byId[(int) $keypointId] ?? null;
            if ($key !== null && ! in_array($key, $result[$category], true)) {
                $result[$category][] = $key;
            }
        };

        $inspection = DB::table('inspection_findings')->whereIn('keypoint_id', $ids)->get(['id', 'keypoint_id', 'validation_status', 'follow_up_work_order_id']);
        $pasila = DB::table('pasila_findings')->whereIn('keypoint_id', $ids)->get(['id', 'keypoint_id']);
        $workOrders = []; // work_order_id => keypoint ids
        foreach ($inspection as $f) {
            $add('referenced_by_findings', $f->keypoint_id);
            if ($f->validation_status === 'MENUNGGU_VALIDASI' || ($f->validation_status === 'DISETUJUI' && $f->follow_up_work_order_id === null)) {
                $add('open_findings', $f->keypoint_id);
            }
            if ($f->follow_up_work_order_id !== null) {
                $workOrders[$f->follow_up_work_order_id][] = $f->keypoint_id;
            }
        }
        foreach ($pasila as $f) {
            $add('referenced_by_findings', $f->keypoint_id);
        }
        $findingKeypoint = $inspection->pluck('keypoint_id', 'id')->all() + $pasila->pluck('keypoint_id', 'id')->all();
        if ($findingKeypoint !== []) {
            foreach (DB::table('p0_items')->where(fn ($q) => $q->whereIn('inspection_finding_id', array_keys($findingKeypoint))
                ->orWhereIn('pasila_finding_id', array_keys($findingKeypoint)))->get(['inspection_finding_id', 'pasila_finding_id', 'approval_status', 'work_order_id']) as $p0) {
                $keypointId = $findingKeypoint[$p0->inspection_finding_id ?? $p0->pasila_finding_id] ?? null;
                if ($keypointId === null) {
                    continue;
                }
                if ($p0->approval_status === 'MENUNGGU_ACC') {
                    $add('open_findings', $keypointId);
                }
                if ($p0->work_order_id !== null) {
                    $workOrders[$p0->work_order_id][] = $keypointId;
                }
            }
        }
        foreach (DB::table('work_order_location_targets')->where('target_type', 'KEYPOINT')->whereIn('source_ref', array_map('strval', $ids))
            ->get(['work_order_id', 'source_ref']) as $target) {
            $workOrders[$target->work_order_id][] = (int) $target->source_ref;
        }
        if ($workOrders !== []) {
            foreach (DB::table('work_orders')->whereIn('id', array_keys($workOrders))->get(['id', 'status']) as $wo) {
                $status = WorkOrderStatus::tryFrom((string) $wo->status);
                foreach ($workOrders[$wo->id] as $keypointId) {
                    if ($status !== null && ! $status->isTerminal()) {
                        $add('active_work_orders', $keypointId);
                    } elseif (in_array($status, [WorkOrderStatus::Selesai, WorkOrderStatus::SelesaiDiteruskan], true)) {
                        $add('work_history', $keypointId);
                    }
                }
            }
        }
        foreach ($result as &$keys) {
            sort($keys);
        }

        return $result;
    }

    private static function normalize(string $column, mixed $value): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        if (in_array($column, ['latitude', 'longitude'], true)) {
            return is_numeric($value) ? number_format((float) $value, 7, '.', '') : trim((string) $value);
        }
        if ($column === 'source_row_number') {
            return (string) (int) $value;
        }

        return trim((string) $value);
    }
}
