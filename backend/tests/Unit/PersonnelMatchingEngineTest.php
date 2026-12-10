<?php

namespace Tests\Unit;

use App\Services\Personnel\PersonnelDirectory;
use App\Services\Personnel\PersonnelMatchingEngine as E;
use App\Services\Personnel\SpsPersonnelSourceContract;
use PHPUnit\Framework\TestCase;

final class PersonnelMatchingEngineTest extends TestCase
{
    private function directory(array $extraPersonnel = [], array $extraTeams = []): PersonnelDirectory
    {
        return new PersonnelDirectory(
            array_merge([
                ['id' => 'p1', 'field_team_id' => 't-row', 'personnel_code' => '00123', 'name' => 'Budi Santoso', 'is_active' => true],
                ['id' => 'p2', 'field_team_id' => 't-posko', 'personnel_code' => 'AB-9', 'name' => 'Sari', 'is_active' => false],
                ['id' => 'p3', 'field_team_id' => 't-posko', 'personnel_code' => null, 'name' => 'Joko', 'is_active' => true],
                ['id' => 'p4', 'field_team_id' => 't-row', 'personnel_code' => '777', 'name' => 'Tidak Di Sumber', 'is_active' => true],
            ], $extraPersonnel),
            array_merge([
                ['id' => 't-row', 'code' => 'ROW-1', 'name' => 'Tim ROW', 'role' => 'ROW', 'posko_id' => null, 'is_active' => true],
                ['id' => 't-posko', 'code' => 'POSKO-PUGUNG-A', 'name' => 'Tim Pugung A', 'role' => 'POSKO', 'posko_id' => 'k1', 'is_active' => true],
                ['id' => 't-old', 'code' => 'ROW-LAMA', 'name' => 'Tim Lama', 'role' => 'ROW', 'posko_id' => null, 'is_active' => false],
            ], $extraTeams),
            [
                ['id' => 'k1', 'kode_posko' => 'PUGUNG', 'nama_posko' => 'Pugung', 'is_active' => true],
                ['id' => 'k2', 'kode_posko' => 'SBW', 'nama_posko' => 'Sribhawono', 'is_active' => true],
                ['id' => 'k3', 'kode_posko' => 'GANDA', 'nama_posko' => 'Ganda', 'is_active' => true],
                ['id' => 'k4', 'kode_posko' => 'GANDA2', 'nama_posko' => 'GANDA', 'is_active' => true],
            ],
            ['p1'],
        );
    }

    private function contract(bool $vocabulary = true): SpsPersonnelSourceContract
    {
        return new SpsPersonnelSourceContract(['identity' => 'ID', 'name' => 'NAMA'], $vocabulary ? ['AKTIF'] : [], $vocabulary ? ['NONAKTIF'] : [], 'TEST');
    }

    private function matchAll(array $records, ?PersonnelDirectory $d = null, bool $vocabulary = true): array
    {
        $rows = [];
        foreach ($records as $i => $r) {
            $rows[] = $r + ['identity' => null, 'name' => null, 'role' => null, 'team' => null, 'posko' => null, 'status' => null, 'source_row_number' => $i + 2];
        }

        return (new E)->match($rows, $d ?? $this->directory(), $this->contract($vocabulary));
    }

    private function one(array $record, ?PersonnelDirectory $d = null, bool $vocabulary = true): array
    {
        return $this->matchAll([$record], $d, $vocabulary)['items'][0];
    }

    public function test_matched_by_exact_code_with_leading_zero_and_account_is_never_touched(): void
    {
        $item = $this->one(['identity' => ' 00123 ', 'name' => 'budi  santoso', 'role' => 'row', 'team' => 'row-1', 'status' => 'Aktif']);
        $this->assertSame(E::MATCHED, $item['status']);
        $this->assertSame('p1', $item['matched_personnel_id']);
        $this->assertTrue($item['has_login_account']);
        $this->assertSame('NONE', $item['account_action']);
        $this->assertSame('NONE', $item['proposed_action']);

        $noZero = $this->one(['identity' => '123', 'name' => 'Budi Santoso', 'team' => 'ROW-1']);
        $this->assertNull($noZero['matched_personnel_id']);
        $this->assertContains('NAME_ONLY_MATCH', $noZero['issues']);
        $this->assertSame(E::AMBIGUOUS, $noZero['status']);
    }

