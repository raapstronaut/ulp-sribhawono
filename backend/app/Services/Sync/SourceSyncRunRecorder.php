<?php

namespace App\Services\Sync;

use App\Models\SourceSyncRun;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Mencatat eksekusi gangguan:sync / keypoint:sync ke source_sync_runs.
 *
 * - start(): baris STARTED ditulis di luar transaksi bisnis, sehingga kegagalan tetap tercatat.
 *   Mengembalikan null bila tabel belum ada atau penulisan gagal. Jalur cron lama tetap berjalan
 *   tanpa run log; apply terkendali (--preview / wajib preview) ditolak oleh command.
 * - complete(): menandai SUCCESS di DALAM transaksi bisnis yang sama. Bila gagal, transaksi
 *   (apply terkendali) atau savepoint (jalur cron) dibatalkan, sehingga status SUCCESS hanya ada
 *   bila data benar-benar di-commit.
 * - finish(): status akhir di luar transaksi (gagal sebelum commit, dry-run, atau finalisasi audit
 *   setelah commit pada jalur cron). Hanya mengubah baris yang masih STARTED, sehingga SUCCESS dari
 *   complete() tidak pernah ditimpa FAILED. Baris yang tetap STARTED = status akhir tidak diketahui.
 */
final class SourceSyncRunRecorder
{
    private const ATTRIBUTES = ['source_fingerprint', 'preview_fingerprint', 'counts', 'source_observed_at'];

    public function start(string $source, bool $dryRun, ?string $approvedPreview = null): ?SourceSyncRun
    {
        try {
            if (! Schema::hasTable('source_sync_runs')) {
                return null;
            }

            return SourceSyncRun::query()->create([
                'source' => $source,
                'mode' => $dryRun ? SourceSyncRun::MODE_DRY_RUN : SourceSyncRun::MODE_APPLY,
                'status' => SourceSyncRun::STATUS_STARTED,
                'approved_preview' => SourceSnapshotFingerprint::isFingerprint($approvedPreview) ? $approvedPreview : null,
                'started_at' => now(),
            ]);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     *
     * @throws RuntimeException bila status tidak dapat dicatat
     */
    public function complete(SourceSyncRun $run, array $attributes): void
    {
        $updated = SourceSyncRun::query()->whereKey($run->getKey())->where('status', SourceSyncRun::STATUS_STARTED)
            ->update(self::encode($attributes) + ['status' => SourceSyncRun::STATUS_SUCCESS, 'finished_at' => now(), 'updated_at' => now()]);
        if ($updated !== 1) {
            throw new RuntimeException('Status SUCCESS run #'.$run->getKey().' tidak dapat dicatat.');
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return bool true bila status akhir tercatat oleh panggilan ini
     */
    public function finish(?SourceSyncRun $run, bool $succeeded, ?string $stage, ?string $reason, array $attributes = []): bool
    {
        if ($run === null) {
            return false;
        }
        $status = match (true) {
            ! $succeeded => SourceSyncRun::STATUS_FAILED,
            $run->mode === SourceSyncRun::MODE_DRY_RUN => SourceSyncRun::STATUS_DRY_RUN,
            default => SourceSyncRun::STATUS_SUCCESS,
        };
        try {
            return SourceSyncRun::query()->whereKey($run->getKey())->where('status', SourceSyncRun::STATUS_STARTED)->update(self::encode($attributes) + [
                'status' => $status,
                'failure_stage' => $succeeded ? null : ($stage ?? SourceSyncRun::STAGE_DATABASE),
                'failure_reason' => $succeeded ? null : SyncErrorSanitizer::clean($reason ?? 'tanpa pesan error'),
                'finished_at' => now(),
                'updated_at' => now(),
            ]) === 1;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private static function encode(array $attributes): array
    {
        $values = array_intersect_key($attributes, array_flip(self::ATTRIBUTES));
        if (array_key_exists('counts', $values)) {
            $values['counts'] = json_encode($values['counts'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }

        return $values;
    }
}
