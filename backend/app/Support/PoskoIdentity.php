<?php

namespace App\Support;

final class PoskoIdentity
{
    public const SOURCE_SYSTEM = 'MASTER_DATA';

    /**
     * Kode SPS adalah identitas eksternal. legacy_code/legacy_name tidak boleh diganti olehnya.
     *
     * @var array<string, array{sps_name: string, legacy_code: string, legacy_name: string}>
     */
    public const DEFINITIONS = [
        'PSK001' => ['sps_name' => 'SRIBAWONO', 'legacy_code' => 'SRIBHAWONO', 'legacy_name' => 'SRIBHAWONO'],
        'PSK002' => ['sps_name' => 'PUGUNG', 'legacy_code' => 'PUGUNG', 'legacy_name' => 'PUGUNG'],
        'PSK003' => ['sps_name' => 'JABUNG', 'legacy_code' => 'JABUNG', 'legacy_name' => 'JABUNG'],
        'PSK004' => ['sps_name' => 'PASIR SAKTI', 'legacy_code' => 'PASIR SAKTI', 'legacy_name' => 'PASIR SAKTI'],
        'PSK005' => ['sps_name' => 'WAY JEPARA', 'legacy_code' => 'WAY JEPARA', 'legacy_name' => 'WAY JEPARA'],
        'PSK006' => ['sps_name' => 'TRIDATU', 'legacy_code' => 'TRIDATU', 'legacy_name' => 'TRIDATU'],
    ];

    public static function normalize(?string $value): string
    {
        return mb_strtoupper(trim((string) preg_replace('/\s+/u', ' ', (string) $value)));
    }

    public static function canonicalToken(?string $value): string
    {
        $token = self::normalize($value);

        return $token === 'SRIBAWONO' ? 'SRIBHAWONO' : $token;
    }

    /** @return array<string, string> */
    public static function officialPoskos(): array
    {
        $result = [];
        foreach (self::DEFINITIONS as $definition) {
            $result[$definition['legacy_code']] = $definition['legacy_name'];
        }

        return $result;
    }
}
