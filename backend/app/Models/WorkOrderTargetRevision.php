<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Riwayat penggantian target WO (WP-04). Append-only: snapshot target lama dan baru, alasan,
 * Admin, dan waktu. `revision` = nomor revisi target yang berlaku setelah penggantian.
 */
class WorkOrderTargetRevision extends Model
{
    use HasUuids;

    public const KIND_APKUK = 'APKUK';

    public const KIND_LOCATION = 'LOCATION';

    protected $fillable = [
        'work_order_id',
        'revision',
        'target_kind',
        'previous_target',
        'new_target',
        'reason',
        'changed_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'revision' => 'integer',
            'previous_target' => 'array',
            'new_target' => 'array',
        ];
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by_user_id');
    }

    /** Label singkat target dari snapshot (no tiang APKUK atau label lokasi). */
    public static function labelOf(?array $target): string
    {
        if ($target === null) {
            return '-';
        }

        return (string) ($target['no_tiang'] ?? $target['label'] ?? $target['target_key'] ?? '-');
    }
}
