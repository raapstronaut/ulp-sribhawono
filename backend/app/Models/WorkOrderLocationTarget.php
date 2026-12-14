<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Snapshot lokasi target WO HARSUS/ROW/limpahan. Data sumber dapat berubah setelah
 * sinkronisasi; target WO tetap seperti saat WO dibuat.
 */
class WorkOrderLocationTarget extends Model
{
    use HasUuids;

    public const TYPE_KEYPOINT = 'KEYPOINT';

    public const TYPE_VEGETASI = 'VEGETASI';

    public const TYPE_WORK_ORDER = 'WORK_ORDER';

    public const TYPE_INSPEKSI = 'INSPEKSI';

    public const TYPE_PASILA = 'PASILA';

    /** Titik yang dilaporkan petugas untuk P0 lapangan, temuan lapangan, atau temuan independen. */
    public const TYPE_TEMUAN_LAPANGAN = 'TEMUAN_LAPANGAN';

    /** Aset jaringan dari registri internal TL (network_assets). */
    public const TYPE_ASET_INTERNAL = 'ASET_INTERNAL';

    public const TYPE_LABELS = [
        self::TYPE_KEYPOINT => 'Aset jaringan (keypoint)',
        self::TYPE_VEGETASI => 'Pohon (ID POHON, VEGETASI_RAW)',
        self::TYPE_WORK_ORDER => 'Lokasi WO asal (limpahan)',
        self::TYPE_INSPEKSI => 'Lokasi temuan inspeksi',
        self::TYPE_PASILA => 'Lokasi temuan PASILA',
        self::TYPE_TEMUAN_LAPANGAN => 'Titik temuan lapangan POSKO',
        self::TYPE_ASET_INTERNAL => 'Aset jaringan (registri internal TL)',
    ];

    protected $fillable = [
        'work_order_id',
        'target_type',
        'source_ref',
        'target_key',
        'active_target_key',
        'label',
        'asset_type',
        'penyulang_source',
        'section_source',
        'latitude',
        'longitude',
        'snapshot',
    ];

    protected function casts(): array
    {
        return [
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'snapshot' => 'array',
        ];
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function typeLabel(): string
    {
        return self::TYPE_LABELS[$this->target_type] ?? $this->target_type;
    }

    /**
     * Referensi sumber untuk tampilan. Target pohon memakai ID POHON; target pohon lama yang
     * belum dimigrasikan (kunci `VEGETASI:{id baris staging}`) ditandai apa adanya.
     */
    public function sourceRefLabel(): string
    {
        if ($this->target_type === self::TYPE_VEGETASI) {
            return str_starts_with((string) $this->target_key, 'POHON:')
                ? 'ID POHON '.$this->source_ref
                : 'Baris staging vegetasi #'.$this->source_ref.' (format lama)';
        }

        return $this->target_type.' #'.$this->source_ref;
    }
}
