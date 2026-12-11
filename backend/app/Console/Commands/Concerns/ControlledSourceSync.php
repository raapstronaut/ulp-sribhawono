<?php

namespace App\Console\Commands\Concerns;

use App\Models\SourceSyncRun;
use App\Services\Sync\SourceSyncLock;
use App\Services\Sync\SourceSyncRunRecorder;
use App\Services\Sync\SyncErrorSanitizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Siklus run log dan apply terkendali bersama untuk gangguan:sync dan keypoint:sync. Dipakai bersama
 * ReportsSyncResult.
 *
 * Hasil yang dibedakan:
 * - gagal sebelum commit: FAILED + tahap; tidak ada data bisnis yang berubah;
 * - berhasil, audit berhasil: SUCCESS dicatat di transaksi bisnis yang sama (atomik dengan commit);
 * - berhasil, finalisasi audit gagal (hanya jalur cron tanpa preview): data SUDAH di-commit; baris run
 *   tetap STARTED dan SYNC_RESULT berstatus SUCCESS_AUDIT_INCOMPLETE (tidak pernah dilaporkan
 *   sebagai rollback);
 * - STARTED yang tidak pernah selesai: status akhir tidak diketahui (lihat SyncReadiness).
 * Apply terkendali (--preview, atau SPS_SYNC_REQUIRE_PREVIEW) tidak berjalan tanpa audit.
 */
trait ControlledSourceSync
{
    private string $stage = SourceSyncRun::STAGE_CONFIG;

    /** @var array<string, mixed> */
    private array $runAttributes = [];

    private ?SourceSyncRun $run = null;

    private ?SourceSyncRunRecorder $runs = null;

    private bool $committed = false;

    private bool $auditCompleted = false;

    /** @param  \Closure(bool): int  $sync  menerima $dryRun */
    protected function runControlled(string $source, SourceSyncRunRecorder $runs, \Closure $sync): int
    {
        // Instance command dipakai ulang antar Artisan::call: state per eksekusi diatur ulang.
        $this->stage = SourceSyncRun::STAGE_CONFIG;
        $this->runAttributes = [];
        $this->committed = false;
        $this->auditCompleted = false;
        $this->runs = $runs;
        $dryRun = (bool) $this->option('dry-run');
        $this->run = $runs->start($source, $dryRun, $this->option('preview'));
        if ($this->run === null) {
            $this->warn('Catatan eksekusi (source_sync_runs) tidak tersedia; jalur tanpa preview tetap berjalan tanpa run log, apply terkendali ditolak.');
        }

        try {
            $code = $sync($dryRun);
        } catch (\Throwable $e) {
            if (! $this->auditCompleted) {
                $runs->finish($this->run, $this->committed, $this->stage, $e::class.': '.$e->getMessage(), $this->runAttributes);
            }
            throw $e;
        }
        if ($this->auditCompleted) {
            return $code;
        }
        $recorded = $runs->finish($this->run, $code === self::SUCCESS, $this->stage, $this->firstSyncError, $this->runAttributes);
        if ($this->committed && $this->run !== null && ! $recorded) {
            $this->warn("Data SUDAH di-commit, tetapi finalisasi audit run #{$this->run->getKey()} gagal; baris run tetap STARTED. Ini bukan rollback.");
            Log::warning('Sync SPS: data di-commit tetapi audit belum final', ['command' => $this->getName(), 'run' => $this->run->getKey()]);
            $this->setSyncResult('SUCCESS_AUDIT_INCOMPLETE', ['run' => $this->run->getKey()]);
        }

        return $code;
    }

    protected function isControlledApply(): bool
    {
        return $this->option('preview') !== null || (bool) config('sps_sync.require_approved_preview');
    }

