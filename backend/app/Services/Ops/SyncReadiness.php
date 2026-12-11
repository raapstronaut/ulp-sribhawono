<?php

namespace App\Services\Ops;

use App\Services\Ml\Capture\PointInTimeCapture;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kesiapan sinkronisasi sumber SPS dan capture point-in-time, hanya dari bukti yang benar-benar ada:
 * - apkuk: tabel apkuk_sync_runs (status per eksekusi);
 * - gangguan/keypoint: source_sync_runs bila sudah ada eksekusi tercatat; selain itu hanya last_synced_at baris;
 * - scheduler: waktu terakhir log khusus scheduler ditulis (bukti tidak langsung, bukan heartbeat);
 * - capture: capture terbaru dan integritas hash-nya.
 * Baca saja. Tidak menjalankan sinkronisasi atau scheduler.
 */
final class SyncReadiness
{
    public const NEVER_SYNCED = 'NEVER_SYNCED';

    public const LAST_SUCCEEDED = 'LAST_SUCCEEDED';

    public const LAST_FAILED = 'LAST_FAILED';

    public const RUNNING = 'RUNNING';

    public const LAST_RESULT_UNKNOWN = 'LAST_RESULT_UNKNOWN';

    /** Run STARTED lebih tua dari ini dianggap berstatus akhir tidak diketahui. */
    public const STARTED_STALE_MINUTES = 30;

    public const FRESH = 'FRESH';

    public const POSSIBLY_STALE = 'POSSIBLY_STALE';

    /** Timestamp sinkronisasi lebih baru dari jam server: jam salah atau data tidak sah. */
    public const FUTURE_TIMESTAMP = 'FUTURE_TIMESTAMP';

    /** Ambang stale bukan bilangan bulat positif; kesegaran tidak dinilai. */
    public const INVALID_THRESHOLD = 'INVALID_THRESHOLD';

    /** @return array<string, mixed> */
    public function check(?CarbonImmutable $now = null, ?string $storagePath = null): array
    {
        $now = ($now ?? CarbonImmutable::now())->utc();
        $storagePath ??= storage_path();
        $thresholds = config('ops_monitoring.stale_after_minutes');

        $sources = [];

        $run = DB::table('apkuk_sync_runs')->orderByDesc('id')->first(['id', 'status', 'failure_stage', 'started_at', 'finished_at']);
        $lastOk = DB::table('apkuk_sync_runs')->whereIn('status', ['SUCCESS', 'SUCCESS_WITH_PENDING_RECONCILIATION'])->max('finished_at');
        $sources['apkuk'] = $this->source('apkuk', match (true) {
            $run === null => self::NEVER_SYNCED,
            $run->status === 'RUNNING' => self::RUNNING,
            $run->status === 'FAILED' => self::LAST_FAILED,
            default => self::LAST_SUCCEEDED,
        }, $lastOk, $now, self::threshold($thresholds['apkuk'] ?? null), [
            'evidence' => 'apkuk_sync_runs',
            'last_run' => $run === null ? null : ['id' => (int) $run->id, 'status' => $run->status, 'failure_stage' => $run->failure_stage,
                'started_at' => self::iso($run->started_at), 'finished_at' => self::iso($run->finished_at)],
        ]);

        $runLog = Schema::hasTable('source_sync_runs');
        foreach (['gangguan' => 'gangguans', 'keypoint' => 'keypoints'] as $key => $table) {
            $last = DB::table($table)->max('last_synced_at');
            // Dry-run tidak mengubah data sehingga tidak menentukan status sinkronisasi.
            $run = $runLog ? DB::table('source_sync_runs')->where('source', strtoupper($key))->where('mode', 'APPLY')
                ->orderByDesc('id')->first(['id', 'status', 'failure_stage', 'started_at', 'finished_at']) : null;
            if ($run === null) {
                $sources[$key] = $this->source($key, $last === null ? self::NEVER_SYNCED : self::LAST_RESULT_UNKNOWN, $last, $now, self::threshold($thresholds[$key] ?? null), [
                    'evidence' => "{$table}.last_synced_at (belum ada catatan eksekusi di source_sync_runs; sync gagal tidak tercatat)",
                ]);

                continue;
            }
            $lastOk = DB::table('source_sync_runs')->where('source', strtoupper($key))->where('mode', 'APPLY')->where('status', 'SUCCESS')->max('finished_at');
            // STARTED lebih lama dari jendela withoutOverlapping (30 menit): proses mati atau data sudah
            // di-commit tetapi audit belum final. Status akhirnya tidak diketahui, bukan "berjalan".
            $stale = $run->status === 'STARTED' && CarbonImmutable::parse((string) $run->started_at, 'UTC')->lessThan($now->subMinutes(self::STARTED_STALE_MINUTES));
            $sources[$key] = $this->source($key, match (true) {
                $stale => self::LAST_RESULT_UNKNOWN,
                $run->status === 'STARTED' => self::RUNNING,
                $run->status === 'FAILED' => self::LAST_FAILED,
                default => self::LAST_SUCCEEDED,
            }, $lastOk ?? $last, $now, self::threshold($thresholds[$key] ?? null), [
                'evidence' => 'source_sync_runs',
                'last_run' => ['id' => (int) $run->id, 'status' => $run->status, 'failure_stage' => $run->failure_stage,
                    'started_at' => self::iso($run->started_at), 'finished_at' => self::iso($run->finished_at)],
            ]);
        }

        $scheduler = [];
        foreach (config('ops_monitoring.scheduler_logs') as $key => $relative) {
            $file = $storagePath.'/'.$relative;
            $scheduler[$key] = is_file($file) ? CarbonImmutable::createFromTimestampUTC((int) filemtime($file))->toIso8601String() : null;
        }
        $latestLog = array_filter($scheduler) === [] ? null : max(array_filter($scheduler));
        $futureLog = $latestLog !== null && CarbonImmutable::parse($latestLog)->greaterThan($now->addMinutes(self::skew()));

        return [
            'checked_at' => $now->toIso8601String(),
            'thresholds' => $thresholds,
            'sources' => $sources,
            'scheduler' => [
                'status' => 'UNVERIFIED',
                'last_scheduler_log_write' => $scheduler,
                'note' => match (true) {
                    $latestLog === null => 'Tidak ada log scheduler; tidak ada bukti scheduler pernah berjalan di mesin ini.',
                    $futureLog => "Waktu log scheduler ({$latestLog}) di masa depan; jam server atau berkas log tidak dapat dipercaya.",
                    default => "Log khusus scheduler terakhir ditulis {$latestLog}. Ini bukan heartbeat; scheduler tidak dianggap berjalan tanpa bukti baru.",
                },
            ],
            'capture' => $this->capture($storagePath),
        ];
    }

