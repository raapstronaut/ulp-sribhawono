<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class VegetationGrowthReference extends Model
{
    protected $fillable = [
        'tree_name_raw',
        'growth_cm_per_day_raw',
        'status_raw',
        'source_row_number',
        'imported_at',
        'is_verified',
    ];

    protected function casts(): array
    {
        return [
            'source_row_number' => 'integer',
            'imported_at' => 'datetime',
            'is_verified' => 'boolean',
        ];
    }
}