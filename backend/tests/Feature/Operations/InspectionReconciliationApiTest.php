<?php

namespace Tests\Feature\Operations;

use App\Models\AuditLog;
use App\Models\FieldTeam;
use App\Models\Inspection;
use App\Models\InspectionFinding;
use App\Models\InspectionFindingMedia;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/**
 * GET /api/v1/mobile/inspections/by-client-request-id/{id}: rekonsiliasi kiriman INSPEKSI setelah
 * timeout. Hanya membaca kunjungan tim sendiri yang sudah ter-commit; tidak membuat/mengubah apa pun.
 */
class InspectionReconciliationApiTest extends OperationsTestCase
{
    private const URL = '/api/v1/mobile/inspections/by-client-request-id/';

    private User $inspector;

    protected function setUp(): void
    {
        parent::setUp();
        $this->inspector = $this->fieldAccount($this->inspeksiTeam, 'inspeksi_hp');
    }

    private function as(User $user): static
    {
        auth()->forgetGuards();

        return $this->withToken($user->createToken('HP', ['field'])->plainTextToken)->withHeader('Accept', 'application/json');
    }

    /** @param  array<string, mixed>  $overrides */
    private function submit(string $clientRequestId, ?User $account = null, ?FieldTeam $team = null, array $overrides = []): TestResponse
    {
        $team ??= $this->inspeksiTeam;

        return $this->as($account ?? $this->inspector)->post('/api/v1/mobile/inspections', $overrides + [
            'client_request_id' => $clientRequestId,
            'penyulang_id' => $this->penyulang->id,
            'visited_at' => '2026-10-28 08:00:00',
            'latitude' => -5.2, 'longitude' => 105.7,
            'personnel_ids' => [$team->personnel()->first()->id],
            'findings' => [[
                'finding_code' => 'POHON_DEKAT', 'description' => 'Pohon condong ke JTM',
                'latitude' => -5.21, 'longitude' => 105.71, 'photos' => [$this->photo(), $this->photo('dua.jpg')],
            ]],
        ]);
    }

    private function lookup(string $clientRequestId, ?User $account = null): TestResponse
    {
        return $this->as($account ?? $this->inspector)->getJson(self::URL.$clientRequestId);
    }

    /** @return array<int, int> */
    private function counts(): array
    {
        return [
            Inspection::query()->count(), InspectionFinding::query()->count(), InspectionFindingMedia::query()->count(),
            AuditLog::query()->count(), count(Storage::disk('local')->allFiles()),
        ];
    }

    private function otherInspeksiTeam(): array
    {
        $team = FieldTeam::create(['code' => 'INSPEKSI-2', 'name' => 'Tim Inspeksi 2', 'role' => 'INSPEKSI']);
        $team->personnel()->create(['name' => 'Dodi Inspeksi']);

        return [$team, $this->fieldAccount($team, 'inspeksi_lain')];
    }

    public function test_owner_finds_committed_visit_with_minimal_reconciliation_data(): void
    {
        $key = '7f3c1d2e-4b5a-4c6d-8e9f-0a1b2c3d4e5f';
        $created = $this->submit($key)->assertCreated();

        $this->lookup($key)->assertOk()
            ->assertExactJsonStructure([
                'data' => ['client_request_id', 'submission_status', 'id', 'code', 'visited_at', 'received_at', 'has_finding', 'finding_count',
                    'findings_by_validation_status' => ['MENUNGGU_VALIDASI', 'DISETUJUI', 'DITOLAK'],
                    'findings' => [['id', 'finding_code', 'validation_status', 'photo_count']]],
                'meta' => ['server_time'],
            ])
            ->assertJsonPath('data.client_request_id', $key)
            ->assertJsonPath('data.submission_status', 'DITERIMA')
            ->assertJsonPath('data.id', $created->json('data.id'))
            ->assertJsonPath('data.code', $created->json('data.code'))
            ->assertJsonPath('data.findings.0.id', $created->json('data.findings.0.id'))
            ->assertJsonPath('data.findings.0.validation_status', 'MENUNGGU_VALIDASI')
            ->assertJsonPath('data.findings.0.photo_count', 2)
            ->assertJsonPath('data.findings_by_validation_status.MENUNGGU_VALIDASI', 1)
            ->assertJsonPath('data.received_at', Inspection::query()->sole()->created_at->toIso8601String());
    }

