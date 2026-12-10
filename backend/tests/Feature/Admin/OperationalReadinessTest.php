<?php

namespace Tests\Feature\Admin;

use App\Models\FieldPersonnel;
use App\Models\FieldTeam;
use App\Models\Posko;
use App\Models\ReferenceCode;
use App\Models\User;
use App\Services\Admin\OperationalReadiness;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OperationalReadinessTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_lists_missing_prerequisites_instead_of_a_static_partial_badge(): void
    {
        config(['pasila.opener.enabled' => false]);
        $admin = User::factory()->admin()->create();
        $posko = Posko::query()->create(['kode_posko' => 'PUGUNG', 'nama_posko' => 'PUGUNG', 'is_active' => true]);
        FieldTeam::create(['code' => 'POSKO_PUGUNG', 'name' => 'Tim Pugung', 'role' => 'POSKO', 'posko_id' => $posko->id, 'is_active' => true]);

        $page = $this->actingAs($admin)->get('/admin/dashboard')->assertOk();

        $page->assertSee('data-operational-readiness', false)->assertSee('Sebagian data tersedia')
            ->assertSee('Reschedule WO tidak dapat diajukan oleh tim tanpa kode.')->assertSee('Tanpa kode: POSKO, ROW, HARSUS.')
            ->assertSee('0/1 tim punya akun aktif ber-role POSKO');
        $this->assertSame('partial', $page->viewData('readiness')['state']);
        $this->actingAs($admin)->getJson('/admin/dashboard')->assertOk()->assertJsonMissingPath('readiness');
    }

    public function test_state_is_live_only_when_every_prerequisite_is_met(): void
    {
        config(['pasila.opener.enabled' => true]);
        foreach (array_keys(ReferenceCode::CATEGORIES) as $category) {
            ReferenceCode::create(['category' => $category, 'code' => 'K_'.$category, 'label' => 'Kode '.$category, 'is_active' => true]);
        }
        $posko = Posko::query()->create(['kode_posko' => 'PUGUNG', 'nama_posko' => 'PUGUNG', 'is_active' => true]);
        foreach (OperationalReadiness::FIELD_ROLES as $role) {
            FieldTeam::create(['code' => 'T_'.$role, 'name' => 'Tim '.$role, 'role' => $role, 'posko_id' => $role === 'POSKO' ? $posko->id : null, 'is_active' => true]);
        }
        foreach (FieldTeam::query()->where('is_active', true)->whereIn('role', OperationalReadiness::FIELD_ROLES)->get() as $i => $team) {
            FieldPersonnel::create(['field_team_id' => $team->id, 'name' => 'Petugas '.$i, 'is_active' => true]);
            User::factory()->create(['role' => $team->role, 'field_team_id' => $team->id, 'username' => 'akun_'.$i, 'is_active' => true]);
        }

        $this->assertSame('live', app(OperationalReadiness::class)->check()['state']);

        $this->assertTrue(app(OperationalReadiness::class)->check()['config_complete']);
        $this->actingAs(User::factory()->admin()->create())->get('/admin/dashboard')->assertOk()
            ->assertSee('bukan bukti alur kerja sudah teruji di lapangan');

        // A code scoped to INSPEKSI does not satisfy PASILA (validated with role POSKO).
        ReferenceCode::query()->where('category', ReferenceCode::CATEGORY_PASILA_FINDING)->update(['role_scope' => 'INSPEKSI']);
        $result = app(OperationalReadiness::class)->check();
        $this->assertSame(['codes.'.ReferenceCode::CATEGORY_PASILA_FINDING], collect($result['items'])->reject(fn ($i) => $i['ok'])->pluck('key')->values()->all());
        ReferenceCode::query()->where('category', ReferenceCode::CATEGORY_PASILA_FINDING)->update(['role_scope' => 'POSKO']);

        // An account whose role differs from its team role is not counted.
        User::query()->where('field_team_id', FieldTeam::query()->where('role', 'ROW')->value('id'))->update(['role' => 'HARSUS']);
        $this->assertSame(['accounts.ROW'], collect(app(OperationalReadiness::class)->check()['items'])->reject(fn ($i) => $i['ok'])->pluck('key')->values()->all());
        User::query()->where('field_team_id', FieldTeam::query()->where('role', 'ROW')->value('id'))->update(['role' => 'ROW']);

        // Manual-only PASILA flag is enough for the Admin button.
        config(['pasila.opener.enabled' => false, 'pasila.opener.manual_enabled' => true]);
        $this->assertSame('live', app(OperationalReadiness::class)->check()['state']);

        ReferenceCode::query()->where('category', ReferenceCode::CATEGORY_ESCALATION_REASON)->update(['is_active' => false]);
        $result = app(OperationalReadiness::class)->check();
        $this->assertSame('partial', $result['state']);
        $this->assertSame(['codes.'.ReferenceCode::CATEGORY_ESCALATION_REASON], collect($result['items'])->reject(fn ($i) => $i['ok'])->pluck('key')->values()->all());
    }
}
