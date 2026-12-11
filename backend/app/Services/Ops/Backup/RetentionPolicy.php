<?php

namespace App\Services\Ops\Backup;

use Carbon\CarbonImmutable;

/**
 * Rencana retensi (USULAN): backup terbaru per hari untuk N hari, per minggu ISO untuk N minggu,
 * per bulan untuk N bulan. Murni; hanya menghasilkan daftar simpan/pangkas, tidak menghapus apa pun.
 */
final class RetentionPolicy
{
    /**
     * @param  array<string, CarbonImmutable>  $backups  backup_id => waktu dibuat (UTC)
     * @return array{keep: array<int, string>, prune: array<int, string>}
     */
    public static function plan(array $backups, int $daily, int $weekly, int $monthly, CarbonImmutable $now): array
    {
        arsort($backups);
        $keep = [];
        $seen = ['d' => [], 'w' => [], 'm' => []];
        foreach ($backups as $id => $at) {
            foreach ([
                'd' => [$at->format('Y-m-d'), $daily, $now->startOfDay()->subDays($daily - 1)],
                'w' => [$at->format('o-W'), $weekly, $now->startOfWeek()->subWeeks($weekly - 1)],
                'm' => [$at->format('Y-m'), $monthly, $now->startOfMonth()->subMonths($monthly - 1)],
            ] as $bucket => [$key, $limit, $from]) {
                if ($limit > 0 && $at->gte($from) && ! isset($seen[$bucket][$key])) {
                    $seen[$bucket][$key] = true;
                    $keep[$id] = true;
                }
            }
        }
        $ids = array_keys($backups);

        return ['keep' => array_values(array_filter($ids, fn ($id) => isset($keep[$id]))), 'prune' => array_values(array_filter($ids, fn ($id) => ! isset($keep[$id])))];
    }
}
