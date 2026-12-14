<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Permintaan limpahan pekerjaan lintas tim. WO sumber tidak dihapus atau dipindah.
 *
 * escalation_kind (WP-03):
 * - UTAMA: pekerjaan utama tidak dapat diselesaikan tim asal. ACC membuat child WO dan, dalam
 *   transaksi yang sama, menandai sumber SELESAI_DITERUSKAN (bukan penyelesaian fisik).
 * - INDEPENDEN: temuan tambahan yang berdiri sendiri. ACC membuat child WO yang merujuk ke temuan;
 *   status WO asal tidak berubah.
 * - NULL: limpahan legacy. Klasifikasinya tidak ditebak; yang sudah disetujui dahulu dibaca dengan
 *   perilaku lama (sumber SELESAI_DITERUSKAN), yang masih menunggu wajib diklasifikasi Admin saat ACC.
 */
class WorkEscalation extends Model
{
    use HasUuids;

    public const STATUS_MENUNGGU_ACC = 'MENUNGGU_ACC';

    public const STATUS_DISETUJUI = 'DISETUJUI';

    public const STATUS_DITOLAK = 'DITOLAK';

    public const KIND_UTAMA = 'UTAMA';

    public const KIND_INDEPENDEN = 'INDEPENDEN';

    public const KINDS = [self::KIND_UTAMA, self::KIND_INDEPENDEN];

    public const KIND_LABELS = [
        self::KIND_UTAMA => 'Limpahan pekerjaan utama',
        self::KIND_INDEPENDEN => 'Temuan tambahan independen',
    ];

    public const STATUS_LABELS = [
        self::STATUS_MENUNGGU_ACC => 'Menunggu ACC',
        self::STATUS_DISETUJUI => 'Disetujui',
        self::STATUS_DITOLAK => 'Ditolak',
    ];

    protected $fillable = [
        'source_work_order_id',
        'target_team_type',
        'target_work_type',
        'reason_code',
        'note',
        'requested_by_field_team_id',
        'requested_by_user_id',
        'status',
        'reviewed_by_user_id',
        'reviewed_at',
        'review_note',
        'child_work_order_id',
        'client_request_id',
        'escalation_kind',
        'latitude',
        'longitude',
        'asset_label',
    ];

    protected function casts(): array
    {
        return [
            'reviewed_at' => 'datetime',
        ];
    }

    public function sourceWorkOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class, 'source_work_order_id');
    }

    public function childWorkOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class, 'child_work_order_id');
    }

    public function requestedByTeam(): BelongsTo
    {
        return $this->belongsTo(FieldTeam::class, 'requested_by_field_team_id');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }

    public function kindLabel(): string
    {
        return $this->escalation_kind === null
            ? 'Legacy (belum diklasifikasi)'
            : (self::KIND_LABELS[$this->escalation_kind] ?? $this->escalation_kind);
    }

    public function isIndependent(): bool
    {
        return $this->escalation_kind === self::KIND_INDEPENDEN;
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }
}