    public function test_same_name_is_never_merged(): void
    {
        $result = $this->matchAll([
            ['identity' => 'X1', 'name' => 'Agus', 'team' => 'ROW-1'],
            ['identity' => 'X2', 'name' => 'AGUS', 'team' => 'ROW-1'],
        ]);
        $this->assertCount(2, $result['items']);
        foreach ($result['items'] as $item) {
            $this->assertSame(E::NEW_CANDIDATE, $item['status']);
            $this->assertContains('SAME_NAME_OTHER_IDENTITY_NOT_MERGED', $item['informational']);
            $this->assertSame('ADMIN_REVIEW_CREATE_PERSONNEL', $item['proposed_action']);
        }
        $this->assertSame(E::AMBIGUOUS, $this->one(['identity' => 'X3', 'name' => 'Joko', 'team' => 'ROW-1'])['status']);
    }

    public function test_duplicate_source_identity_conflict_and_consistent_duplicate(): void
    {
        $conflict = $this->matchAll([
            ['identity' => '00123', 'name' => 'Budi Santoso', 'team' => 'ROW-1'],
            ['identity' => '00123', 'name' => 'Budi Santoso', 'team' => 'POSKO-PUGUNG-A'],
        ])['items'];
        $this->assertCount(1, $conflict);
        $this->assertSame(E::CONFLICT, $conflict[0]['status']);
        $this->assertContains('SOURCE_DUPLICATE_CONFLICT', $conflict[0]['issues']);
        $this->assertSame([2, 3], $conflict[0]['provenance']['source_row_numbers']);

        $same = $this->matchAll([
            ['identity' => '00123', 'name' => 'Budi Santoso', 'team' => 'ROW-1'],
            ['identity' => '00123 ', 'name' => ' budi santoso', 'team' => 'row-1'],
        ])['items'];
        $this->assertCount(1, $same);
        $this->assertSame(E::MATCHED, $same[0]['status']);
        $this->assertContains('SOURCE_DUPLICATE_CONSISTENT', $same[0]['informational']);
    }

    public function test_role_team_and_posko_conflicts(): void
    {
        $this->assertContains('ROLE_TEAM_CONFLICT', $this->one(['identity' => '00123', 'name' => 'Budi Santoso', 'role' => 'POSKO', 'team' => 'ROW-1'])['issues']);
        $unknownRole = $this->one(['identity' => '00123', 'name' => 'Budi Santoso', 'role' => 'ADMIN']);
        $this->assertContains('ROLE_UNRECOGNIZED', $unknownRole['issues']);
        $this->assertSame(E::AMBIGUOUS, $unknownRole['status']);

        $posko = $this->one(['identity' => 'N1', 'name' => 'Baru', 'team' => 'POSKO-PUGUNG-A', 'posko' => 'SBW']);
        $this->assertSame(E::CONFLICT, $posko['status']);
        $this->assertContains('TEAM_POSKO_CONFLICT', $posko['issues']);

        $ok = $this->one(['identity' => 'N2', 'name' => 'Baru Dua', 'role' => 'POSKO', 'team' => 'Tim Pugung A', 'posko' => 'pugung']);
        $this->assertSame(E::NEW_CANDIDATE, $ok['status']);
        $this->assertSame('t-posko', $ok['resolved_team_id']);
        $this->assertSame('k1', $ok['resolved_posko_id']);

        $this->assertContains('POSKO_AMBIGUOUS', $this->one(['identity' => 'N3', 'name' => 'X', 'team' => 'ROW-1', 'posko' => 'GANDA'])['issues']);
        $this->assertContains('POSKO_UNRESOLVED', $this->one(['identity' => 'N4', 'name' => 'X', 'team' => 'ROW-1', 'posko' => 'ENTAH'])['issues']);
    }

