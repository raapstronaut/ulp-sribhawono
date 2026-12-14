<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Kebutuhan APKUK yang dicatat langsung oleh TL Teknik tanpa SPS. Bukan baris `apkuks`
 * (tidak ada baris SPS fiktif). Masuk kolam kandidat POSKO bersama temuan INSPEKSI tervalidasi.
 */
class ApkukInternalNeed extends Model
{
    use HasUuids;

    public const STATUS_TERBUKA = 'TERBUKA';

    public const STATUS_DITUGASKAN = 'DITUGASKAN';

    public const STATUS_DIBATALKAN = 'DIBATALKAN';

    public const STATUS_LABELS = [
        self::STATUS_TERBUKA => 'Terbuka (menunggu penugasan)',
        self::STATUS_DITUGASKAN => 'Sudah menjadi WO',
        self::STATUS_DIBATALKAN => 'Dibatalkan TL',
    ];

    protected $fillable = ['penyulang_id', 'no_tiang', 'network_asset_id', 'quantity', 'reason', 'reference', 'section_name', 'latitude', 'longitude', 'status', 'follow_up_work_order_id', 'superseded_legacy', 'cancel_reason', 'created_by_user_id'];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'latitude' => 'decimal:7', 'longitude' => 'decimal:7', 'superseded_legacy' => 'array'];
    }

    public function penyulang(): BelongsTo
    {
        return $this->belongsTo(Penyulang::class);
    }

    public function networkAsset(): BelongsTo
    {
        return $this->belongsTo(NetworkAsset::class);
    }

    public function followUpWorkOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class, 'follow_up_work_order_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
