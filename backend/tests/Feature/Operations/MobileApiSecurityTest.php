<?php

namespace Tests\Feature\Operations;

use App\Enums\WorkOrderStatus;
use App\Http\Controllers\Api\V1\Mobile\AuthController;
use App\Models\FieldTeam;
use App\Models\Posko;
use App\Models\WorkOrderReport;
use Illuminate\Support\Facades\Hash;

class MobileApiSecurityTest extends OperationsTestCase
{
    public function test_login_is_only_for_active_field_accounts_bound_to_active_team(): void
    {
        $this->fieldAccount($this->poskoTeam, 'posko_ok');

        $this->postJson('/api/v1/mobile/auth/login', ['username' => 'posko_ok', 'password' => 'salah', 'device_name' => 'HP'])->assertUnprocessable();
        $this->postJson('/api/v1/mobile/auth/login', ['username' => 'OPS_ADMIN', 'password' => 'password', 'device_name' => 'HP'])->assertUnprocessable();
        $this->postJson('/api/v1/mobile/auth/login', ['username' => 'posko_ok', 'password' => 'rahasia123', 'device_name' => 'HP'])
            ->assertOk()->assertJsonPath('data.account.role', 'POSKO')->assertJsonPath('data.account.team.code', 'POSKO-PUGUNG-A');

        $this->poskoTeam->forceFill(['is_active' => false])->save();
        $this->postJson('/api/v1/mobile/auth/login', ['username' => 'posko_ok', 'password' => 'rahasia123', 'device_name' => 'HP'])->assertUnprocessable();
    }

    public function test_login_is_rate_limited_per_ip_and_per_username(): void
    {
        $this->fieldAccount($this->poskoTeam, 'posko_rl');
        $attempt = fn (string $ip, string $username = 'posko_rl') => $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/v1/mobile/auth/login', ['username' => $username, 'password' => 'salah', 'device_name' => 'HP']);

        // Per IP tetap 6/menit (perilaku sebelumnya).
        foreach (range(1, 6) as $i) {
            $attempt('198.51.100.1', 'tidak_ada_'.$i)->assertUnprocessable();
        }
        $attempt('198.51.100.1', 'lain')->assertStatus(429);

        // Per username: IP berganti tidak membuka tebakan tanpa batas untuk satu akun.
        foreach (range(1, 10) as $i) {
            $attempt('203.0.113.'.$i)->assertUnprocessable();
        }
        $attempt('203.0.113.99')->assertStatus(429);
        $attempt('203.0.113.99', 'akun_lain')->assertUnprocessable();
    }

    public function test_unknown_username_and_wrong_password_get_the_same_response(): void
    {
        $this->fieldAccount($this->poskoTeam, 'posko_same');
        $unknown = $this->postJson('/api/v1/mobile/auth/login', ['username' => 'tidak_ada', 'password' => 'x', 'device_name' => 'HP'])->assertUnprocessable();
        $wrong = $this->postJson('/api/v1/mobile/auth/login', ['username' => 'posko_same', 'password' => 'x', 'device_name' => 'HP'])->assertUnprocessable();

        $this->assertSame($unknown->json(), $wrong->json());

        // Hash pengganti sah dan tidak cocok dengan kata sandi apa pun yang dicoba; tanpa Hash::make per request.
        Hash::spy();
        $this->postJson('/api/v1/mobile/auth/login', ['username' => 'tidak_ada_lagi', 'password' => '', 'device_name' => 'HP'])->assertUnprocessable();
        $this->postJson('/api/v1/mobile/auth/login', ['username' => 'tidak_ada_lagi', 'password' => 'password', 'device_name' => 'HP'])->assertUnprocessable();
        Hash::shouldNotHaveReceived('make');
        Hash::shouldHaveReceived('check')->once();
        $this->assertSame('bcrypt', password_get_info((new \ReflectionClassConstant(AuthController::class, 'DUMMY_HASH'))->getValue())['algoName']);
    }

    public function test_non_string_username_is_rejected_with_422_not_500(): void
    {
        foreach ([['username' => ['a', 'b']], ['username' => ['x' => ['y']]], ['username' => 123], ['username' => null]] as $payload) {
            $this->postJson('/api/v1/mobile/auth/login', $payload + ['password' => 'x', 'device_name' => 'HP'])
                ->assertUnprocessable()->assertJsonValidationErrors('username');
        }
        $this->postJson('/api/v1/mobile/auth/login', ['username' => 'a', 'password' => ['x'], 'device_name' => 'HP'])->assertUnprocessable();
    }

