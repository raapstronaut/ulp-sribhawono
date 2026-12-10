<?php

namespace App\Services\Personnel;

use App\Models\User;

/**
 * Pure canonical matching of SPS personnel records against the operational
 * master. Identity is the exact trimmed source identity vs
 * field_personnel.personnel_code (leading zeros kept, no numeric cast).
 * Names are never used to merge two people: a name-only hit is AMBIGUOUS.
 *
 * Output is advisory only. It proposes no account, password, role, access,
 * team assignment, deactivation or deletion; every change needs an Admin.
 */
final class PersonnelMatchingEngine
{
    public const MATCHED = 'MATCHED';

    public const NEW_CANDIDATE = 'NEW_CANDIDATE';

    public const AMBIGUOUS = 'AMBIGUOUS';

    public const CONFLICT = 'CONFLICT';

    public const INACTIVE = 'INACTIVE';

    public const INVALID = 'INVALID';

    public const STATUSES = [self::MATCHED, self::NEW_CANDIDATE, self::AMBIGUOUS, self::CONFLICT, self::INACTIVE, self::INVALID];

    /** Status precedence: the most severe issue wins. */
    private const SEVERITY = [self::INVALID => 5, self::CONFLICT => 4, self::AMBIGUOUS => 3, self::INACTIVE => 2];

    /** FieldTeam role codes (migration: POSKO | HARSUS | INSPEKSI | ROW); ADMIN is never a field role. */
    public const FIELD_ROLES = [User::ROLE_POSKO, User::ROLE_HARSUS, User::ROLE_INSPEKSI, User::ROLE_ROW];

    public const IDENTITY_MAX_LENGTH = 255; // field_personnel.personnel_code

    /** @var array<string, string> issue => status it forces */
    public const ISSUES = [
        'IDENTITY_MISSING' => self::INVALID,
        'IDENTITY_TOO_LONG' => self::INVALID,
        'IDENTITY_FORMAT_SUSPECT' => self::INVALID,
        'NAME_MISSING' => self::INVALID,
        'SOURCE_DUPLICATE_CONFLICT' => self::CONFLICT,
        'ROLE_TEAM_CONFLICT' => self::CONFLICT,
        'TEAM_POSKO_CONFLICT' => self::CONFLICT,
        'NAME_MISMATCH' => self::CONFLICT,
        'TEAM_MISMATCH' => self::CONFLICT,
        'EXISTING_INACTIVE' => self::CONFLICT,
        'ROLE_UNRECOGNIZED' => self::AMBIGUOUS,
        'TEAM_UNRESOLVED' => self::AMBIGUOUS,
        'TEAM_AMBIGUOUS' => self::AMBIGUOUS,
        'TEAM_INACTIVE' => self::AMBIGUOUS,
        'TEAM_REQUIRED_FOR_NEW' => self::AMBIGUOUS,
        'POSKO_UNRESOLVED' => self::AMBIGUOUS,
        'POSKO_AMBIGUOUS' => self::AMBIGUOUS,
        'STATUS_UNRECOGNIZED' => self::AMBIGUOUS,
        'CODE_CASE_VARIANT' => self::AMBIGUOUS,
        'NAME_ONLY_MATCH' => self::AMBIGUOUS,
        'SOURCE_INACTIVE' => self::INACTIVE,
    ];

