<?php

namespace App\Services\Topology;

use App\Models\Penyulang;
use App\Models\Posko;
use App\Services\Apkuk\SectionPoskoMap;

final class SectionReferenceStatus
{
    public const DEFERRED = 'DEFERRED_MASTER_MISSING';

    public const VERIFIED = 'VERIFIED';

    public const HELD = 'HELD';

    public const CONFLICT = 'CONFLICT';

    public static function classify(SectionPoskoMap $map): string
    {
        if (! Posko::query()->where('is_active', true)->exists()
            || ! Penyulang::query()->where('is_active', true)->exists()) {
            return self::DEFERRED;
        }

        $entries = $map->entries();
        $held = array_values(array_filter($entries, fn (array $entry) => $entry['posko'] === null));
        $conflictReasons = [
            SectionPoskoMap::REASON_SECTION_PENYULANG_LAIN,
            SectionPoskoMap::REASON_SECTION_MULTI_PENYULANG,
            SectionPoskoMap::REASON_POSKO_AMBIGU,
        ];
        if (collect($held)->contains(fn (array $entry) => in_array($entry['reason'], $conflictReasons, true))) {
            return self::CONFLICT;
        }

        return $held !== [] || $entries === [] ? self::HELD : self::VERIFIED;
    }
}
