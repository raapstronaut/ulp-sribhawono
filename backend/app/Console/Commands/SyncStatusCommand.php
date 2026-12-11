<?php

namespace App\Console\Commands;

use App\Services\Ops\SyncReadiness;
use App\Services\Vegetation\ReadOnlySnapshot;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Status sinkronisasi sumber, bukti scheduler, dan capture point-in-time (baca saja). */
final class SyncStatusCommand extends Command
{
    protected $signature = 'ops:sync-status {--json : Keluaran JSON}';

    protected $description = 'Kesiapan sinkronisasi SPS, scheduler, dan capture point-in-time (baca saja)';

    public function handle(SyncReadiness $readiness): int
    {
        $r = ReadOnlySnapshot::run(DB::connection(), fn () => $readiness->check());
        if ($this->option('json')) {
            $this->line(json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }
        $this->table(['Sumber', 'Status', 'Terakhir', 'Umur (menit)', 'Kesegaran'], array_map(fn (string $k, array $s) => [
            $k, $s['status'], $s['last_success_or_sync_at'] ?? '-', $s['age_minutes'] ?? '-', $s['freshness'] ?? '-',
        ], array_keys($r['sources']), $r['sources']));
        $this->line("Ambang stale ({$r['thresholds']['status']}): gangguan {$r['thresholds']['gangguan']} · apkuk {$r['thresholds']['apkuk']} · keypoint {$r['thresholds']['keypoint']} menit");
        $this->line('Scheduler: '.$r['scheduler']['status'].' · '.$r['scheduler']['note']);
        $c = $r['capture'];
        $this->line('Capture point-in-time: '.$c['status'].($c['latest_valid'] ? ' · terakhir valid '.$c['latest_valid']['capture_id'].' ('.$c['latest_valid']['observed_at'].')' : ''));

        return self::SUCCESS;
    }
}
