<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Klaim kuota ROW harian per tim (unik tanggal operasional + tim). Dibekukan sekali: eksekusi
 * ulang, terlambat, atau paralel tidak menambah WO SYSTEM di atas kuota.
 */
class RowDailyAllocation extends Model
{
    protected $fillable = [
        'operational_date', 'field_team_id', 'generation_run_id', 'target_count', 'system_existing_count',
        'manual_count', 'generated_count', 'shortfall_count', 'created_work_order_ids', 'generated_at',
    ];

    protected function casts(): array
    {
        return [
            'operational_date' => 'date',
            'created_work_order_ids' => 'array',
            'generated_at' => 'datetime',
        ];
    }

    public function fieldTeam(): BelongsTo
    {
        return $this->belongsTo(FieldTeam::class);
    }

    public function generationRun(): BelongsTo
    {
        return $this->belongsTo(RowGenerationRun::class, 'generation_run_id');
    }
}
