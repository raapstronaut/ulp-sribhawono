<?php

namespace Tests\Feature\Operations;

use App\Models\FieldPersonnel;
use App\Models\User;
use App\Services\Personnel\PersonnelMatchingEngine as E;
use App\Services\Personnel\PersonnelMatchPreview;
use App\Services\Personnel\SpsPersonnelSourceContract;
use App\Services\Vegetation\ReadOnlySnapshot;
use Illuminate\Support\Facades\DB;

/** Read-only PETUGAS_BOS_RAW matching on SQLite :memory:. Fixture data only. */
final class SpsPersonnelMatchPreviewTest extends OperationsTestCase
{
    private const HEADER = ['ID', 'NAMA', 'PERAN', 'TIM', 'POSKO', 'STATUS'];

    private FieldPersonnel $rowPerson;

    private User $rowUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rowPerson = $this->rowTeam->personnel()->sole();
        $this->rowPerson->forceFill(['personnel_code' => '00042'])->save();
        $this->poskoPerson->forceFill(['personnel_code' => 'P-7'])->save();
        $this->rowUser = $this->fieldAccount($this->rowTeam, 'ROW_JOKO');
        $this->rowUser->forceFill(['field_personnel_id' => $this->rowPerson->id])->save();
    }

    private function contract(): SpsPersonnelSourceContract
    {
        return new SpsPersonnelSourceContract(
            ['identity' => 'ID', 'name' => 'NAMA', 'role' => 'PERAN', 'team' => 'TIM', 'posko' => 'POSKO', 'status' => 'STATUS'],
            ['AKTIF'], ['NONAKTIF'], 'TEST-ONLY fixture contract',
        );
    }

    private function grid(): array
    {
        return [
            self::HEADER,
            ['00042', 'Joko ROW', 'ROW', 'ROW-1', '', 'AKTIF'],                 // MATCHED, has account
            ['P-7', 'Budi Posko', 'HARSUS', 'POSKO-PUGUNG-A', 'PUGUNG', 'AKTIF'], // role conflict
            ['N-1', 'Petugas Baru', 'ROW', 'ROW-1', '', 'AKTIF'],             // NEW_CANDIDATE
            ['N-2', 'Sari Harsus', 'HARSUS', 'HARSUS-1', '', 'AKTIF'],       // name-only match -> AMBIGUOUS
            ['N-3', 'Lama', 'ROW', 'ROW-1', '', 'NONAKTIF'],                  // INACTIVE
            ['', 'Tanpa ID', 'ROW', 'ROW-1', '', 'AKTIF'],                    // INVALID
        ];
    }

    /** @return array<string, mixed> */
    private function fingerprint(): array
    {
        return [
            'personnel' => DB::table('field_personnel')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'users' => DB::table('users')->orderBy('id')->get(['id', 'role', 'field_team_id', 'field_personnel_id', 'is_active', 'password'])->map(fn ($r) => (array) $r)->all(),
            'teams' => DB::table('field_teams')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'shifts' => DB::table('field_team_shift_assignments')->count(),
            'audit' => DB::table('audit_logs')->count(),
        ];
    }

    public function test_preview_classifies_and_writes_nothing(): void
    {
        $before = $this->fingerprint();
        $report = app(PersonnelMatchPreview::class)->preview($this->grid(), $this->contract(), 6);

        $this->assertTrue($report['valid_snapshot']);
        $this->assertSame([
            E::MATCHED => 1, E::NEW_CANDIDATE => 1, E::AMBIGUOUS => 1, E::CONFLICT => 1, E::INACTIVE => 1, E::INVALID => 1,
        ], $report['summary']['by_status']);
        $matched = $report['samples'][E::MATCHED][0];
        $this->assertSame('00042', $matched['identity']);
        $this->assertSame($this->rowPerson->id, $matched['matched_personnel_id']);
        $this->assertTrue($matched['has_login_account']);
        $this->assertSame('NONE', $matched['account_action']);
        $this->assertContains('ROLE_TEAM_CONFLICT', $report['samples'][E::CONFLICT][0]['issues']);
        $this->assertContains('NAME_ONLY_MATCH', $report['samples'][E::AMBIGUOUS][0]['issues']);
        $this->assertSame(1, $report['summary']['matched_with_login_account']);
        $this->assertSame(0, $report['summary']['existing_not_in_source']);
        $this->assertSame(2, $report['summary']['existing_without_code']);
        $this->assertFalse($report['writes_performed']);
        $this->assertFalse($report['accounts_created']);
        $this->assertSame(SpsPersonnelSourceContract::ORIGIN_CONFIG_VERIFIED, $report['provenance']['contract']['origin']);
        $this->assertSame(64, strlen($report['provenance']['snapshot_sha256']));

        $this->assertSame($before, $this->fingerprint());
        $this->assertSame(0, DB::transactionLevel() - 1); // only RefreshDatabase's wrapper remains open
    }

    public function test_count_mismatch_rejects_whole_snapshot_before_matching(): void
    {
        DB::enableQueryLog();
        $report = app(PersonnelMatchPreview::class)->preview($this->grid(), $this->contract(), 7);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertFalse($report['valid_snapshot']);
        $this->assertNull($report['summary']);
        $this->assertSame(0, $queries);
        $this->assertStringContainsString('tidak sama', implode(' ', $report['errors']));
    }

    public function test_absent_personnel_are_reported_never_deactivated_or_deleted(): void
    {
        $before = $this->fingerprint();
        $report = app(PersonnelMatchPreview::class)->preview([self::HEADER, ['N-9', 'Orang Lain', 'ROW', 'ROW-1', '', 'AKTIF']], $this->contract());
        $this->assertSame(2, $report['summary']['existing_not_in_source']);
        $this->assertSame(['NONE', 'NONE'], array_column($report['not_in_source_sample'], 'action'));
        $this->assertSame($before, $this->fingerprint());
        $this->assertTrue($this->rowPerson->refresh()->is_active);
        $this->assertSame($this->rowPerson->id, $this->rowUser->refresh()->field_personnel_id);
    }

    public function test_snapshot_rolls_back_accidental_writes_on_failure_and_success(): void
    {
        $level = DB::transactionLevel();
        ReadOnlySnapshot::run(DB::connection(), fn () => DB::table('field_personnel')->update(['name' => 'DIUBAH']));
        $this->assertSame(0, DB::table('field_personnel')->where('name', 'DIUBAH')->count());

        try {
            ReadOnlySnapshot::run(DB::connection(), function (): void {
                DB::table('field_personnel')->update(['name' => 'DIUBAH']);
                throw new \RuntimeException('engine gagal');
            });
            $this->fail('Expected exception.');
        } catch (\RuntimeException $e) {
            $this->assertSame('engine gagal', $e->getMessage());
        }
        $this->assertSame($level, DB::transactionLevel());
        $this->assertSame(0, DB::table('field_personnel')->where('name', 'DIUBAH')->count());
    }

    public function test_command_is_blocked_without_verified_contract_and_previews_with_explicit_mapping(): void
    {
        $csv = tempnam(sys_get_temp_dir(), 'petugas').'.csv';
        $handle = fopen($csv, 'wb');
        fwrite($handle, "\xEF\xBB\xBF");
        foreach ($this->grid() as $row) {
            fputcsv($handle, $row, ',', '"', '');
        }
        fclose($handle);
        $before = $this->fingerprint();

        try {
            $this->artisan('personnel:sps-match-preview', ['--csv' => $csv])
                ->expectsOutputToContain('BLOCKED')->assertFailed();

            $map = ['identity=ID', 'name=NAMA', 'role=PERAN', 'team=TIM', 'posko=POSKO', 'status=STATUS'];
            $this->artisan('personnel:sps-match-preview', ['--csv' => $csv, '--map' => $map, '--active' => ['AKTIF'], '--inactive' => ['NONAKTIF'], '--expected-rows' => 6, '--limit' => 1])
                ->expectsOutputToContain('READ-ONLY')
                ->expectsOutputToContain(SpsPersonnelSourceContract::ORIGIN_OPERATOR_DECLARED)
                ->expectsOutputToContain('00042')
                ->assertSuccessful();

            $this->artisan('personnel:sps-match-preview', ['--csv' => $csv, '--map' => $map, '--expected-rows' => 5])
                ->expectsOutputToContain('ditolak')->assertFailed();
            $this->artisan('personnel:sps-match-preview', ['--csv' => $csv, '--map' => ['identity=ID', 'nama=NAMA']])->assertFailed();
            $this->artisan('personnel:sps-match-preview', ['--csv' => $csv.'.missing', '--map' => $map])->assertFailed();
        } finally {
            @unlink($csv);
        }
        $this->assertSame($before, $this->fingerprint());
    }
}