    /**
     * @param  array<int, array<string, mixed>>  $records  canonical raw records from SpsPersonnelRowParser
     * @return array<string, mixed>
     */
    public function match(array $records, PersonnelDirectory $directory, SpsPersonnelSourceContract $contract): array
    {
        $idx = $this->index($directory);
        $items = [];
        $groups = [];
        foreach ($records as $record) {
            $identity = is_string($record['identity'] ?? null) ? trim($record['identity']) : '';
            $issues = [];
            if ($identity === '') {
                $issues[] = 'IDENTITY_MISSING';
            } elseif (mb_strlen($identity) > self::IDENTITY_MAX_LENGTH) {
                $issues[] = 'IDENTITY_TOO_LONG';
            } elseif (preg_match('/^\d+\.0+$|e[+-]?\d+$/i', $identity)) {
                $issues[] = 'IDENTITY_FORMAT_SUSPECT'; // spreadsheet coercion may have dropped leading zeros
            }
            if (self::name($record['name'] ?? null) === '') {
                $issues[] = 'NAME_MISSING';
            }
            if ($issues !== []) {
                $items[] = $this->item($record, $identity, $issues, [], null, null, null, false);

                continue;
            }
            $groups[$identity][] = $record;
        }

        $sourceNames = [];
        foreach ($groups as $identity => $rows) {
            $sourceNames[self::name($rows[0]['name'])][(string) $identity] = true;
        }

        uksort($groups, fn ($a, $b): int => strcmp((string) $a, (string) $b));
        $seenCodes = [];
        foreach ($groups as $identity => $rows) {
            $identity = (string) $identity;
            $seenCodes[$identity] = true;
            $items[] = $this->matchIdentity($identity, $rows, $idx, $contract, count($sourceNames[self::name($rows[0]['name'])]) > 1);
        }

        $notInSource = array_values(array_filter($directory->personnel, fn (array $p) => trim((string) ($p['personnel_code'] ?? '')) !== ''
            && ! isset($seenCodes[trim((string) $p['personnel_code'])])));

        return [
            'items' => $items,
            'not_in_source' => $notInSource,
            'existing_without_code' => count(array_filter($directory->personnel, fn (array $p) => trim((string) ($p['personnel_code'] ?? '')) === '')),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $idx
     * @return array<string, mixed>
     */
    private function matchIdentity(string $identity, array $rows, array $idx, SpsPersonnelSourceContract $contract, bool $sharedName): array
    {
        $issues = [];
        $info = $sharedName ? ['SAME_NAME_OTHER_IDENTITY_NOT_MERGED'] : [];
        $record = $rows[0];
        if (count($rows) > 1) {
            $variants = array_unique(array_map(fn (array $r): string => json_encode([
                self::name($r['name'] ?? null), self::key($r['role'] ?? null), self::key($r['team'] ?? null),
                self::key($r['posko'] ?? null), self::key($r['status'] ?? null),
            ]), $rows));
            if (count($variants) > 1) {
                $issues[] = 'SOURCE_DUPLICATE_CONFLICT';
            } else {
                $info[] = 'SOURCE_DUPLICATE_CONSISTENT';
            }
        }

        $role = self::key($record['role'] ?? null);
        if ($role !== '' && ! in_array($role, self::FIELD_ROLES, true)) {
            $issues[] = 'ROLE_UNRECOGNIZED';
            $role = '';
        }

        $team = null;
        $teamKey = self::key($record['team'] ?? null);
        if ($teamKey !== '') {
            $hits = $idx['teams_by_code'][$teamKey] ?? ($idx['teams_by_name'][$teamKey] ?? []);
            if (count($hits) > 1) {
                $issues[] = 'TEAM_AMBIGUOUS';
            } elseif ($hits === []) {
                $issues[] = 'TEAM_UNRESOLVED';
            } else {
                $team = $hits[0];
                if (! (bool) $team['is_active']) {
                    $issues[] = 'TEAM_INACTIVE';
                }
            }
        }

        $posko = null;
        $poskoKey = self::key($record['posko'] ?? null);
        if ($poskoKey !== '') {
            $hits = $idx['poskos'][$poskoKey] ?? [];
            if (count($hits) > 1) {
                $issues[] = 'POSKO_AMBIGUOUS';
            } elseif ($hits === []) {
                $issues[] = 'POSKO_UNRESOLVED';
            } else {
                $posko = $hits[0];
            }
        }

        if ($team !== null && $role !== '' && self::key($team['role']) !== $role) {
            $issues[] = 'ROLE_TEAM_CONFLICT';
        }
        if ($team !== null && $posko !== null && (string) $team['posko_id'] !== (string) $posko['id']) {
            $issues[] = 'TEAM_POSKO_CONFLICT';
        }

        $sourceActive = null;
        $statusRaw = $record['status'] ?? null;
        if (is_string($statusRaw) && trim($statusRaw) !== '') {
            if (! $contract->hasStatusVocabulary()) {
                $info[] = 'STATUS_VOCABULARY_UNVERIFIED';
            } else {
                $sourceActive = $contract->statusOf($statusRaw);
                if ($sourceActive === null) {
                    $issues[] = 'STATUS_UNRECOGNIZED';
                } elseif ($sourceActive === false) {
                    $issues[] = 'SOURCE_INACTIVE';
                }
            }
        }

        $existing = $idx['by_code'][$identity] ?? null;
        if ($existing !== null) {
            if (self::name($existing['name']) !== self::name($record['name'])) {
                $issues[] = 'NAME_MISMATCH';
            }
            if ($team !== null && (string) $existing['field_team_id'] !== (string) $team['id']) {
                $issues[] = 'TEAM_MISMATCH'; // never reassigned automatically
            }
            if (! (bool) $existing['is_active'] && $sourceActive === true) {
                $issues[] = 'EXISTING_INACTIVE'; // reactivation is an Admin decision
            }
        } elseif (isset($idx['by_code_folded'][mb_strtoupper($identity)])) {
            $issues[] = 'CODE_CASE_VARIANT';
        } else {
            if (isset($idx['by_name'][self::name($record['name'])])) {
                $issues[] = 'NAME_ONLY_MATCH'; // same name is not the same person
            }
            if ($team === null) {
                $issues[] = 'TEAM_REQUIRED_FOR_NEW';
            }
        }

        return $this->item($record + ['source_row_numbers' => array_column($rows, 'source_row_number')], $identity,
            array_values(array_unique($issues)), $info, $existing, $team, $posko,
            $existing !== null && isset($idx['accounts'][(string) $existing['id']]));
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private function item(array $record, string $identity, array $issues, array $info, ?array $existing, ?array $team, ?array $posko, bool $hasAccount): array
    {
        $status = $existing !== null ? self::MATCHED : self::NEW_CANDIDATE;
        $rank = 0;
        foreach ($issues as $issue) {
            $forced = self::ISSUES[$issue];
            if ((self::SEVERITY[$forced] ?? 0) > $rank) {
                $rank = self::SEVERITY[$forced];
                $status = $forced;
            }
        }

        return [
            'status' => $status,
            'identity' => $identity === '' ? null : $identity,
            'name' => $record['name'] ?? null,
            'issues' => $issues,
            'informational' => array_values(array_unique($info)),
            'matched_personnel_id' => $existing['id'] ?? null,
            'existing_team_id' => $existing['field_team_id'] ?? null,
            'resolved_team_id' => $team['id'] ?? null,
            'resolved_posko_id' => $posko['id'] ?? null,
            'has_login_account' => $hasAccount,
            'proposed_action' => match ($status) {
                self::MATCHED => 'NONE',
                self::NEW_CANDIDATE => 'ADMIN_REVIEW_CREATE_PERSONNEL',
                self::INACTIVE => 'ADMIN_REVIEW_STATUS',
                default => 'ADMIN_REVIEW',
            },
            'account_action' => 'NONE',
            'provenance' => [
                'sheet' => 'PETUGAS_BOS_RAW',
                'source_row_numbers' => $record['source_row_numbers'] ?? [$record['source_row_number'] ?? null],
                'raw' => array_intersect_key($record, array_flip(SpsPersonnelSourceContract::FIELDS)),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function index(PersonnelDirectory $d): array
    {
        $idx = ['by_code' => [], 'by_code_folded' => [], 'by_name' => [], 'teams_by_code' => [], 'teams_by_name' => [], 'poskos' => [], 'accounts' => []];
        foreach ($d->personnel as $p) {
            $code = trim((string) ($p['personnel_code'] ?? ''));
            if ($code !== '') {
                $idx['by_code'][$code] = $p;
                $idx['by_code_folded'][mb_strtoupper($code)] = true;
            }
            $idx['by_name'][self::name($p['name'] ?? null)][] = $p;
        }
        foreach ($d->teams as $t) {
            $idx['teams_by_code'][self::key($t['code'])][] = $t;
            $idx['teams_by_name'][self::key($t['name'])][] = $t;
        }
        foreach ($d->poskos as $p) {
            foreach (array_unique([self::key($p['kode_posko']), self::key($p['nama_posko'])]) as $k) {
                if ($k !== '') {
                    $idx['poskos'][$k][] = $p;
                }
            }
        }
        $idx['accounts'] = array_fill_keys($d->personnelWithAccount, true);

        return $idx;
    }

    private static function name(mixed $value): string
    {
        return is_string($value) ? mb_strtoupper(trim((string) preg_replace('/\s+/u', ' ', $value))) : '';
    }

    private static function key(mixed $value): string
    {
        return self::name($value);
    }
}
