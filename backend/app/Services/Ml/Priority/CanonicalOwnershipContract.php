<?php

namespace App\Services\Ml\Priority;

use App\Models\WorkOrder;

/**
 * Pure ownership evidence contract. It never infers territory from a label,
 * distance, or a team name. Callers must provide an official mapping.
 */
final class CanonicalOwnershipContract
{
    public const VERIFIED = 'VERIFIED';

    public const UNVERIFIED = 'UNVERIFIED';

    public const MISMATCH = 'MISMATCH';

    public const REASON_OWNERSHIP_UNVERIFIED = 'OWNERSHIP_UNVERIFIED';

    public const REASON_OWNERSHIP_MISMATCH = 'OWNERSHIP_MISMATCH';

    public const REASON_TEAM_TYPE_MISMATCH = 'TEAM_TYPE_MISMATCH';

    /**
     * @param array<string, mixed> $snapshot
     * @return array{status: string, reason_codes: array<int, string>, evidence: array<string, mixed>}
     */
    public function resolve(array $snapshot): array
    {
        $teamType = strtoupper(trim((string) ($snapshot['team_type'] ?? '')));
        $team = is_array($snapshot['team'] ?? null) ? $snapshot['team'] : [];
        $ownership = is_array($snapshot['ownership'] ?? null) ? $snapshot['ownership'] : [];

        $evidence = [
            'posko_id' => $snapshot['posko_id'] ?? ($ownership['posko_id'] ?? null),
            'section_name' => $snapshot['section_name'] ?? ($ownership['section_name'] ?? null),
            'penyulang_id' => $snapshot['penyulang_id'] ?? ($ownership['penyulang_id'] ?? null),
            'field_team_id' => $snapshot['field_team_id'] ?? ($team['id'] ?? null),
            'target_key' => is_array($snapshot['target'] ?? null) ? ($snapshot['target']['target_key'] ?? null) : null,
            'source' => 'EXPLICIT_CANONICAL_MAPPING',
        ];

        if (! in_array($teamType, array_keys(WorkOrder::WORK_TYPES_BY_TEAM), true)
            || strtoupper((string) ($team['role'] ?? '')) !== $teamType) {
            return [
                'status' => self::MISMATCH,
                'reason_codes' => [self::REASON_TEAM_TYPE_MISMATCH],
                'evidence' => $evidence,
            ];
        }

        if ($teamType === WorkOrder::TEAM_POSKO) {
            $woPosko = (string) ($snapshot['posko_id'] ?? '');
            $teamPosko = (string) ($team['posko_id'] ?? '');
            $poskoActive = ($snapshot['posko_active'] ?? null) === true || ($snapshot['ownership']['posko_active'] ?? null) === true;

            if ($woPosko === '' || $teamPosko === '' || $woPosko !== $teamPosko || ! $poskoActive) {
                return [
                    'status' => $woPosko !== '' && $teamPosko !== '' && $woPosko !== $teamPosko
                        ? self::MISMATCH
                        : self::UNVERIFIED,
                    'reason_codes' => [$woPosko !== '' && $teamPosko !== '' && $woPosko !== $teamPosko
                        ? self::REASON_OWNERSHIP_MISMATCH
                        : self::REASON_OWNERSHIP_UNVERIFIED],
                    'evidence' => $evidence,
                ];
            }

            return ['status' => self::VERIFIED, 'reason_codes' => [], 'evidence' => $evidence];
        }

        // ROW/HARSUS require an explicit repository-backed territory result.
        $verified = ($ownership['canonical_mapping_verified'] ?? false) === true
            && ($ownership['team_scope_verified'] ?? false) === true
            && ($ownership['territory_id'] ?? null) !== null;
        if (! $verified) {
            return [
                'status' => self::UNVERIFIED,
                'reason_codes' => [self::REASON_OWNERSHIP_UNVERIFIED],
                'evidence' => $evidence,
            ];
        }

        return ['status' => self::VERIFIED, 'reason_codes' => [], 'evidence' => $evidence + [
            'territory_id' => $ownership['territory_id'],
        ]];
    }
}
