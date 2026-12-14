<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Aset jaringan yang dicatat TL Teknik (registri internal). Hanya atribut identitas yang sudah ada
 * di domain (jenis, kode, nama, penyulang, koordinat); tidak ada atribut teknis (kVA, merk,
 * tahun, kondisi) yang dikarang. Data sinkronisasi (`keypoints`, `asset_source_rows`) tidak diubah:
 * bila kode yang sama ada di sana, provenance dicatat sebagai SPS_REF beserta referensinya.
 */
class NetworkAsset extends Model
{
    use HasUuids;

    public const ORIGIN_INTERNAL = 'INTERNAL';

    public const ORIGIN_SPS_REF = 'SPS_REF';

    /** Jenis aset yang sudah didukung domain existing (ASSET_RAW + KEYPOINT). */
    public const TYPES = [
        'TIANG_TM' => 'Tiang TM',
        'GARDU' => 'Gardu',
        'RECLOSER' => 'Recloser (keypoint)',
        'LBSM' => 'LBSM (keypoint)',
        'FCO' => 'FCO (keypoint)',
    ];

    public const KEYPOINT_TYPES = ['RECLOSER', 'LBSM', 'FCO'];

    protected $fillable = ['asset_type', 'asset_code', 'penyulang_id', 'name', 'latitude', 'longitude', 'origin', 'source_table', 'source_ref', 'reference', 'note', 'is_active', 'created_by_user_id'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'latitude' => 'decimal:7', 'longitude' => 'decimal:7'];
    }

    public function penyulang(): BelongsTo
    {
        return $this->belongsTo(Penyulang::class);
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->asset_type] ?? $this->asset_type;
    }

    /**
     * Kunci target WO. Aset yang merujuk keypoint sinkronisasi memakai kunci keypoint yang sama
     * sehingga guard WO aktif berlaku lintas sumber; selainnya kunci berbasis jenis + kode.
     */
    public function targetKey(): string
    {
        return $this->source_table === 'keypoints' && filled($this->source_ref)
            ? 'KEYPOINT:'.$this->source_ref
            : 'ASET:'.$this->asset_type.':'.$this->asset_code;
    }

    public function hasCoordinates(): bool
    {
        return $this->latitude !== null && $this->longitude !== null;
    }
}
