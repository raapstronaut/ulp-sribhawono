<?php

namespace App\Services\Apkuk;

use App\Enums\WorkOrderStatus;
use App\Support\PenyulangName;
use Illuminate\Support\Facades\DB;

/**
 * Dampak rencana apkuk:sync terhadap pekerjaan dan kepemilikan (BACA SAJA), untuk tinjauan Admin.
 *
 * Sync hanya memperbarui baris apkuks; WO memegang salinan sumbernya sendiri di
 * work_order_apkuk_targets (source_status, source_kurang_bh, section_source, ...), sehingga WO
 * aktif dan histori pekerjaan tidak berubah otomatis. Semua jenis perubahan rencana diperiksa:
 * updates, missing, returned (muncul kembali), dan held (dugaan perubahan identitas).
 *
 * Perubahan kolom kepemilikan (penyulang/section/no_tiang) dibedakan dari perubahan POSKO yang
 * terbukti: POSKO sebelum dan sesudah dihitung dengan SectionPoskoMap dan Section efektif
 * (koreksi Admin aktif tetap berlaku), sama seperti generator.
 */
final class ApkukSyncImpact
{
    public const NEED_COLUMNS = ['kurang_bh', 'terpasang_bh', 'status'];

    public const OWNERSHIP_COLUMNS = ['penyulang', 'section', 'no_tiang'];

    public const POSKO_SAME = 'SAMA';

    public const POSKO_CHANGED = 'BERUBAH';

    public const POSKO_LOST = 'MENJADI_TIDAK_TERBUKTI';

    public const POSKO_GAINED = 'MENJADI_TERBUKTI';

    public const POSKO_UNPROVEN = 'TIDAK_TERBUKTI';

    public const KEYS = ['update_on_active_wo', 'missing_on_active_wo', 'returned_with_work', 'held_on_active_wo', 'need_changed', 'ownership_field_changed', 'posko_changed', 'with_work_history'];

    /** @return array<string, array<int, array<string, mixed>>> */
    public function analyze(ApkukSyncPlan $plan, ?SectionPoskoMap $map = null): array
    {
        $heldIds = [];
        foreach ($plan->held as $held) {
            $heldIds = array_merge($heldIds, $held['candidate_apkuk_ids'], array_filter([$held['apkuk_id']]));
        }
        $ids = array_merge(array_column($plan->updates, 'apkuk_id'), array_column($plan->missing, 'apkuk_id'), array_column($plan->returned, 'apkuk_id'), $heldIds);
        $work = $this->workOrders($ids);
        $impact = array_fill_keys(self::KEYS, []);
        $row = fn (int $id, ?string $sourceId, ?string $pole, array $columns = []) => [
            'apkuk_id' => $id, 'source_id' => $sourceId, 'no_tiang' => $pole, 'columns' => $columns,
            'active_wo' => $work[$id]['active'] ?? [], 'all_wo' => $work[$id]['all'] ?? [],
        ];

        $ownershipUpdates = array_filter($plan->updates, fn (array $u) => array_intersect($u['columns'], self::OWNERSHIP_COLUMNS) !== []);
        $posko = $ownershipUpdates === [] ? [] : $this->poskoChanges($ownershipUpdates, $map ?? SectionPoskoMap::load());

        foreach ($plan->updates as $update) {
            $r = $row($update['apkuk_id'], $update['record']['source_id'] ?? null, $update['record']['no_tiang'] ?? null, $update['columns']);
            if ($r['active_wo'] !== []) {
                $impact['update_on_active_wo'][] = $r;
            }
            if (array_intersect($update['columns'], self::NEED_COLUMNS) !== []) {
                $impact['need_changed'][] = $r;
            }
            if (isset($posko[$update['apkuk_id']])) {
                $r += $posko[$update['apkuk_id']];
                $impact['ownership_field_changed'][] = $r;
                if ($r['posko_change'] !== self::POSKO_SAME && $r['posko_change'] !== self::POSKO_UNPROVEN) {
                    $impact['posko_changed'][] = $r;
                }
            }
            if ($r['all_wo'] !== []) {
                $impact['with_work_history'][] = $r;
            }
        }
        foreach ($plan->missing as $missing) {
            $r = $row($missing['apkuk_id'], $missing['source_id'], $missing['no_tiang']);
            if ($r['active_wo'] !== []) {
                $impact['missing_on_active_wo'][] = $r;
            } elseif ($r['all_wo'] !== []) {
                $impact['with_work_history'][] = $r;
            }
        }
        foreach ($plan->returned as $returned) {
            $r = $row($returned['apkuk_id'], $returned['record']['source_id'] ?? null, $returned['record']['no_tiang'] ?? null);
            if ($r['all_wo'] !== []) {
                $impact['returned_with_work'][] = $r;
            }
        }
        foreach ($plan->held as $held) {
            $codes = [];
            foreach ($held['candidate_apkuk_ids'] as $candidateId) {
                $codes = array_merge($codes, $work[$candidateId]['active'] ?? []);
            }
            if ($codes !== []) {
                $impact['held_on_active_wo'][] = [
                    'apkuk_id' => $held['apkuk_id'], 'source_id' => $held['record']['source_id'] ?? null, 'no_tiang' => $held['record']['no_tiang'] ?? null,
                    'columns' => [], 'candidate_apkuk_ids' => $held['candidate_apkuk_ids'], 'active_wo' => array_values(array_unique($codes)), 'all_wo' => [],
                ];
            }
        }

        return $impact;
    }

