<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class VegetationDistanceReference extends Model
{
    protected $fillable = [
        'upper_distance_m_raw',
        'lower_distance_m_raw',
        'category_raw',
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