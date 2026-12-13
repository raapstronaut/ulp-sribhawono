<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Reschedule dari petugas: pengajuan yang valid langsung efektif pada WP-02. Status MENUNGGU_ACC
 * tetap dibaca untuk histori legacy dan masih dapat diputuskan Admin.
 */
class WorkOrderReschedule extends Model
{
    use HasUuids;

    public const STATUS_MENUNGGU_ACC = 'MENUNGGU_ACC';
    public const STATUS_DISETUJUI = 'DISETUJUI';

    /** Status baru: jadwal tujuan efektif sejak request petugas berhasil disimpan. */
    public const STATUS_EFEKTIF = 'EFEKTIF';
    public const STATUS_DITOLAK = 'DITOLAK';

    protected $fillable = [
        'work_order_id',
        'requested_by_field_team_id',
        'requested_by_user_id',
        'reason_code',
        'note',
        'from_work_date',
        'from_shift_code',
        'proposed_work_date',
        'proposed_shift_code',
        'status',
        'reviewed_by_user_id',
        'reviewed_at',
        'review_note',
        'client_request_id',
    ];

    protected function casts(): array
    {
        return [
            'from_work_date' => 'date',
            'proposed_work_date' => 'date',
            'reviewed_at' => 'datetime',
        ];
    }

    /** @return array<int, string> */
    public static function effectiveStatuses(): array
    {
        return [self::STATUS_EFEKTIF, self::STATUS_DISETUJUI];
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_EFEKTIF => 'Efektif langsung',
            self::STATUS_DISETUJUI => 'Disetujui (legacy)',
            self::STATUS_MENUNGGU_ACC => 'Menunggu review legacy',
            self::STATUS_DITOLAK => 'Ditolak',
            default => $this->status,
        };
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function requestedByTeam(): BelongsTo
    {
        return $this->belongsTo(FieldTeam::class, 'requested_by_field_team_id');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }
}
