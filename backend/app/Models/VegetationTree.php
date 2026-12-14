<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Identitas pohon internal (WP-07): ID POHON stabil yang dikelola TL. Kondisi tetap dicatat sebagai
 * observasi append-only (WP-05); data SPS mentah tidak diubah. Tidak ada jarak aman, DT8, atau
 * klasifikasi risiko yang disimpan di sini.
 */
class VegetationTree extends Model
{
    use HasUuids;

    public const ORIGIN_INTERNAL = 'INTERNAL';

    public const ORIGIN_SPS_REF = 'SPS_REF';

    protected $fillable = ['id_pohon', 'penyulang_id', 'label', 'no_tiang_terdekat', 'latitude', 'longitude', 'origin', 'is_active', 'note', 'created_by_user_id'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'latitude' => 'decimal:7', 'longitude' => 'decimal:7'];
    }

    public function penyulang(): BelongsTo
    {
        return $this->belongsTo(Penyulang::class);
    }
}
