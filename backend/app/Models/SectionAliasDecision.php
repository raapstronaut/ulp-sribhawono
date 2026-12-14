<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Keputusan eksplisit TL atas alias Section (append-only). Keputusan terakhir per alias berlaku. */
class SectionAliasDecision extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    public const APPROVED = 'APPROVED';

    public const REJECTED = 'REJECTED';

    public const REVOKED = 'REVOKED';

    public const LABELS = [
        self::APPROVED => 'Disetujui TL',
        self::REJECTED => 'Ditolak TL',
        self::REVOKED => 'Keputusan dicabut',
    ];

    protected $fillable = ['penyulang', 'alias', 'canonical', 'decision', 'reference', 'note', 'impact', 'decided_by_user_id'];

    protected function casts(): array
    {
        return ['impact' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Keputusan alias bersifat append-only.'));
        static::deleting(fn () => throw new LogicException('Keputusan alias bersifat append-only.'));
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }
}