    public function test_lookup_needs_no_photos_or_payload_so_it_works_after_local_draft_photos_are_gone(): void
    {
        $this->submit('ins-hilang-foto')->assertCreated();

        // HP kehilangan foto draf: tidak ada body/multipart, server tetap mengonfirmasi foto yang SUDAH diterima.
        $this->as($this->inspector)->getJson(self::URL.'ins-hilang-foto')
            ->assertOk()->assertJsonPath('data.findings.0.photo_count', 2)->assertJsonPath('data.submission_status', 'DITERIMA');
    }

    public function test_lookup_after_submit_and_replay_returns_the_same_single_visit(): void
    {
        $first = $this->submit('ins-replay')->assertCreated();
        $this->submit('ins-replay')->assertCreated()->assertJsonPath('meta.idempotent_replay', true);

        $this->lookup('ins-replay')->assertOk()->assertJsonPath('data.id', $first->json('data.id'));
        $this->assertSame(1, Inspection::query()->count());
    }

    public function test_lookup_reflects_admin_validation_but_submission_status_stays_accepted_not_validated(): void
    {
        $this->submit('ins-validasi')->assertCreated();
        $finding = InspectionFinding::query()->sole();

        $this->actingAs($this->admin)->post(route('admin.inspeksi.findings.approve', $finding))->assertSessionHasNoErrors();
        $this->lookup('ins-validasi')->assertOk()
            ->assertJsonPath('data.submission_status', 'DITERIMA')
            ->assertJsonPath('data.findings.0.validation_status', 'DISETUJUI')
            ->assertJsonPath('data.findings_by_validation_status', ['MENUNGGU_VALIDASI' => 0, 'DISETUJUI' => 1, 'DITOLAK' => 0]);

        $this->submit('ins-tolak', overrides: ['visited_at' => '2026-10-28 08:05:00'])->assertCreated();
        $rejected = Inspection::query()->where('client_request_id', 'ins-tolak')->sole()->findings()->sole();
        $this->actingAs($this->admin)->post(route('admin.inspeksi.findings.reject', $rejected), ['review_note' => 'Sudah ditangani'])->assertSessionHasNoErrors();
        $this->lookup('ins-tolak')->assertOk()->assertJsonPath('data.findings.0.validation_status', 'DITOLAK');
    }

    public function test_unknown_id_and_other_teams_id_return_identical_404_without_leaking_existence(): void
    {
        [$otherTeam, $otherAccount] = $this->otherInspeksiTeam();
        $this->submit('ins-milik-tim-lain', $otherAccount, $otherTeam)->assertCreated();
        $this->lookup('ins-milik-tim-lain', $otherAccount)->assertOk();

        $missing = $this->lookup('ins-tidak-pernah-ada')->assertNotFound();
        $foreign = $this->lookup('ins-milik-tim-lain')->assertNotFound();

        $this->assertSame($missing->json(), $foreign->json());
        $this->assertSame(['message'], array_keys($foreign->json()));
        $this->assertStringNotContainsString('INSPEKSI-2', $foreign->getContent());
    }

    public function test_lookup_is_team_scoped_so_another_account_of_the_same_team_sees_it(): void
    {
        $created = $this->submit('ins-satu-tim')->assertCreated();
        $teammate = $this->fieldAccount($this->inspeksiTeam, 'inspeksi_hp_kedua');

        // Cakupan = tim (sama dengan GET /inspections). Pemisahan draf per akun adalah urusan HP.
        $this->lookup('ins-satu-tim', $teammate)->assertOk()->assertJsonPath('data.id', $created->json('data.id'));
    }

    public function test_client_request_id_collision_across_teams_stays_scoped_and_creates_nothing(): void
    {
        [$otherTeam, $otherAccount] = $this->otherInspeksiTeam();
        $this->submit('ins-tabrakan', $otherAccount, $otherTeam)->assertCreated();
        $before = $this->counts();

        // Kunci sama dari tim ini: POST ditolak oleh mekanisme idempotensi yang ada, bukan replay.
        $this->submit('ins-tabrakan')->assertUnprocessable()->assertJsonValidationErrors('client_request_id');
        $this->lookup('ins-tabrakan')->assertNotFound();

        $this->assertSame($before[0], Inspection::query()->count());
        $this->assertSame($otherTeam->id, Inspection::query()->where('client_request_id', 'ins-tabrakan')->value('field_team_id'));
    }

