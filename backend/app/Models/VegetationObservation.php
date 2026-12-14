<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Observasi vegetasi internal per ID POHON (WP-05), append-only: tidak pernah diubah atau dihapus.
 *
 * Mencatat kondisi aktual (catatan, jarak ukur mentah + satuan eksplisit, tindakan dari jenis WO),
 * BUKAN penilaian risiko menurut standar PLN. Data SPS mentah tidak disentuh; kondisi sebelumnya
 * disalin apa adanya ke previous_snapshot tanpa interpretasi satuan/DT8/ambang.
 */
class VegetationObservation extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    public const SOURCE_INSPEKSI = 'INSPEKSI';

    public const SOURCE_ROW_REPORT = 'ROW_LAPORAN';

    public const SOURCE_LABELS = [
        self::SOURCE_INSPEKSI => 'Temuan INSPEKSI',
        self::SOURCE_ROW_REPORT => 'Laporan pekerjaan ROW',
    ];

    public const UNIT_METER = 'M';

    public const UNIT_CENTIMETER = 'CM';

    public const UNITS = [self::UNIT_METER, self::UNIT_CENTIMETER];

    protected $fillable = [
        'id_pohon', 'source', 'work_order_id', 'work_order_report_id', 'inspection_id', 'inspection_finding_id',
        'field_team_id', 'recorded_by_user_id', 'observed_at', 'action_type', 'condition_note',
        'distance_raw', 'distance_value', 'distance_unit', 'latitude', 'longitude',
        'previous_observation_id', 'previous_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'observed_at' => 'datetime',
            'distance_value' => 'decimal:3',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'previous_snapshot' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Observasi vegetasi bersifat append-only.'));
        static::deleting(fn () => throw new LogicException('Observasi vegetasi bersifat append-only.'));
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(WorkOrderReport::class, 'work_order_report_id');
    }

    public function inspection(): BelongsTo
    {
        return $this->belongsTo(Inspection::class);
    }

    public function finding(): BelongsTo
    {
        return $this->belongsTo(InspectionFinding::class, 'inspection_finding_id');
    }

    public function fieldTeam(): BelongsTo
    {
        return $this->belongsTo(FieldTeam::class);
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }

    public function previous(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_observation_id');
    }

    public function sourceLabel(): string
    {
        return self::SOURCE_LABELS[$this->source] ?? $this->source;
    }

    /** Teks jarak apa adanya beserta satuan yang dikirim petugas; tanpa konversi. */
    public function distanceLabel(): ?string
    {
        return $this->distance_value === null ? null : rtrim(rtrim((string) $this->distance_value, '0'), '.').' '.mb_strtolower($this->distance_unit === self::UNIT_CENTIMETER ? 'cm' : 'm');
    }
}