    /** Format --preview diperiksa sebelum sumber dibaca. */
    protected function previewOptionIsValid(): bool
    {
        $approved = $this->option('preview');
        if ($approved === null || preg_match('/^[0-9a-f]{64}$/', $approved) === 1) {
            return true;
        }
        $this->stage = SourceSyncRun::STAGE_PREVIEW_BINDING;
        $this->error('--preview harus fingerprint SHA-256 (64 karakter heksadesimal) dari dry-run.');

        return false;
    }

    /** Pemeriksaan sebelum transaksi: preview wajib/cocok dan audit tersedia untuk apply terkendali. */
    protected function approvalAllowsApply(string $preview): bool
    {
        $this->stage = SourceSyncRun::STAGE_PREVIEW_BINDING;
        $approved = $this->option('preview');
        if ($approved === null && config('sps_sync.require_approved_preview')) {
            $this->error('Sync wajib memakai --preview dari dry-run yang disetujui (SPS_SYNC_REQUIRE_PREVIEW). PostgreSQL tidak diubah.');

            return false;
        }
        if ($approved !== null && ! hash_equals($approved, $preview)) {
            $this->error('Sumber, data PostgreSQL, dampak, atau kebijakan sudah berubah sejak preview disetujui. Jalankan dry-run baru. PostgreSQL tidak diubah.');

            return false;
        }
        if ($this->isControlledApply() && $this->run === null) {
            $this->stage = SourceSyncRun::STAGE_AUDIT;
            $this->error('Apply terkendali wajib tercatat di source_sync_runs, tetapi run log tidak tersedia (tabel belum dimigrasi atau pencatatan gagal). PostgreSQL tidak diubah.');

            return false;
        }

        return true;
    }

    /**
     * Menulis di bawah kunci per sumber. Bila ada preview disetujui, preview dihitung ulang setelah kunci
     * didapat; berbeda = tidak menulis apa pun. Status SUCCESS dicatat di transaksi yang sama.
     * Kunci hanya dipegang command sync ini; penulis lain yang tidak memakai kunci yang sama tidak
     * dihalangi.
     *
     * @param  \Closure(): string  $previewNow
     * @param  \Closure(): void  $write
     */
    protected function applyLocked(string $source, \Closure $previewNow, \Closure $write): bool
    {
        $this->stage = SourceSyncRun::STAGE_DATABASE;
        $approved = $this->option('preview');
        $controlled = $this->isControlledApply();
        $audited = false;
        $written = DB::transaction(function () use ($source, $previewNow, $write, $approved, $controlled, &$audited): bool {
            SourceSyncLock::exclusive($source);
            if ($approved !== null && ! hash_equals($approved, $previewNow())) {
                return false;
            }
            $write();
            if ($this->run !== null) {
                if ($controlled) {
                    $this->runs->complete($this->run, $this->runAttributes); // gagal = rollback seluruh apply
                    $audited = true;
                } else {
                    try {
                        DB::transaction(fn () => $this->runs->complete($this->run, $this->runAttributes)); // savepoint
                        $audited = true;
                    } catch (\Throwable) {
                        // Jalur cron: data tetap di-commit; finalisasi audit dicoba lagi setelah commit.
                    }
                }
            }

            return true;
        });
        if (! $written) {
            $this->stage = SourceSyncRun::STAGE_PREVIEW_BINDING;
            $this->error('Data PostgreSQL berubah sejak preview disetujui (diperiksa ulang di bawah kunci). Jalankan dry-run baru. PostgreSQL tidak diubah.');

            return false;
        }
        $this->committed = true;
        $this->auditCompleted = $audited;

        return true;
    }

    /** Galat setelah commit tidak boleh dilaporkan sebagai rollback. */
    protected function failureAfterAttempt(\Throwable $e, string $label): int
    {
        if ($this->committed) {
            $this->warn("{$label}: data SUDAH di-commit; galat setelah commit (bukan rollback): ".SyncErrorSanitizer::clean($e->getMessage()));

            return self::SUCCESS;
        }
        $this->error("{$label} gagal; transaksi database dibatalkan: ".SyncErrorSanitizer::clean($e->getMessage()));

        return self::FAILURE;
    }
}
