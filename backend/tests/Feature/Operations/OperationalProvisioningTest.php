<?php

namespace Tests\Feature\Operations;

use App\Console\Commands\ProvisionFieldAccounts;
use App\Models\AuditLog;
use App\Models\FieldTeam;
use App\Models\Posko;
use App\Models\ReferenceCode;
use App\Models\User;
use App\Services\Admin\MasterDataService;
use App\Services\Admin\UserAccountService;
use App\Support\CredentialFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

class OperationalProvisioningTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private string $credentialsDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create(['username' => 'admin_prov']);
        // Direktori temporary khusus tes; direktori kredensial operasional tidak pernah disentuh.
        $this->credentialsDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ulp-prov-test-'.bin2hex(random_bytes(4));
        config(['provisioning.credentials_dir' => $this->credentialsDir]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->credentialsDir);
        parent::tearDown();
    }

    public function test_reference_codes_preview_writes_nothing_and_apply_writes_only_approved_new_codes(): void
    {
        $this->artisan('reference-codes:provision')->assertSuccessful();
        $this->assertSame(0, ReferenceCode::query()->count());

        $this->artisan('reference-codes:provision', ['--apply' => true, '--actor' => 'admin_prov'])->assertFailed();
        $this->artisan('reference-codes:provision', ['--approve' => ['PASILA_FINDING:TIDAK_ADA'], '--apply' => true, '--actor' => 'admin_prov'])->assertFailed();
        $this->assertSame(0, ReferenceCode::query()->count());

        ReferenceCode::create(['category' => 'RESCHEDULE_REASON', 'code' => 'CUACA', 'label' => 'Label PLN lama', 'is_active' => true]);
        $args = ['--approve' => ['RESCHEDULE_REASON:CUACA,PASILA_FINDING:POHON_DEKAT_JTM', 'inspection_finding:isolator_retak'], '--apply' => true, '--actor' => 'admin_prov'];
        $this->artisan('reference-codes:provision', $args)->assertSuccessful();
        $this->artisan('reference-codes:provision', $args)->assertSuccessful(); // idempotent

        $this->assertSame('Label PLN lama', ReferenceCode::query()->where('code', 'CUACA')->value('label'), 'Kode existing tidak diubah.');
        $this->assertSame(3, ReferenceCode::query()->count());
        $this->assertTrue(ReferenceCode::isValid('PASILA_FINDING', 'POHON_DEKAT_JTM', 'POSKO'));
        $this->assertFalse(ReferenceCode::isValid('PASILA_FINDING', 'POHON_DEKAT_JTM', 'INSPEKSI'), 'role_scope tetap ditegakkan.');
        $this->assertTrue(ReferenceCode::isValid('INSPECTION_FINDING', 'ISOLATOR_RETAK', 'INSPEKSI'));
        $this->assertSame(2, AuditLog::query()->where('entity_type', 'reference_code')->count());
    }

    public function test_field_accounts_are_created_once_per_team_through_the_account_service_without_printing_passwords(): void
    {
        $posko = Posko::query()->create(['kode_posko' => 'PUGUNG', 'nama_posko' => 'PUGUNG', 'is_active' => true]);
        $jabung = Posko::query()->create(['kode_posko' => 'JABUNG', 'nama_posko' => 'JABUNG', 'is_active' => true]);
        $pugungTeam = FieldTeam::create(['code' => 'POSKO_PUGUNG', 'name' => 'POSKO PUGUNG', 'role' => 'POSKO', 'posko_id' => $posko->id, 'is_active' => true]);
        $jabungTeam = FieldTeam::create(['code' => 'POSKO_JABUNG', 'name' => 'POSKO JABUNG', 'role' => 'POSKO', 'posko_id' => $jabung->id, 'is_active' => true]);
        FieldTeam::create(['code' => 'ROW_TIM_1', 'name' => 'ROW TIM 1', 'role' => 'ROW', 'is_active' => true]);
        FieldTeam::create(['code' => 'INSPEKSI_TIM_1', 'name' => 'INSPEKSI TIM 1', 'role' => 'INSPEKSI', 'is_active' => true]);
        $existing = User::factory()->create(['username' => 'posko_jabung', 'role' => 'POSKO', 'field_team_id' => $jabungTeam->id, 'is_active' => true]);
        $existingHash = $existing->password;
        User::factory()->create(['username' => 'row_tim_1', 'role' => 'ADMIN']); // username taken by an unrelated account
        $teamsBefore = FieldTeam::query()->count();

        $this->artisan('field-accounts:provision')->assertSuccessful();
        $this->assertSame(3, User::query()->count(), 'Pratinjau tidak menulis.');

        $this->artisan('field-accounts:provision', ['--apply' => true])->assertFailed(); // actor required
        Artisan::call('field-accounts:provision', ['--apply' => true, '--actor' => 'admin_prov']);
        $output = Artisan::output();
        Artisan::call('field-accounts:provision', ['--apply' => true, '--actor' => 'admin_prov']); // idempotent

        $this->assertSame($teamsBefore, FieldTeam::query()->count(), 'Tidak membuat tim baru.');
        $this->assertSame(['inspeksi_tim_1', 'posko_pugung', 'row_tim_1_2'], User::query()->whereNotIn('username', ['admin_prov', 'posko_jabung', 'row_tim_1'])->pluck('username')->sort()->values()->all());
        $this->assertSame($existingHash, $existing->fresh()->password, 'Akun existing tidak diubah.');
        $pugung = User::query()->where('username', 'posko_pugung')->sole();
        $this->assertSame(['POSKO', $pugungTeam->id], [$pugung->role, $pugung->field_team_id]);
        $this->assertSame(3, AuditLog::query()->where('entity_type', 'user')->where('action', AuditLog::ACTION_CREATED)->count());

        $files = File::files($this->credentialsDir);
        $this->assertCount(1, $files, 'Run kedua tanpa akun baru tidak menulis berkas.');
        $file = $files[0];
        if (PHP_OS_FAMILY === 'Windows') {
            $this->assertCount(1, CredentialFile::principals($file->getPathname()), 'Hanya akun Windows pembuat yang memiliki akses.');
        }
        $this->assertStringNotContainsString(User::query()->where('username', 'posko_pugung')->value('password'), $output, 'Hash tidak dicetak.');
        $rows = collect(explode("\n", trim(File::get($file->getPathname()))))->slice(1)->map(fn ($l) => str_getcsv($l));
        $this->assertCount(3, $rows);
        foreach ($rows as [$team, $role, $username, $password]) {
            $this->assertTrue(Hash::check($password, User::query()->where('username', $username)->value('password')));
            $this->assertStringNotContainsString($password, $output, 'Password tidak dicetak ke konsol.');
        }
    }

    public function test_one_failed_account_rolls_back_all_accounts_and_deletes_the_credential_file(): void
    {
        foreach (['ROW_TIM_1', 'ROW_TIM_2'] as $code) {
            FieldTeam::create(['code' => $code, 'name' => $code, 'role' => 'ROW', 'is_active' => true]);
        }
        $calls = 0;
        $this->mock(UserAccountService::class, function ($mock) use (&$calls) {
            $mock->shouldReceive('create')->twice()->andReturnUsing(function (User $actor, array $data) use (&$calls) {
                if (++$calls === 2) {
                    throw new RuntimeException('simulasi kegagalan akun kedua');
                }

                return User::factory()->create(['username' => $data['username'], 'role' => $data['role'], 'field_team_id' => $data['field_team_id']]);
            });
        });

        $this->artisan('field-accounts:provision', ['--apply' => true, '--actor' => 'admin_prov'])
            ->expectsOutputToContain('0 akun dibuat')
            ->assertFailed();

        $this->assertSame(1, User::query()->count(), 'Akun pertama ikut dibatalkan.');
        $this->assertSame([], File::files($this->credentialsDir), 'Berkas kredensial dihapus.');
    }

    public function test_one_failed_reference_code_rolls_back_the_whole_apply(): void
    {
        $calls = 0;
        $this->mock(MasterDataService::class, function ($mock) use (&$calls) {
            $mock->shouldReceive('saveReferenceCode')->twice()->andReturnUsing(function (User $actor, $code, array $data) use (&$calls) {
                if (++$calls === 2) {
                    throw new RuntimeException('simulasi kegagalan');
                }

                return ReferenceCode::create($data);
            });
        });

        $this->artisan('reference-codes:provision', ['--approve' => ['RESCHEDULE_REASON:CUACA,RESCHEDULE_REASON:AKSES_TERHALANG'], '--apply' => true, '--actor' => 'admin_prov'])
            ->expectsOutputToContain('0 kode ditulis')
            ->assertFailed();
        $this->assertSame(0, ReferenceCode::query()->count());
    }

    public function test_credential_files_never_overwrite_and_are_restricted(): void
    {
        $first = CredentialFile::write($this->credentialsDir, 'uji', ['a,b', '1,2']);
        $second = CredentialFile::write($this->credentialsDir, 'uji', ['x']);

        $this->assertNotSame($first, $second);
        $this->assertSame("a,b\n1,2\n", File::get($first));
        if (PHP_OS_FAMILY === 'Windows') {
            $this->assertCount(1, CredentialFile::principals($first));
            $this->assertCount(1, CredentialFile::principals($this->credentialsDir));
        } else {
            $this->assertSame('600', substr(sprintf('%o', fileperms($first)), -3));
        }
    }

    public function test_reason_codes_never_combine_power_outage_with_live_line_work_or_cracks_with_flashover(): void
    {
        $labels = collect(config('reference_code_catalog'))->flatten(1)->pluck('label', 'code');

        $this->assertStringNotContainsString('bertegangan', mb_strtolower($labels['BUTUH_PADAM']));
        $this->assertStringNotContainsString('flashover', mb_strtolower($labels['ISOLATOR_RETAK']));
        $this->assertArrayHasKey('ISOLATOR_BEKAS_FLASHOVER', $labels->all());
    }

    public function test_temporary_password_meets_the_admin_password_rule(): void
    {
        foreach (range(1, 50) as $i) {
            $this->assertMatchesRegularExpression('/^(?=.*[A-Za-z])(?=.*\d)[A-Za-z\d]{16}$/', ProvisionFieldAccounts::temporaryPassword());
        }
    }

    public function test_write_is_refused_outside_the_local_operational_database(): void
    {
        config(['database.connections.sqlite.url' => 'postgres://example.invalid/neon']);

        $this->artisan('reference-codes:provision', ['--approve' => ['RESCHEDULE_REASON:CUACA'], '--apply' => true, '--actor' => 'admin_prov'])->assertFailed();
        $this->artisan('reference-codes:provision')->expectsOutputToContain('Ditolak sebelum membaca data')->assertFailed();
        $this->artisan('field-accounts:provision')->expectsOutputToContain('Ditolak sebelum membaca data')->assertFailed();
        $this->assertSame(0, ReferenceCode::query()->count());
    }
}
