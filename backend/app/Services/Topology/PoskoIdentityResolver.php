<?php

namespace App\Services\Topology;

use App\Models\Posko;
use App\Models\PoskoExternalIdentifier;
use App\Support\PoskoIdentity;
use Illuminate\Support\Facades\Schema;

final class PoskoIdentityResolver
{
    /** @return array<string, Posko> */
    public function index(bool $activeOnly = true): array
    {
        $query = Posko::query();
        if ($activeOnly) {
            $query->where('is_active', true);
        }

        $index = [];
        $ambiguous = [];
        $add = function (string $token, Posko $posko) use (&$index, &$ambiguous): void {
            $key = PoskoIdentity::canonicalToken($token);
            if ($key === '' || isset($ambiguous[$key])) {
                return;
            }
            if (isset($index[$key]) && $index[$key]->getKey() !== $posko->getKey()) {
                unset($index[$key]);
                $ambiguous[$key] = true;

                return;
            }
            $index[$key] = $posko;
        };

        $poskos = $query->get();
        foreach ($poskos as $posko) {
            $add($posko->kode_posko, $posko);
            $add($posko->nama_posko, $posko);

            foreach (PoskoIdentity::DEFINITIONS as $definition) {
                if (PoskoIdentity::canonicalToken($definition['legacy_code']) === PoskoIdentity::canonicalToken($posko->kode_posko)) {
                    $add($definition['sps_name'], $posko);
                }
            }
        }

        if (Schema::hasTable('posko_external_identifiers')) {
            $byId = $poskos->keyBy(fn (Posko $posko) => (string) $posko->getKey());
            PoskoExternalIdentifier::query()
                ->where('source_system', PoskoIdentity::SOURCE_SYSTEM)
                ->get()
                ->each(function (PoskoExternalIdentifier $external) use ($byId, $add): void {
                    $posko = $byId->get((string) $external->posko_id);
                    $definition = PoskoIdentity::DEFINITIONS[$external->external_code] ?? null;
                    $verified = $posko !== null
                        && $definition !== null
                        && PoskoIdentity::normalize($posko->kode_posko) === $definition['legacy_code']
                        && PoskoIdentity::normalize($external->external_name) === $definition['sps_name'];
                    if ($verified) {
                        $add($external->external_code, $posko);
                        $add($external->external_name, $posko);
                    }
                });
        }

        return $index;
    }

    public function resolve(?string $value, bool $activeOnly = true): ?Posko
    {
        return $this->index($activeOnly)[PoskoIdentity::canonicalToken($value)] ?? null;
    }
}