    public function test_api_requires_token_and_rejects_deactivated_accounts(): void
    {
        $this->getJson('/api/v1/mobile/work-feed')->assertUnauthorized();

        $account = $this->fieldAccount($this->poskoTeam, 'posko_token');
        $token = $account->createToken('HP', ['field'])->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/api/v1/mobile/bootstrap')
            ->assertOk()
            ->assertJsonPath('data.team.code', 'POSKO-PUGUNG-A')
            ->assertJsonPath('data.personnel.0.name', 'Budi Posko')
            ->assertJsonPath('data.reference_codes.RESCHEDULE_REASON.0.code', 'CUACA');

        // Admin menonaktifkan akun: token dicabut dan akses ditolak.
        $this->actingAs($this->admin)->post(route('admin.users.activation', $account), ['active' => 0, 'reason' => 'HP hilang'])->assertSessionHasNoErrors();
        $this->assertSame(0, $account->tokens()->count());
        auth()->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/api/v1/mobile/work-feed')->assertUnauthorized();
    }

    public function test_team_only_sees_and_acts_on_work_orders_in_its_scope(): void
    {
        $mine = $this->createApkukWorkOrder($this->apkuk());
        $otherPosko = Posko::create(['kode_posko' => 'JABUNG', 'nama_posko' => 'JABUNG']);
        $theirs = $this->createApkukWorkOrder($this->apkuk());
        $theirs->forceFill(['posko_id' => $otherPosko->id])->save();
        $assignedElsewhere = $this->createApkukWorkOrder($this->apkuk());
        $otherTeam = FieldTeam::create(['code' => 'POSKO-PUGUNG-B', 'name' => 'Tim Pugung B', 'role' => 'POSKO', 'posko_id' => $this->posko->id]);
        $assignedElsewhere->forceFill(['field_team_id' => $otherTeam->id])->save();

        $account = $this->fieldAccount($this->poskoTeam, 'posko_scope');
        $this->actingAs($account, 'sanctum');

        $codes = collect($this->getJson('/api/v1/mobile/work-feed')->assertOk()->json('data'))->pluck('code')->all();
        $this->assertSame([$mine->code], $codes);
        $this->getJson("/api/v1/mobile/work-orders/{$theirs->id}")->assertNotFound();
        $this->postJson("/api/v1/mobile/work-orders/{$assignedElsewhere->id}/start")->assertNotFound();
        $this->getJson('/api/v1/mobile/work-orders/bukan-uuid')->assertNotFound();
        $this->assertSame(WorkOrderStatus::Ditugaskan, $assignedElsewhere->refresh()->status);

        // Konflik workflow: melapor WO yang sudah selesai → 409.
        $mine->forceFill(['status' => WorkOrderStatus::Selesai])->save();
        $this->post("/api/v1/mobile/work-orders/{$mine->id}/reports", [
            'client_request_id' => 'late-1', 'report_type' => WorkOrderReport::TYPE_PEMASANGAN_SELESAI, 'installed_quantity' => 1,
            'latitude' => -5.2, 'longitude' => 105.7, 'personnel_ids' => [$this->poskoPerson->id],
            'photos_before' => [$this->photo()], 'photos_after' => [$this->photo()],
        ], ['Accept' => 'application/json'])->assertStatus(409)->assertJsonPath('errors.workflow.0', 'WO berstatus Selesai; tindakan ini tidak dapat dilakukan.');
        $this->postJson("/api/v1/mobile/work-orders/{$mine->id}/start")->assertStatus(409);
    }

    public function test_personnel_from_another_team_cannot_be_claimed(): void
    {
        $wo = $this->createApkukWorkOrder($this->apkuk());
        $account = $this->fieldAccount($this->poskoTeam, 'posko_personnel');
        $outsider = $this->harsusTeam->personnel()->first();
        $this->actingAs($account, 'sanctum');

        $this->post("/api/v1/mobile/work-orders/{$wo->id}/reports", [
            'client_request_id' => 'p-1', 'report_type' => WorkOrderReport::TYPE_PEMASANGAN_SELESAI, 'installed_quantity' => 1,
            'latitude' => -5.2, 'longitude' => 105.7, 'personnel_ids' => [$outsider->id],
            'photos_before' => [$this->photo()], 'photos_after' => [$this->photo()],
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('personnel_ids');
        $this->assertSame(0, $wo->reports()->count());
    }

    public function test_admin_session_cannot_be_used_on_mobile_api(): void
    {
        $this->actingAs($this->admin)->getJson('/api/v1/mobile/work-feed')->assertUnauthorized();
    }
}
