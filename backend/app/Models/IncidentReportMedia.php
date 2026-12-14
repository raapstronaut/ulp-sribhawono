<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Foto laporan gangguan (kejadian, pemulihan, koreksi). Tidak pernah ditimpa atau dihapus. */
class IncidentReportMedia extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    public const TYPE_KEJADIAN = 'KEJADIAN';

    public const TYPE_PEMULIHAN = 'PEMULIHAN';

    public const TYPE_KOREKSI = 'KOREKSI';

    public const TYPE_LABELS = [
        self::TYPE_KEJADIAN => 'Foto kejadian',
        self::TYPE_PEMULIHAN => 'Foto pemulihan',
        self::TYPE_KOREKSI => 'Foto koreksi',
    ];

    protected $fillable = [
        'incident_report_id', 'incident_report_event_id', 'photo_type', 'capture_source', 'disk', 'storage_path',
        'sha256', 'mime_type', 'size_bytes', 'uploaded_by_user_id', 'uploaded_at',
    ];

    protected function casts(): array
    {
        return ['uploaded_at' => 'datetime', 'created_at' => 'datetime', 'size_bytes' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Foto laporan gangguan tidak dapat diubah.'));
        static::deleting(fn () => throw new LogicException('Foto laporan gangguan tidak dapat dihapus.'));
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(IncidentReport::class, 'incident_report_id');
    }
}
