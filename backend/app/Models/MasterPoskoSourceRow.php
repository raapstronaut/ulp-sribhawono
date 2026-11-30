<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MasterPoskoSourceRow extends Model
{
    protected $fillable = [
        'posko_id_raw',
        'posko_raw',
        'status_raw',
        'source_row_number',
        'imported_at',
    ];

    protected function casts(): array
    {
        return [
            'source_row_number' => 'integer',
            'imported_at' => 'datetime',
        ];
    }
}
