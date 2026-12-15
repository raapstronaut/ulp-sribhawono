<?php

namespace App\Models;

use App\Enums\WorkOrderStatus;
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

    public const REALIZATION_LABELS = [
        'MENUNGGU_PENUGASAN' => 'Menunggu penugasan',
        'DALAM_PENGERJAAN' => 'WO berjalan',
        'MENUNGGU_VERIFIKASI' => 'Menunggu verifikasi TL',
        'TEREALISASI' => 'Terealisasi',
        'TEREALISASI_SEBAGIAN' => 'Terealisasi sebagian',
        'DILIMPAHKAN' => 'WO dilimpahkan (belum terpasang)',
        'WO_DIBATALKAN' => 'WO dibatalkan (belum terpasang)',
        'DIBATALKAN' => 'Kebutuhan dibatalkan TL',
    ];

    /**
     * Realisasi diturunkan langsung dari WO tindak lanjut dan targetnya (installed/remaining), bukan
     * disalin, sehingga koreksi laporan, reopen, dan pembatalan WO langsung tercermin tanpa hitung ganda.
     * Kebutuhan yang WO-nya selesai/dibatalkan TIDAK kembali ke kolam; sisa kebutuhan dicatat TL sebagai
     * kebutuhan baru (WO aktif pada tiang yang sama tetap dicegah).
     *
     * @return array{state: string, label: string, installed: ?int, remaining: ?int, work_order_code: ?string}
     */
    public function realization(): array
    {
        $wo = $this->status === self::STATUS_DIBATALKAN ? null : $this->followUpWorkOrder;
        $target = $wo?->apkukTarget;
        $installed = $target?->installed_quantity;
        $remaining = $target?->remaining_quantity;
        $state = match (true) {
            $this->status === self::STATUS_DIBATALKAN => 'DIBATALKAN',
            $wo === null => 'MENUNGGU_PENUGASAN',
            $wo->status === WorkOrderStatus::Selesai => ($remaining ?? 0) > 0 ? 'TEREALISASI_SEBAGIAN' : 'TEREALISASI',
            $wo->status === WorkOrderStatus::SelesaiDiteruskan => 'DILIMPAHKAN',
            $wo->status === WorkOrderStatus::Dibatalkan => 'WO_DIBATALKAN',
            $wo->status === WorkOrderStatus::MenungguVerifikasi => 'MENUNGGU_VERIFIKASI',
            default => 'DALAM_PENGERJAAN',
        };

        return ['state' => $state, 'label' => self::REALIZATION_LABELS[$state], 'installed' => $installed, 'remaining' => $remaining, 'work_order_code' => $wo?->code];
    }
}
