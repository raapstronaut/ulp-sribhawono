<?php

namespace Tests\Feature\Operations;

use App\Models\AuditLog;
use App\Models\FieldTeam;
use App\Models\P0Item;
use App\Models\PasilaFinding;
use App\Models\PasilaFindingMedia;
use App\Models\PasilaSession;
use App\Models\Posko;
use App\Models\ReferenceCode;
use App\Models\User;
use App\Models\WorkOrderLocationTarget;
use App\Models\WorkOrderReport;
use App\Services\Pasila\P0Service;
use App\Services\Pasila\PasilaShiftOpener;
use App\Services\ShiftService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/**
 * GET /api/v1/mobile/pasila/{session}/findings/by-client-request-id/{key}: rekonsiliasi temuan
 * PASILA. Read-only; cakupan = sesi Posko tim (sama dengan GET /pasila/{id}).
 */
class PasilaFindingReconciliationApiTest extends OperationsTestCase
{
    private User $account;

    private PasilaSession $session;

    private PasilaSession $otherPoskoSession;

    private FieldTeam $otherPoskoTeam;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::create(2026, 10, 29, 9, 0, 0, ShiftService::TIMEZONE));
        config(['pasila.opener.enabled' => true]);
        $other = Posko::create(['kode_posko' => 'WAY JEPARA', 'nama_posko' => 'WAY JEPARA']);
        $this->otherPoskoTeam = FieldTeam::create(['code' => 'POSKO-WJ', 'name' => 'Tim Way Jepara', 'role' => 'POSKO', 'posko_id' => $other->id]);
        $this->otherPoskoTeam->personnel()->create(['name' => 'Wati Jepara']);
        foreach ([['REOG', 'LBSM GUNUNG MAS', 'PUGUNG'], ['REOG', 'REC BRAJA DEWA', 'WAY JEPARA']] as $i => [$p, $s, $k]) {
            DB::table('section_pic_source_rows')->insert(['penyulang_raw' => $p, 'pemutus_raw' => $s, 'posko_pic_raw' => $k, 'source_row_number' => $i + 2, 'created_at' => now(), 'updated_at' => now()]);
        }
        ReferenceCode::create(['category' => ReferenceCode::CATEGORY_PASILA_FINDING, 'code' => 'POHON_DEKAT_JTM', 'label' => 'Pohon dekat JTM']);
        $this->seedGeneratorReadinessForCurrentShift();
        app(PasilaShiftOpener::class)->openCurrent(PasilaSession::TRIGGER_CLI);
        $this->session = PasilaSession::query()->where('posko_id', $this->posko->id)->sole();
        $this->otherPoskoSession = PasilaSession::query()->where('posko_id', $other->id)->sole();
        $this->account = $this->fieldAccount($this->poskoTeam, 'posko_pugung_hp');
        config(['pasila.opener.enabled' => false]);
    }

    private function as(User $user): static
    {
        auth()->forgetGuards();

        return $this->withToken($user->createToken('HP', ['field'])->plainTextToken)->withHeader('Accept', 'application/json');
    }

    private function url(PasilaSession|string $session, string $key): string
    {
        return '/api/v1/mobile/pasila/'.($session instanceof PasilaSession ? $session->id : $session).'/findings/by-client-request-id/'.$key;
    }

    private function lookup(User $user, PasilaSession|string $session, string $key): TestResponse
    {
        return $this->as($user)->getJson($this->url($session, $key));
    }

    private function finding(User $user, PasilaSession $session, string $key, ?FieldTeam $team = null): TestResponse
    {
        return $this->as($user)->post("/api/v1/mobile/pasila/{$session->id}/findings", [
            'client_request_id' => $key, 'finding_code' => 'POHON_DEKAT_JTM', 'description' => 'Ranting bambu menyentuh JTM',
            'latitude' => -5.2001, 'longitude' => 105.7001, 'occurred_at' => '2026-10-29T08:45:00+07:00',
            'personnel_ids' => [($team ?? $this->poskoTeam)->personnel()->first()->id],
            'photos' => [$this->photo('a.jpg'), $this->photo('b.jpg')],
        ]);
    }

    /** @return array<int, int> */
    private function counts(): array
    {
        return [
            PasilaFinding::query()->count(), PasilaFindingMedia::query()->count(), P0Item::query()->count(),
            DB::table('pasila_closures')->count(), DB::table('pasila_nil_reports')->count(), AuditLog::query()->count(),
            count(Storage::disk('local')->allFiles()),
        ];
    }

    public function test_owner_finds_finding_with_minimal_reconciliation_data(): void
    {
        $created = $this->finding($this->account, $this->session, 'psl-1')->assertCreated();

        $this->lookup($this->account, $this->session, 'psl-1')->assertOk()
            ->assertExactJsonStructure([
                'data' => ['client_request_id', 'submission_status', 'finding_id', 'sequence', 'finding_code', 'occurred_at', 'received_at',
                    'photo_count', 'status', 'status_label', 'pasila_session' => ['id', 'code', 'status'], 'follow_ups'],
                'meta' => ['server_time'],
            ])
            ->assertJsonPath('data.submission_status', 'DITERIMA')
            ->assertJsonPath('data.finding_id', $created->json('data.id'))
            ->assertJsonPath('data.received_at', $created->json('data.received_at'))
            ->assertJsonPath('data.photo_count', 2)
            ->assertJsonPath('data.status', PasilaFinding::STATUS_TERCATAT)
            ->assertJsonPath('data.follow_ups', []);
    }

    public function test_lookup_works_after_session_is_closed_and_shows_visible_p0_follow_up(): void
    {
        $this->finding($this->account, $this->session, 'psl-tutup')->assertCreated();
        $finding = PasilaFinding::query()->sole();
        $this->as($this->account)->postJson("/api/v1/mobile/pasila/{$this->session->id}/close", [
            'client_request_id' => 'close-1', 'occurred_at' => '2026-10-29T08:50:00+07:00', 'personnel_ids' => [$this->poskoPerson->id],
        ])->assertCreated();
        $sessionStatus = $this->session->fresh()->status;

        $this->lookup($this->account, $this->session, 'psl-tutup')->assertOk()->assertJsonPath('data.pasila_session.status', $sessionStatus);

        // Status tindak lanjut berubah: Admin membuat P0 dari temuan ini.
        $p0 = app(P0Service::class)->createManual($this->session->fresh(), $this->admin, [
            'source_type' => P0Item::SOURCE_PASILA_FINDING, 'source_id' => $finding->id,
            'description' => 'Pangkas bambu dekat JTM', 'work_date' => '2026-10-29', 'shift_code' => 'A',
        ]);
        $this->lookup($this->account, $this->session, 'psl-tutup')->assertOk()
            ->assertJsonCount(1, 'data.follow_ups')
            ->assertJsonPath('data.follow_ups.0.p0_id', $p0->id)
            ->assertJsonPath('data.follow_ups.0.p0_code', $p0->code)
            ->assertJsonPath('data.follow_ups.0.stage', $p0->fresh()->stage())
            ->assertJsonPath('data.follow_ups.0.work_order_id', $p0->work_order_id)
            ->assertJsonPath('data.submission_status', 'DITERIMA');
        $this->assertSame($sessionStatus, $this->session->fresh()->status);
    }

    public function test_follow_ups_hide_p0_awaiting_acc_or_rejected_and_list_every_visible_p0(): void
    {
        $this->finding($this->account, $this->session, 'psl-p0')->assertCreated();
        $finding = PasilaFinding::query()->sole();
        $service = app(P0Service::class);

        // Usulan SYSTEM menunggu ACC bukan pekerjaan dan tidak terlihat di GET /p0.
        $proposal = $service->proposeSystem($this->session, P0Item::SOURCE_PASILA_FINDING, $finding->id, 'Pangkas ranting bambu yang menyentuh JTM', []);
        $this->assertSame(P0Item::APPROVAL_MENUNGGU, $proposal->approval_status);
        $this->lookup($this->account, $this->session, 'psl-p0')->assertOk()->assertJsonPath('data.follow_ups', []);
        $this->as($this->account)->getJson('/api/v1/mobile/p0')->assertOk()->assertJsonMissing(['id' => $proposal->id]);

        // Ditolak lalu diganti P0 manual: hanya pengganti yang terlihat.
        $this->travel(1)->minutes();
        $service->reject($proposal, $this->admin, 'Uraian usulan kurang tepat sasaran');
        $replacement = $service->createManual($this->session->fresh(), $this->admin, [
            'source_type' => P0Item::SOURCE_PASILA_FINDING, 'source_id' => $finding->id, 'replaces_p0_item_id' => $proposal->id,
            'description' => 'Pangkas bambu dekat JTM', 'work_date' => '2026-10-29', 'shift_code' => 'A',
        ]);
        $this->lookup($this->account, $this->session, 'psl-p0')->assertOk()
            ->assertJsonCount(1, 'data.follow_ups')->assertJsonPath('data.follow_ups.0.p0_id', $replacement->id);

        // Skema tidak membatasi satu P0 per temuan (pasila_finding_id tidak unik; hanya P0 yang
        // sedang berjalan dibatasi active_source_key). Bila lebih dari satu P0 terlihat, semuanya
        // dikembalikan berurutan, bukan satu record yang dipilih sembarang.
        $replacement->forceFill(['active_source_key' => null])->save();
        WorkOrderLocationTarget::query()->where('work_order_id', $replacement->work_order_id)->update(['active_target_key' => null]);
        $this->travel(1)->minutes();
        $second = $service->createManual($this->session->fresh(), $this->admin, [
            'source_type' => P0Item::SOURCE_PASILA_FINDING, 'source_id' => $finding->id,
            'description' => 'Pangkas ulang bambu dekat JTM', 'work_date' => '2026-10-29', 'shift_code' => 'A',
        ]);
        $this->lookup($this->account, $this->session, 'psl-p0')->assertOk()
            ->assertJsonCount(2, 'data.follow_ups')
            ->assertJsonPath('data.follow_ups.0.p0_id', $replacement->id)
            ->assertJsonPath('data.follow_ups.1.p0_id', $second->id);
    }

    public function test_p0_work_order_report_lookup_still_requires_admin_verification(): void
    {
        $this->finding($this->account, $this->session, 'psl-p0-wo')->assertCreated();
        $p0 = app(P0Service::class)->createManual($this->session->fresh(), $this->admin, [
            'source_type' => P0Item::SOURCE_PASILA_FINDING, 'source_id' => PasilaFinding::query()->sole()->id,
            'description' => 'Pangkas bambu dekat JTM', 'work_date' => '2026-10-29', 'shift_code' => 'A',
        ]);
        $wo = $p0->workOrder;
        $this->as($this->account)->postJson("/api/v1/mobile/work-orders/{$wo->id}/start")->assertOk();
        $this->as($this->account)->post("/api/v1/mobile/work-orders/{$wo->id}/reports", [
            'client_request_id' => 'p0-rpt-1', 'report_type' => WorkOrderReport::TYPE_PEKERJAAN_SELESAI, 'notes' => 'Ranting dipangkas',
            'latitude' => -5.2001, 'longitude' => 105.7001, 'personnel_ids' => [$this->poskoPerson->id],
            'photos_before' => [$this->photo('before.jpg')], 'photos_after' => [$this->photo('after.jpg')], 'photos_evidence' => [$this->photo('e.jpg')],
        ])->assertCreated();
        $before = $this->counts();

        // Jalur laporan WO P0 diuji langsung: diterima, tetapi tetap menunggu verifikasi Admin.
        $url = "/api/v1/mobile/work-orders/{$wo->id}/reports/by-client-request-id/p0-rpt-1";
        $this->as($this->account)->getJson($url)->assertOk()
            ->assertJsonPath('data.submission_status', 'DITERIMA')
            ->assertJsonPath('data.verification_status', WorkOrderReport::VERIFICATION_MENUNGGU)
            ->assertJsonPath('data.work_order.status', 'MENUNGGU_VERIFIKASI')
            ->assertJsonPath('data.photo_counts', ['before' => 1, 'after' => 2, 'total' => 3]);
        $this->assertSame(P0Item::STAGE_MENUNGGU_VERIFIKASI, $p0->fresh()->stage());
        $this->lookup($this->account, $this->session, 'psl-p0-wo')->assertOk()->assertJsonPath('data.follow_ups.0.stage', P0Item::STAGE_MENUNGGU_VERIFIKASI);

        // Tim lain (bukan Posko pemilik) tidak melihat WO P0 ini: 404 yang sama dengan WO tak ada.
        foreach ([$this->harsusTeam, $this->inspeksiTeam] as $team) {
            $this->as($this->fieldAccount($team, 'p0_'.strtolower($team->role)))->getJson($url)->assertNotFound()->assertJsonPath('message', 'WO tidak ditemukan.');
        }
        $this->assertSame($before, $this->counts());
    }

    public function test_keys_of_other_sessions_other_posko_and_unknown_keys_get_identical_404(): void
    {
        $otherAccount = $this->fieldAccount($this->otherPoskoTeam, 'posko_wj_hp');
        $this->finding($otherAccount, $this->otherPoskoSession, 'psl-wj', $this->otherPoskoTeam)->assertCreated();
        $this->finding($this->account, $this->session, 'psl-pugung')->assertCreated();
        // Sesi lain milik Posko yang sama: shift berikutnya dibuka lewat opener yang ada.
        $this->travelTo(Carbon::create(2026, 10, 29, 17, 0, 0, ShiftService::TIMEZONE));
        config(['pasila.opener.enabled' => true]);
        $this->seedGeneratorReadinessForCurrentShift();
        app(PasilaShiftOpener::class)->openCurrent(PasilaSession::TRIGGER_CLI);
        config(['pasila.opener.enabled' => false]);
        $previousSession = PasilaSession::query()->where('posko_id', $this->posko->id)->whereKeyNot($this->session->id)->sole();

        $unknown = $this->lookup($this->account, $this->session, 'psl-tidak-ada')->assertNotFound()->json();
        // Kunci milik sesi lain pada Posko yang sama.
        $this->assertSame($unknown, $this->lookup($this->account, $previousSession, 'psl-pugung')->assertNotFound()->json());
        // Kunci milik Posko lain: lewat sesi sendiri (kunci tak terlihat) maupun sesi Posko lain (sesi tak terlihat).
        $this->assertSame($unknown, $this->lookup($this->account, $this->session, 'psl-wj')->assertNotFound()->json());
        $this->assertSame('Sesi PASILA tidak ditemukan untuk Posko tim ini.', $this->lookup($this->account, $this->otherPoskoSession, 'psl-wj')->assertNotFound()->json('message'));
        $this->assertSame(['message'], array_keys($unknown));
    }

    public function test_non_posko_roles_inactive_accounts_and_tokens(): void
    {
        $this->finding($this->account, $this->session, 'psl-auth')->assertCreated();
        foreach ([$this->harsusTeam, $this->rowTeam, $this->inspeksiTeam] as $team) {
            $this->lookup($this->fieldAccount($team, 'akun_'.strtolower($team->role)), $this->session, 'psl-auth')->assertForbidden()->assertJsonMissingPath('data');
        }

        $token = $this->account->createToken('HP', ['field'])->plainTextToken;
        auth()->forgetGuards();
        $this->flushHeaders()->getJson($this->url($this->session, 'psl-auth'))->assertUnauthorized();
        $this->withToken('1|palsu')->getJson($this->url($this->session, 'psl-auth'))->assertUnauthorized();

        $this->account->forceFill(['is_active' => false])->save();
        auth()->forgetGuards();
        $this->flushHeaders()->withToken($token)->getJson($this->url($this->session, 'psl-auth'))->assertForbidden();
        $this->account->forceFill(['is_active' => true])->save();
        $this->poskoTeam->forceFill(['is_active' => false])->save();
        auth()->forgetGuards();
        $this->flushHeaders()->withToken($token)->getJson($this->url($this->session, 'psl-auth'))->assertForbidden();
    }

    public function test_invalid_format_is_422_and_invalid_session_id_is_404(): void
    {
        foreach ([str_repeat('a', 65), '%20%20'] as $bad) {
            $this->lookup($this->account, $this->session, $bad)->assertUnprocessable()->assertJsonValidationErrors('client_request_id');
        }
        $this->lookup($this->account, 'bukan-uuid', 'psl-1')->assertNotFound();
    }

    public function test_replay_then_repeated_lookups_write_nothing(): void
    {
        $photos = [$this->photo('x.jpg')];
        $payload = fn () => [
            'client_request_id' => 'psl-replay', 'finding_code' => 'POHON_DEKAT_JTM', 'description' => 'Ranting bambu menyentuh JTM',
            'latitude' => -5.2001, 'longitude' => 105.7001, 'occurred_at' => '2026-10-29T08:45:00+07:00',
            'personnel_ids' => [$this->poskoPerson->id], 'photos' => $photos,
        ];
        $first = $this->as($this->account)->post("/api/v1/mobile/pasila/{$this->session->id}/findings", $payload())->assertCreated();
        $this->as($this->account)->post("/api/v1/mobile/pasila/{$this->session->id}/findings", $payload())->assertCreated()->assertJsonPath('meta.idempotent_replay', true);
        $before = $this->counts();
        $session = $this->session->fresh()->only(['status', 'updated_at']);

        for ($i = 0; $i < 5; $i++) {
            $this->lookup($this->account, $this->session, 'psl-replay')->assertOk()->assertJsonPath('data.finding_id', $first->json('data.id'));
            $this->lookup($this->account, $this->session, 'psl-belum')->assertNotFound();
        }

        $this->assertSame($before, $this->counts());
        $this->assertEquals($session, $this->session->fresh()->only(['status', 'updated_at']));
    }

    public function test_routes_do_not_conflict_and_existing_pasila_endpoints_still_work(): void
    {
        $id = $this->session->id;
        $match = fn (string $method, string $uri) => Route::getRoutes()->match(request()->create($uri, $method))->getName();
        $this->assertSame('api.mobile.pasila.findings.by-client-request-id', $match('GET', "/api/v1/mobile/pasila/{$id}/findings/by-client-request-id/x"));
        $this->assertSame('api.mobile.pasila.findings.store', $match('POST', "/api/v1/mobile/pasila/{$id}/findings"));
        $this->assertSame('api.mobile.pasila.show', $match('GET', "/api/v1/mobile/pasila/{$id}"));

        $this->finding($this->account, $this->session, 'psl-compat')->assertCreated()->assertJsonPath('meta.idempotent_replay', false);
        $this->as($this->account)->getJson("/api/v1/mobile/pasila/{$id}")->assertOk()->assertJsonPath('data.finding_count', 1);
        $this->as($this->account)->postJson($this->url($this->session, 'psl-compat'))->assertStatus(405);
    }
}
