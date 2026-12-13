<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Append-only explanation of why an APKUK shift slot is used or outside the routine quota. */
class ApkukQuotaLedgerEntry extends Model
{
    public const GENERATOR = 'GENERATOR';

    public const RESCHEDULE = 'RESCHEDULE';

    public const MANUAL = 'MANUAL';

    public const P0 = 'P0';

    public const REOPEN = 'REOPEN';

    public const TARGET_REPLACEMENT = 'TARGET_REPLACEMENT';

    protected $fillable = [
        'work_order_id',
        'reschedule_id',
        'posko_id',
        'operational_date',
        'shift_code',
        'allocation_type',
        'quantity',
        'counts_toward_routine',
        'event_key',
        'metadata',
        'allocated_at',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'counts_toward_routine' => 'boolean',
            'metadata' => 'array',
            'operational_date' => 'date',
            'allocated_at' => 'datetime',
        ];
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function reschedule(): BelongsTo
    {
        return $this->belongsTo(WorkOrderReschedule::class);
    }

    public function posko(): BelongsTo
    {
        return $this->belongsTo(Posko::class);
    }
}
