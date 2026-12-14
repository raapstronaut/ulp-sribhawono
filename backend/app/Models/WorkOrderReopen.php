<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Peristiwa buka kembali WO selesai (WP-04). Menyimpan riwayat penyelesaian siklus sebelumnya
 * dan jadwal siklus baru pilihan Admin. `work_cycle` = siklus yang dibuka (siklus awal = 1).
 */
class WorkOrderReopen extends Model
{
    use HasUuids;

    protected $fillable = [
        'work_order_id',
        'work_cycle',
        'previous_status',
        'previous_started_at',
        'previous_completed_at',
        'previous_work_date',
        'previous_shift_code',
        'previous_due_at',
        'previous_installed_quantity',
        'work_date',
        'shift_code',
        'scheduled_start_at',
        'due_at',
        'reason',
        'reopened_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'work_cycle' => 'integer',
            'previous_started_at' => 'datetime',
            'previous_completed_at' => 'datetime',
            'previous_work_date' => 'date',
            'previous_due_at' => 'datetime',
            'previous_installed_quantity' => 'integer',
            'work_date' => 'date',
            'scheduled_start_at' => 'datetime',
            'due_at' => 'datetime',
        ];
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function reopenedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reopened_by_user_id');
    }
}
