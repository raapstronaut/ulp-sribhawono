<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Satu eksekusi gangguan:sync atau keypoint:sync, termasuk dry-run (status DRY_RUN).
 * STARTED tanpa finished_at berarti proses masih berjalan, berhenti mendadak, atau data sudah di-commit
 * tetapi finalisasi audit gagal (jalur cron): status akhirnya tidak diketahui dari tabel ini saja.
 */
class SourceSyncRun extends Model
{
    public const SOURCE_GANGGUAN = 'GANGGUAN';

    public const SOURCE_KEYPOINT = 'KEYPOINT';

    public const MODE_APPLY = 'APPLY';

    public const MODE_DRY_RUN = 'DRY_RUN';

    public const STATUS_STARTED = 'STARTED';

    public const STATUS_SUCCESS = 'SUCCESS';

    public const STATUS_FAILED = 'FAILED';

    public const STATUS_DRY_RUN = 'DRY_RUN';

    public const STAGE_CONFIG = 'CONFIG';

    public const STAGE_SOURCE_READ = 'SOURCE_READ';

    public const STAGE_SOURCE_VALIDATION = 'SOURCE_VALIDATION';

    public const STAGE_SNAPSHOT_GUARD = 'SNAPSHOT_GUARD';

    public const STAGE_PREVIEW_BINDING = 'PREVIEW_BINDING';

    public const STAGE_DATABASE = 'DATABASE';

    /** Apply terkendali ditolak karena audit (run log) tidak dapat dicatat. */
    public const STAGE_AUDIT = 'AUDIT';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'counts' => 'array',
            'source_observed_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
