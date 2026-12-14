<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Satu eksekusi generator WO ROW harian (WP-05): pratinjau atau generate, beserta ringkasan per
 * tim, kandidat tertahan, dan pesan pengaman. Jejak audit; tidak pernah diubah setelah selesai.
 */
class RowGenerationRun extends Model
{
    public const MODE_PREVIEW = 'PREVIEW';

    public const MODE_GENERATE = 'GENERATE';

    public const STATUS_COMPLETED = 'COMPLETED';

    public const STATUS_COMPLETED_EMPTY = 'EMPTY';

    public const STATUS_ALREADY_DONE = 'ALREADY_DONE';

    public const STATUS_REFUSED = 'REFUSED';

    public const STATUS_NOT_YET = 'NOT_YET';

    public const STATUS_CUTOFF = 'CUTOFF';

    public const STATUS_FAILED = 'FAILED';

    public const TRIGGER_CLI = 'CLI';

    public const TRIGGER_SCHEDULER = 'SCHEDULER';

    public const TRIGGER_ADMIN_WEB = 'ADMIN_WEB';

    public const STATUS_LABELS = [
        self::STATUS_COMPLETED => 'Selesai',
        self::STATUS_COMPLETED_EMPTY => 'Selesai tanpa WO baru',
        self::STATUS_ALREADY_DONE => 'Sudah digenerate',
        self::STATUS_REFUSED => 'Ditolak pengaman',
        self::STATUS_NOT_YET => 'Belum waktunya',
        self::STATUS_CUTOFF => 'Hari operasional berakhir',
        self::STATUS_FAILED => 'Gagal',
    ];

    protected $fillable = [
        'operational_date', 'mode', 'status', 'trigger', 'strategy', 'strategy_version',
        'app_environment', 'triggered_by_user_id', 'summary', 'held', 'message', 'started_at', 'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'operational_date' => 'date',
            'summary' => 'array',
            'held' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(RowDailyAllocation::class, 'generation_run_id');
    }

    public function triggeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by_user_id');
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }
}
