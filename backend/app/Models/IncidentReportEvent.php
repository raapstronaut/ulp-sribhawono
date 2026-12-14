<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * Riwayat laporan gangguan (append-only): pembuatan, pembaruan pemulihan, permintaan koreksi,
 * koreksi, validasi, tautan riwayat SPS, dan tautan WO tindak lanjut. Isi sebelum/sesudah disimpan.
 */
class IncidentReportEvent extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    public const TYPE_CREATED = 'CREATED';

    public const TYPE_RECOVERY = 'RECOVERY_UPDATED';

    public const TYPE_CORRECTION_REQUESTED = 'CORRECTION_REQUESTED';

    public const TYPE_CORRECTED = 'CORRECTED';

    public const TYPE_APPROVED = 'APPROVED';

    public const TYPE_REJECTED = 'REJECTED';

    public const TYPE_LEGACY_LINKED = 'LEGACY_LINKED';

    public const TYPE_FOLLOW_UP_LINKED = 'FOLLOW_UP_LINKED';

    public const TYPE_LABELS = [
        self::TYPE_CREATED => 'Laporan diterima',
        self::TYPE_RECOVERY => 'Pembaruan pemulihan',
        self::TYPE_CORRECTION_REQUESTED => 'TL minta koreksi',
        self::TYPE_CORRECTED => 'Dikoreksi',
        self::TYPE_APPROVED => 'Divalidasi TL',
        self::TYPE_REJECTED => 'Ditolak TL',
        self::TYPE_LEGACY_LINKED => 'Ditautkan ke riwayat SPS',
        self::TYPE_FOLLOW_UP_LINKED => 'WO tindak lanjut ditautkan',
    ];

    protected $fillable = ['incident_report_id', 'event_type', 'actor_user_id', 'actor_team_id', 'note', 'before', 'after', 'client_request_id'];

    protected function casts(): array
    {
        return ['before' => 'array', 'after' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Riwayat laporan gangguan bersifat append-only.'));
        static::deleting(fn () => throw new LogicException('Riwayat laporan gangguan bersifat append-only.'));
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(IncidentReport::class, 'incident_report_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    public function media(): HasMany
    {
        return $this->hasMany(IncidentReportMedia::class);
    }

    public function label(): string
    {
        return self::TYPE_LABELS[$this->event_type] ?? $this->event_type;
    }
}