    /**
     * @param  array<int, array{record: array<string, mixed>, apkuk_id: int, columns: array<int, string>}>  $updates
     * @return array<int, array{posko_before: ?string, posko_after: ?string, posko_change: string}>
     */
    private function poskoChanges(array $updates, SectionPoskoMap $map): array
    {
        $ids = array_column($updates, 'apkuk_id');
        $current = DB::table('apkuks')->whereIn('id', $ids)->get(['id', 'penyulang', 'section'])->keyBy('id');
        $overrides = ApkukSectionService::activeOverrides($ids);
        $resolve = function (?string $penyulang, ?string $section, ?string $override) use ($map): ?string {
            $effective = ApkukSectionService::effective($section, $override)['value'];
            $canonical = PenyulangName::canonical($penyulang);

            return $effective === null || $canonical === null ? null : $map->resolve($canonical, $effective)['posko']?->nama_posko;
        };

        $out = [];
        foreach ($updates as $update) {
            $id = $update['apkuk_id'];
            $old = $current[$id] ?? null;
            $before = $old ? $resolve($old->penyulang, $old->section, $overrides[$id] ?? null) : null;
            $after = $resolve($update['record']['penyulang'] ?? null, $update['record']['section'] ?? null, $overrides[$id] ?? null);
            $out[$id] = ['posko_before' => $before, 'posko_after' => $after, 'posko_change' => match (true) {
                $before === null && $after === null => self::POSKO_UNPROVEN,
                $before === $after => self::POSKO_SAME,
                $after === null => self::POSKO_LOST,
                $before === null => self::POSKO_GAINED,
                default => self::POSKO_CHANGED,
            }];
        }

        return $out;
    }

    /**
     * WO aktif = status belum terminal (DIBATALKAN, SELESAI, SELESAI_DITERUSKAN bukan aktif).
     * Histori = semua WO kecuali DIBATALKAN.
     *
     * @param  array<int, int>  $ids
     * @return array<int, array{active: array<int, string>, all: array<int, string>}>
     */
    private function workOrders(array $ids): array
    {
        $active = array_map(fn (WorkOrderStatus $s) => $s->value, WorkOrderStatus::active());
        $map = [];
        foreach (array_chunk(array_values(array_unique(array_filter($ids))), 500) as $chunk) {
            $rows = DB::table('work_order_apkuk_targets')
                ->join('work_orders', 'work_orders.id', '=', 'work_order_apkuk_targets.work_order_id')
                ->whereIn('work_order_apkuk_targets.apkuk_id', $chunk)
                ->where('work_orders.status', '!=', WorkOrderStatus::Dibatalkan->value)
                ->get(['work_order_apkuk_targets.apkuk_id', 'work_orders.code', 'work_orders.status']);
            foreach ($rows as $r) {
                $map[(int) $r->apkuk_id]['all'][] = $r->code;
                if (in_array($r->status, $active, true)) {
                    $map[(int) $r->apkuk_id]['active'][] = $r->code;
                }
            }
        }

        return $map;
    }
}