    public function test_other_field_roles_are_forbidden(): void
    {
        $this->submit('ins-peran')->assertCreated();

        foreach ([$this->poskoTeam, $this->harsusTeam, $this->rowTeam] as $team) {
            $this->lookup('ins-peran', $this->fieldAccount($team, 'akun_'.strtolower($team->role)))->assertForbidden()->assertJsonMissingPath('data');
        }
    }

    public function test_inactive_account_or_team_is_forbidden(): void
    {
        $this->submit('ins-nonaktif')->assertCreated();
        $token = $this->inspector->createToken('HP', ['field'])->plainTextToken;

        $this->inspector->forceFill(['is_active' => false])->save();
        auth()->forgetGuards();
        $this->withToken($token)->getJson(self::URL.'ins-nonaktif')->assertForbidden()->assertJsonMissingPath('data');

        $this->inspector->forceFill(['is_active' => true])->save();
        $this->inspeksiTeam->forceFill(['is_active' => false])->save();
        auth()->forgetGuards();
        $this->withToken($token)->getJson(self::URL.'ins-nonaktif')->assertForbidden()->assertJsonMissingPath('data');
    }

    public function test_missing_or_invalid_token_is_unauthorized(): void
    {
        $this->submit('ins-token')->assertCreated();
        auth()->forgetGuards();

        $this->flushHeaders()->getJson(self::URL.'ins-token')->assertUnauthorized();
        $this->withToken('1|token-palsu-tidak-valid')->getJson(self::URL.'ins-token')->assertUnauthorized();
    }

    public function test_get_accepts_every_key_that_post_accepts_and_rejects_the_rest_with_422(): void
    {
        // Aturan GET = aturan POST (required|string|max:64): kunci di luar format saran tetap dapat dicari.
        foreach (['kunci*bintang', '-mulai-tanda', 'spasi di tengah'] as $key) {
            $this->submit($key)->assertCreated();
            $this->lookup(rawurlencode($key))->assertOk()->assertJsonPath('data.client_request_id', $key);
        }
        // Spasi tepi dinormalkan seperti TrimStrings pada body POST.
        $this->lookup('%20kunci*bintang%20')->assertOk()->assertJsonPath('data.client_request_id', 'kunci*bintang');

        foreach ([str_repeat('a', 65), '%20%20'] as $bad) {
            $this->lookup($bad)->assertUnprocessable()->assertJsonValidationErrors('client_request_id');
        }
        $this->lookup(str_repeat('a', 64))->assertNotFound(); // panjang maksimum masih sah
    }

    public function test_repeated_lookups_create_or_change_nothing(): void
    {
        $this->submit('ins-baca')->assertCreated();
        $inspection = Inspection::query()->sole();
        $before = $this->counts();

        for ($i = 0; $i < 5; $i++) {
            $this->lookup('ins-baca')->assertOk();
            $this->lookup('ins-tidak-ada')->assertNotFound();
        }

        $this->assertSame($before, $this->counts());
        $this->assertSame($inspection->updated_at->toIso8601String(), $inspection->fresh()->updated_at->toIso8601String());
        $this->assertSame('MENUNGGU_VALIDASI', $inspection->findings()->sole()->validation_status);
    }

    public function test_routes_do_not_conflict_and_existing_inspection_endpoints_still_work(): void
    {
        $match = fn (string $method, string $uri) => Route::getRoutes()->match(request()->create($uri, $method))->getName();
        $this->assertSame('api.mobile.inspections.by-client-request-id', $match('GET', '/api/v1/mobile/inspections/by-client-request-id/abc'));
        $this->assertSame('api.mobile.inspections.index', $match('GET', '/api/v1/mobile/inspections'));
        $this->assertSame('api.mobile.inspections.store', $match('POST', '/api/v1/mobile/inspections'));
        $this->assertSame(url(self::URL.'abc'), route('api.mobile.inspections.by-client-request-id', 'abc'));

        $this->submit('ins-daftar')->assertCreated();
        $this->as($this->inspector)->getJson('/api/v1/mobile/inspections')->assertOk()->assertJsonPath('data.0.finding_count', 1);
        $this->as($this->inspector)->postJson(self::URL.'ins-daftar')->assertStatus(405);
    }
}
