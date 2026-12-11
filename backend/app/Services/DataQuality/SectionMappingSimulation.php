<?php

namespace App\Services\DataQuality;

use App\Services\Apkuk\Generation\ApkukShiftGenerator;
use App\Services\Apkuk\Generation\ApkukShiftQuota;
use App\Services\Apkuk\SectionPoskoMap;

/**
 * Simulasi BACA SAJA dampak alias Section USULAN pada kandidat APKUK yang tertahan mapping.
 * Tidak mengaktifkan alias, tidak menulis config/database, dan tidak menyediakan aksi persetujuan:
 * pengesahan tetap lewat config/section_aliases.php (status VERIFIED + approval by/at/reference).
 *
 * Distribusi "bila disetujui" dihitung dari klasifikasi yang sama (ApkukDataQuality) dan slot
 * kosong shift dari dry-run generator, dengan rumus ApkukShiftQuota::newCount. Kuota adalah batas
 * maksimum; rencana tidak pernah melebihi slot kosong dan tidak diisi dari sumber lain.
 */
final class SectionMappingSimulation
{
    public function __construct(private readonly ApkukShiftGenerator $generator) {}

    /**
     * @param  array<int, array<string, mixed>>  $rows  ApkukDataQuality::classify() dengan peta simulasi
     * @return array<string, mixed>
     */
    public function run(array $rows, SectionPoskoMap $simulated, string $date, string $shift): array
    {
        $aliases = [];
        $aliasKeys = [];
        foreach ($simulated->aliasEntries() as $entry) {
            $key = $entry['penyulang'].'|'.$entry['alias_key'];
            $aliasKeys[$key] = true;
            $onAlias = array_values(array_filter($rows, fn (array $r) => $key === $r['penyulang_canonical'].'|'.$r['section_key']));
            $byClass = array_count_values(array_column($onAlias, 'class'));
            ksort($byClass);
            $target = $simulated->resolve($entry['penyulang'], $entry['canonical']);
            $aliases[] = [
                'penyulang' => $entry['penyulang'],
                'alias' => $entry['alias'],
                'canonical' => $entry['canonical'],
                'config_status' => $entry['status'],
                'state' => $entry['state'],
                'note' => $entry['note'],
                'evidence' => $entry['provenance'],
                'approval' => $entry['approval'],
                'proposed_posko' => $target['posko']?->nama_posko,
                'target_reason' => $target['reason'],
                'active_reports' => count($onAlias),
                'by_class' => $byClass,
                'held_now' => count(array_filter($onAlias, fn (array $r) => in_array($r['class'], [ApkukDataQuality::HELD_MAPPING, ApkukDataQuality::HELD_CONFLICT], true))),
                'released_if_approved' => count(array_filter($onAlias, fn (array $r) => $r['mapping_status'] === ApkukDataQuality::MAPPING_ALIAS_PROPOSED && $r['valid'])),
            ];
        }

        // Kandidat sah tertahan yang tidak tercakup alias apa pun: butuh bukti mapping lain.
        $uncovered = [];
        foreach ($rows as $r) {
            if (! in_array($r['class'], [ApkukDataQuality::HELD_MAPPING, ApkukDataQuality::HELD_CONFLICT], true) || ! $r['valid']) {
                continue;
            }
            if (isset($aliasKeys[$r['penyulang_canonical'].'|'.$r['section_key']])) {
                continue;
            }
            $k = $r['penyulang_canonical'].'|'.$r['section_key'].'|'.$r['reason'];
            $uncovered[$k] ??= ['penyulang' => $r['penyulang_canonical'], 'section_sumber' => $r['section_efektif'] ?? $r['section_sumber'], 'reason' => $r['reason'], 'candidates' => 0];
            $uncovered[$k]['candidates']++;
        }

        // Distribusi per POSKO: saat ini vs bila alias USULAN disahkan.
        $dry = $this->generator->dryRun($date, $shift);
        $now = [];
        $after = [];
        foreach ($rows as $r) {
            if (! $r['valid']) {
                continue;
            }
            if ($r['posko'] !== null) {
                $now[$r['posko']] = ($now[$r['posko']] ?? 0) + 1;
                $after[$r['posko']] = ($after[$r['posko']] ?? 0) + 1;
            } elseif ($r['posko_if_alias_approved'] !== null) {
                $after[$r['posko_if_alias_approved']] = ($after[$r['posko_if_alias_approved']] ?? 0) + 1;
            }
        }
        $distribution = [];
        foreach ($dry['summary'] as $s) {
            $frozen = $s['status'] === ApkukShiftGenerator::POSKO_ALREADY_GENERATED;
            $slots = $frozen ? 0 : ApkukShiftQuota::newCount($s['carry_over'], $s['existing'], PHP_INT_MAX);
            $distribution[] = [
                'posko' => $s['posko'],
                'eligible_now' => $now[$s['posko']] ?? 0,
                'eligible_if_approved' => $after[$s['posko']] ?? 0,
                'occupied' => $s['carry_over'] + $s['existing'],
                'free_slots' => $slots,
                'allocation_frozen' => $frozen,
                'planned_now' => min($slots, $now[$s['posko']] ?? 0),
                'planned_if_approved' => min($slots, $after[$s['posko']] ?? 0),
            ];
        }

        return [
            'date' => $date,
            'shift' => $shift,
            'aliases' => $aliases,
            'uncovered_held' => array_values($uncovered),
            'distribution' => $distribution,
            'read_only' => true,
            'note' => 'Simulasi baca saja. Alias USULAN tidak dipakai generator sampai berstatus VERIFIED dengan approval (by, at, reference) di config/section_aliases.php.',
        ];
    }
}
