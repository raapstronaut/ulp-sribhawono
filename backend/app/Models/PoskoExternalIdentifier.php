<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PoskoExternalIdentifier extends Model
{
    protected $fillable = [
        'posko_id',
        'source_system',
        'external_code',
        'external_name',
        'normalized_name',
        'status_raw',
        'source_row_number',
    ];

    protected function casts(): array
    {
        return ['source_row_number' => 'integer'];
    }

    public function posko(): BelongsTo
    {
        return $this->belongsTo(Posko::class);
    }
}
