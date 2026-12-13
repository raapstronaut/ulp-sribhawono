<?php

namespace App\Console\Commands\Concerns;

use Illuminate\Support\Facades\Artisan;

/** Jalur scheduler: dry-run dan apply wajib memakai fingerprint yang sama. */
trait RunsScheduledSyncWithPreview
{
    protected function runScheduledSyncWithPreview(string $command): int
    {
        if (! (bool) config('sps_sync.scheduler_enabled', false)) {
            $this->error('Jalur scheduler SPS nonaktif (SPS_SYNC_ENABLED belum diaktifkan). PostgreSQL tidak diubah.');

            return self::FAILURE;
        }

        $dryRunCode = Artisan::call($command, ['--dry-run' => true]);
        $dryRunOutput = Artisan::output();
        $this->output->write($dryRunOutput);
        if ($dryRunCode !== self::SUCCESS) {
            return $dryRunCode;
        }

        if (preg_match('/^PREVIEW_FINGERPRINT=([0-9a-f]{64})$/m', $dryRunOutput, $matches) !== 1) {
            $this->error('Dry-run scheduler tidak menghasilkan PREVIEW_FINGERPRINT. Apply dibatalkan.');

            return self::FAILURE;
        }

        $applyCode = Artisan::call($command, ['--preview' => $matches[1]]);
        $this->output->write(Artisan::output());

        return $applyCode;
    }
}
