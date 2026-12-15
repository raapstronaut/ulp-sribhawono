<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Penanda WO uji: catatan memuat "UJI INTEGRASI" (tidak peka huruf) atau diawali "[DEMO]".
 * Dipakai bersama oleh readiness, evaluasi pemeliharaan, dan dashboard agar WO uji
 * tidak pernah dihitung sebagai pekerjaan atau keterlambatan operasional PLN.
 */
final class TestWorkOrder
{
    public const INTEGRATION_MARKER = 'UJI INTEGRASI';

    public const DEMO_MARKER = '[DEMO]';

    public static function isTest(?string $notes): bool
    {
        $notes = (string) $notes;

        return stripos($notes, self::INTEGRATION_MARKER) !== false || str_starts_with(ltrim($notes), self::DEMO_MARKER);
    }

    /** Batasi query ke WO nyata (bukan uji). */
    public static function excludeTests(EloquentBuilder|QueryBuilder $query, string $column = 'notes'): EloquentBuilder|QueryBuilder
    {
        return $query->where(function ($q) use ($column) {
            $q->whereNull($column)->orWhere(function ($q) use ($column) {
                $q->whereRaw('upper('.$column.') not like ?', ['%'.self::INTEGRATION_MARKER.'%'])
                    ->whereRaw('ltrim('.$column.') not like ?', [self::DEMO_MARKER.'%']);
            });
        });
    }

    /** Batasi query ke WO uji saja. */
    public static function onlyTests(EloquentBuilder|QueryBuilder $query, string $column = 'notes'): EloquentBuilder|QueryBuilder
    {
        return $query->whereNotNull($column)->where(function ($q) use ($column) {
            $q->whereRaw('upper('.$column.') like ?', ['%'.self::INTEGRATION_MARKER.'%'])
                ->orWhereRaw('ltrim('.$column.') like ?', [self::DEMO_MARKER.'%']);
        });
    }
}