    public function test_team_mapping_ambiguous_unresolved_inactive_and_required_for_new(): void
    {
        $d = $this->directory([], [['id' => 't-x', 'code' => 'ROW-2', 'name' => 'Tim ROW', 'role' => 'ROW', 'posko_id' => null, 'is_active' => true]]);
        $this->assertContains('TEAM_AMBIGUOUS', $this->one(['identity' => 'N1', 'name' => 'A', 'team' => 'tim row'], $d)['issues']);
        $this->assertSame('t-x', $this->one(['identity' => 'N1', 'name' => 'A', 'team' => 'ROW-2'], $d)['resolved_team_id']); // code wins
        $this->assertContains('TEAM_UNRESOLVED', $this->one(['identity' => 'N2', 'name' => 'A', 'team' => 'ROW-99'])['issues']);
        $this->assertContains('TEAM_INACTIVE', $this->one(['identity' => 'N3', 'name' => 'A', 'team' => 'ROW-LAMA'])['issues']);
        $noTeam = $this->one(['identity' => 'N4', 'name' => 'A']);
        $this->assertSame(E::AMBIGUOUS, $noTeam['status']);
        $this->assertContains('TEAM_REQUIRED_FOR_NEW', $noTeam['issues']);
    }

    public function test_existing_personnel_is_never_reassigned_renamed_or_reactivated(): void
    {
        $team = $this->one(['identity' => '00123', 'name' => 'Budi Santoso', 'team' => 'POSKO-PUGUNG-A']);
        $this->assertSame(E::CONFLICT, $team['status']);
        $this->assertContains('TEAM_MISMATCH', $team['issues']);
        $this->assertSame('t-row', $team['existing_team_id']);

        $this->assertContains('NAME_MISMATCH', $this->one(['identity' => '00123', 'name' => 'Budi S'])['issues']);
        $this->assertContains('EXISTING_INACTIVE', $this->one(['identity' => 'AB-9', 'name' => 'Sari', 'status' => 'AKTIF'])['issues']);
        $this->assertContains('CODE_CASE_VARIANT', $this->one(['identity' => 'ab-9', 'name' => 'Sari'])['issues']);
    }

    public function test_status_vocabulary_is_explicit(): void
    {
        $inactive = $this->one(['identity' => '00123', 'name' => 'Budi Santoso', 'status' => 'nonaktif']);
        $this->assertSame(E::INACTIVE, $inactive['status']);
        $this->assertSame('ADMIN_REVIEW_STATUS', $inactive['proposed_action']);
        $this->assertContains('STATUS_UNRECOGNIZED', $this->one(['identity' => '00123', 'name' => 'Budi Santoso', 'status' => 'Cuti'])['issues']);
        $unverified = $this->one(['identity' => '00123', 'name' => 'Budi Santoso', 'status' => 'nonaktif'], null, false);
        $this->assertSame(E::MATCHED, $unverified['status']);
        $this->assertContains('STATUS_VOCABULARY_UNVERIFIED', $unverified['informational']);
    }

    public function test_invalid_identity_and_name_and_not_in_source_reporting(): void
    {
        $result = $this->matchAll([
            ['identity' => '  ', 'name' => 'A'],
            ['identity' => '123.0', 'name' => 'B'],
            ['identity' => '1.2E+5', 'name' => 'C'],
            ['identity' => str_repeat('9', 256), 'name' => 'D'],
            ['identity' => 'Z1', 'name' => ' '],
            ['identity' => '00123', 'name' => 'Budi Santoso'],
        ]);
        $statuses = array_column($result['items'], 'status');
        $this->assertSame([E::INVALID, E::INVALID, E::INVALID, E::INVALID, E::INVALID, E::MATCHED], $statuses);
        $this->assertSame(['AB-9', '777'], array_column($result['not_in_source'], 'personnel_code'));
        $this->assertSame(1, $result['existing_without_code']);
    }
}