    /** @param  array<string, mixed>  $extra
     * @return array<string, mixed> */
    private function source(string $key, string $status, mixed $lastSuccess, CarbonImmutable $now, ?int $threshold, array $extra): array
    {
        $last = $lastSuccess === null ? null : CarbonImmutable::parse((string) $lastSuccess, 'UTC');
        $age = $last === null ? null : (int) floor($last->diffInMinutes($now, false));

        return [
            'status' => $status,
            'last_success_or_sync_at' => $last?->toIso8601String(),
            'age_minutes' => $age,
            'freshness' => match (true) {
                $age === null => null,
                $age < -self::skew() => self::FUTURE_TIMESTAMP,
                $threshold === null => self::INVALID_THRESHOLD,
                $age > $threshold => self::POSSIBLY_STALE,
                default => self::FRESH,
            },
        ] + $extra;
    }

    /** Ambang sah hanya bilangan bulat positif; selain itu null (tidak diganti diam-diam). */
    public static function threshold(mixed $value): ?int
    {
        $int = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $int === false ? null : $int;
    }

    private static function skew(): int
    {
        return max(0, (int) config('ops_monitoring.clock_skew_minutes', 5));
    }

    /** @return array<string, mixed> */
    private function capture(string $storagePath): array
    {
        $dirs = glob($storagePath.'/'.PointInTimeCapture::DIR.'/pit-*', GLOB_ONLYDIR) ?: [];
        rsort($dirs);
        if ($dirs === []) {
            return ['status' => 'NO_CAPTURE', 'latest' => null, 'latest_valid' => null];
        }
        $capture = app(PointInTimeCapture::class);
        $newest = $capture->verify($dirs[0]);
        $valid = $newest ?? $capture->latest($storagePath);

        return [
            'status' => $newest !== null ? 'LATEST_VERIFIED' : 'LATEST_CORRUPT',
            'latest' => basename($dirs[0]),
            'latest_valid' => $valid === null ? null : ['capture_id' => $valid['manifest']['capture_id'], 'observed_at' => $valid['manifest']['observed_at']],
            'captures' => count($dirs),
        ];
    }

    private static function iso(mixed $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse((string) $value, 'UTC')->toIso8601String();
    }
}
