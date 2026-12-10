<?php

namespace Tests\Feature\Operations;

use App\Enums\WorkOrderStatus;
use App\Models\AuditLog;
use App\Models\FieldTeam;
use App\Models\Inspection;
use App\Models\InspectionFinding;
use App\Models\Posko;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderMedia;
use App\Models\WorkOrderReport;
use App\Models\WorkOrderStatusLog;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/**
 * GET /api/v1/mobile/work-orders/{wo}/reports/by-client-request-id/{key}: rekonsiliasi laporan WO
 * (APKUK, ROW, HARSUS; P0 memakai jalur yang sama). Read-only, cakupan = FieldWorkScope.
 */
class WorkOrderReportReconciliationApiTest extends OperationsTestCase
{
    private User $poskoAccount;

    protected function setUp(): void
    {
        parent::setUp();
        $this->poskoAccount = $this->fieldAccount($this->poskoTeam, 'posko_hp');
    }

    private function as(User $user): static
    {
        auth()->forgetGuards();

        return $this->withToken($user->createToken('HP', ['field'])->plainTextToken)->withHeader('Accept', 'application/json');
    }

    private function url(WorkOrder|string $wo, string $key): string
    {
        return '/api/v1/mobile/work-orders/'.($wo instanceof WorkOrder ? $wo->id : $wo).'/reports/by-client-request-id/'.$key;
    }

    private function lookup(User $user, WorkOrder|string $wo, string $key): TestResponse
    {
        return $this->as($user)->getJson($this->url($wo, $key));
    }

    /** @param  array<string, mixed>  $overrides */
    private function report(User $user, WorkOrder $wo, string $key, array $overrides = []): TestResponse
    {
        $person = FieldTeam::query()->findOrFail($user->field_team_id)->personnel()->first();

        return $this->as($user)->post("/api/v1/mobile/work-orders/{$wo->id}/reports", $overrides + [
            'client_request_id' => $key,
            'report_type' => $wo->isApkuk() ? WorkOrderReport::TYPE_PEMASANGAN_SELESAI : WorkOrderReport::TYPE_PEKERJAAN_SELESAI,
            'installed_quantity' => $wo->isApkuk() ? 3 : null,
            'latitude' => -5.2, 'longitude' => 105.7, 'personnel_ids' => [$person->id],
            'photos_before' => [$this->photo('b1.jpg'), $this->photo('b2.jpg')],
            'photos_after' => [$this->photo('a1.jpg')],
            'photos_evidence' => [$this->photo('e1.jpg')],
        ]);
    }

    /** WO tindak lanjut ROW/HARSUS lewat jalur Admin yang sudah ada (ACC temuan INSPEKSI). */
    private function followUpWorkOrder(string $teamType, FieldTeam $team): WorkOrder
    {
        $finding = $teamType === WorkOrder::TEAM_HARSUS
            ? ['finding_code' => 'POHON_DEKAT', 'description' => 'Isolator retak', 'keypoint_id' => $this->keypoint(['nama' => 'LBS UJI '.uniqid(), 'jenis' => 'LBS'])]
            : ['finding_code' => 'POHON_DEKAT', 'description' => 'Bambu menyentuh kabel', 'latitude' => '-5.25', 'longitude' => '105.75'];
        $this->actingAs($this->admin)->post(route('admin.inspeksi.store'), [
            'field_team_id' => $this->inspeksiTeam->id, 'penyulang_id' => $this->penyulang->id, 'visited_at' => '2026-10-28T08:15',
            'personnel_ids' => [$this->inspeksiTeam->personnel()->first()->id], 'findings' => [$finding],
        ])->assertSessionHasNoErrors();
        $record = Inspection::query()->latest('created_at')->latest('id')->first()->findings()->sole();
        $work = $teamType === WorkOrder::TEAM_HARSUS ? 'HARSUS|PEKERJAAN_KHUSUS' : 'ROW|RABAS';
        $this->actingAs($this->admin)->post(route('admin.inspeksi.findings.approve', $record), [
            'follow_up' => $work, 'field_team_id' => $team->id, 'work_date' => '2026-10-28', 'due_date' => '2026-10-29',
        ])->assertSessionHasNoErrors();
        auth()->forgetGuards();

        return WorkOrder::query()->findOrFail(InspectionFinding::query()->findOrFail($record->id)->follow_up_work_order_id);
    }

    /** @return array<int, int> */
    private function counts(): array
    {
        return [
            WorkOrderReport::query()->count(), WorkOrderMedia::query()->count(), WorkOrderStatusLog::query()->count(),
            AuditLog::query()->count(), count(Storage::disk('local')->allFiles()),
        ];
    }

    public function test_posko_apkuk_report_lookup_returns_acceptance_separately_from_work_order_status(): void
    {
        $wo = $this->createApkukWorkOrder($this->apkuk());
        $created = $this->report($this->poskoAccount, $wo, 'rpt-apkuk-1')->assertCreated();

        $this->lookup($this->poskoAccount, $wo, 'rpt-apkuk-1')->assertOk()
            ->assertExactJsonStructure([
                'data' => ['client_request_id', 'submission_status', 'report_id', 'report_type', 'verification_status', 'received_at',
                    'photo_counts' => ['before', 'after', 'total'], 'work_order' => ['id', 'code', 'status', 'status_label']],
                'meta' => ['server_time'],
            ])
            ->assertJsonPath('data.client_request_id', 'rpt-apkuk-1')
            ->assertJsonPath('data.submission_status', 'DITERIMA')
            ->assertJsonPath('data.report_id', $created->json('data.report_id'))
            ->assertJsonPath('data.report_type', WorkOrderReport::TYPE_PEMASANGAN_SELESAI)
            ->assertJsonPath('data.photo_counts', ['before' => 2, 'after' => 2, 'total' => 4]) // evidence disimpan sebagai AFTER
            ->assertJsonPath('data.work_order.id', $wo->id)
            ->assertJsonPath('data.work_order.status', $wo->fresh()->status->value)
            ->assertJsonPath('data.received_at', WorkOrderReport::query()->sole()->received_at->toIso8601String());
    }

    public function test_row_and_harsus_reports_are_found_by_their_own_teams_only(): void
    {
        $rowAccount = $this->fieldAccount($this->rowTeam, 'row_hp');
        $harsusAccount = $this->fieldAccount($this->harsusTeam, 'harsus_hp');
        $rowWo = $this->followUpWorkOrder(WorkOrder::TEAM_ROW, $this->rowTeam);
        $harsusWo = $this->followUpWorkOrder(WorkOrder::TEAM_HARSUS, $this->harsusTeam);

        $this->report($rowAccount, $rowWo, 'rpt-row')->assertCreated();
        $this->report($harsusAccount, $harsusWo, 'rpt-harsus')->assertCreated();

        $this->lookup($rowAccount, $rowWo, 'rpt-row')->assertOk()->assertJsonPath('data.report_type', WorkOrderReport::TYPE_PEKERJAAN_SELESAI)
            ->assertJsonPath('data.work_order.status', WorkOrderStatus::Selesai->value);
        $this->lookup($harsusAccount, $harsusWo, 'rpt-harsus')->assertOk();

        // Silang role: WO di luar cakupan → 404 identik dengan WO yang tidak ada.
        $missing = $this->lookup($rowAccount, '00000000-0000-4000-8000-000000000000', 'rpt-harsus')->assertNotFound()->json();
        $this->assertSame($missing, $this->lookup($rowAccount, $harsusWo, 'rpt-harsus')->assertNotFound()->json());
        $this->assertSame($missing, $this->lookup($harsusAccount, $rowWo, 'rpt-row')->assertNotFound()->json());
        $this->assertSame($missing, $this->lookup($this->poskoAccount, $rowWo, 'rpt-row')->assertNotFound()->json());
        $this->assertSame($missing, $this->lookup($this->fieldAccount($this->inspeksiTeam, 'ins_hp'), $rowWo, 'rpt-row')->assertNotFound()->json());
    }

    public function test_key_of_another_work_order_cannot_be_used_and_unknown_key_is_404(): void
    {
        $woA = $this->createApkukWorkOrder($this->apkuk());
        $woB = $this->createApkukWorkOrder($this->apkuk(['no_tiang' => 'REOG.UJI.002']));
        $this->report($this->poskoAccount, $woA, 'rpt-milik-a')->assertCreated();

        $wrongWo = $this->lookup($this->poskoAccount, $woB, 'rpt-milik-a')->assertNotFound()->json();
        $unknown = $this->lookup($this->poskoAccount, $woA, 'rpt-tidak-ada')->assertNotFound()->json();
        $this->assertSame($wrongWo, $unknown);
        $this->assertSame(['message'], array_keys($unknown));
    }

    public function test_other_posko_cannot_see_the_report_or_learn_it_exists(): void
    {
        $wo = $this->createApkukWorkOrder($this->apkuk());
        $this->report($this->poskoAccount, $wo, 'rpt-pugung')->assertCreated();
        $other = Posko::create(['kode_posko' => 'WAY JEPARA', 'nama_posko' => 'WAY JEPARA']);
        $otherTeam = FieldTeam::create(['code' => 'POSKO-WJ', 'name' => 'Tim WJ', 'role' => 'POSKO', 'posko_id' => $other->id]);

        $foreign = $this->lookup($this->fieldAccount($otherTeam, 'posko_wj'), $wo, 'rpt-pugung')->assertNotFound();
        $this->assertSame('WO tidak ditemukan.', $foreign->json('message'));
    }

    public function test_status_changes_cancellation_and_reassignment_follow_existing_scope(): void
    {
        $rowAccount = $this->fieldAccount($this->rowTeam, 'row_hp');
        $wo = $this->followUpWorkOrder(WorkOrder::TEAM_ROW, $this->rowTeam);
        $this->report($rowAccount, $wo, 'rpt-status')->assertCreated();

        // Status WO berubah (mis. dibatalkan Admin): WO masih dalam cakupan, laporan tetap DITERIMA.
        $wo->forceFill(['status' => WorkOrderStatus::Dibatalkan])->save();
        $this->lookup($rowAccount, $wo, 'rpt-status')->assertOk()
            ->assertJsonPath('data.submission_status', 'DITERIMA')
            ->assertJsonPath('data.work_order.status', WorkOrderStatus::Dibatalkan->value);

        // WO dipindah ke tim ROW lain: akses histori tidak diperluas, tim lama mendapat 404.
        $otherRow = FieldTeam::create(['code' => 'ROW-2', 'name' => 'Tim ROW 2', 'role' => 'ROW']);
        $otherRow->personnel()->create(['name' => 'Rudi ROW']);
        $wo->forceFill(['field_team_id' => $otherRow->id])->save();
        $this->lookup($rowAccount, $wo, 'rpt-status')->assertNotFound();
        $this->lookup($this->fieldAccount($otherRow, 'row2_hp'), $wo, 'rpt-status')->assertOk();
    }

    public function test_lookup_after_replay_and_repeated_lookups_write_nothing(): void
    {
        $wo = $this->createApkukWorkOrder($this->apkuk());
        $photos = ['photos_before' => [$this->photo('b.jpg')], 'photos_after' => [$this->photo('a.jpg')], 'photos_evidence' => []];
        $first = $this->report($this->poskoAccount, $wo, 'rpt-replay', $photos)->assertCreated()->assertJsonPath('meta.idempotent_replay', false);
        $this->report($this->poskoAccount, $wo, 'rpt-replay', $photos)->assertCreated()->assertJsonPath('meta.idempotent_replay', true);
        $before = $this->counts();
        $status = $wo->fresh()->status;

        for ($i = 0; $i < 5; $i++) {
            $this->lookup($this->poskoAccount, $wo, 'rpt-replay')->assertOk()->assertJsonPath('data.report_id', $first->json('data.report_id'));
            $this->lookup($this->poskoAccount, $wo, 'rpt-belum')->assertNotFound();
        }

        $this->assertSame($before, $this->counts());
        $this->assertSame($status, $wo->fresh()->status);
        $this->assertSame(1, WorkOrderReport::query()->count());
    }

    public function test_auth_inactive_and_invalid_format(): void
    {
        $wo = $this->createApkukWorkOrder($this->apkuk());
        $this->report($this->poskoAccount, $wo, 'rpt-auth')->assertCreated();
        $token = $this->poskoAccount->createToken('HP', ['field'])->plainTextToken;

        auth()->forgetGuards();
        $this->flushHeaders()->getJson($this->url($wo, 'rpt-auth'))->assertUnauthorized();
        $this->withToken('1|token-palsu')->getJson($this->url($wo, 'rpt-auth'))->assertUnauthorized();

        foreach ([str_repeat('a', 65) => 'client_request_id maksimal 64 karakter.', '%20%20' => 'client_request_id wajib diisi.'] as $bad => $message) {
            $this->lookup($this->poskoAccount, $wo, $bad)->assertUnprocessable()->assertJsonPath('errors.client_request_id.0', $message);
        }

        $this->poskoAccount->forceFill(['is_active' => false])->save();
        auth()->forgetGuards();
        $this->flushHeaders()->withToken($token)->getJson($this->url($wo, 'rpt-auth'))->assertForbidden()->assertJsonMissingPath('data');
        $this->poskoAccount->forceFill(['is_active' => true])->save();
        $this->poskoTeam->forceFill(['is_active' => false])->save();
        auth()->forgetGuards();
        $this->flushHeaders()->withToken($token)->getJson($this->url($wo, 'rpt-auth'))->assertForbidden();
    }

    public function test_routes_do_not_conflict_with_existing_work_order_endpoints(): void
    {
        $id = '01a26030-5805-7323-ab56-39a443c136bd';
        $match = fn (string $method, string $uri) => Route::getRoutes()->match(request()->create($uri, $method))->getName();
        $this->assertSame('api.mobile.work-orders.reports.by-client-request-id', $match('GET', "/api/v1/mobile/work-orders/{$id}/reports/by-client-request-id/x"));
        $this->assertSame('api.mobile.work-orders.reports', $match('POST', "/api/v1/mobile/work-orders/{$id}/reports"));
        $this->assertSame('api.mobile.work-orders.show', $match('GET', "/api/v1/mobile/work-orders/{$id}"));
        $this->assertSame('api.mobile.work-orders.media', $match('GET', "/api/v1/mobile/work-orders/{$id}/media/{$id}"));

        // Backward compatibility: detail WO tetap memuat laporan dengan bentuk lama.
        $wo = $this->createApkukWorkOrder($this->apkuk());
        $this->report($this->poskoAccount, $wo, 'rpt-compat')->assertCreated()->assertJsonStructure(['data' => ['report_id', 'verification_status', 'work_order'], 'meta' => ['idempotent_replay']]);
        $this->as($this->poskoAccount)->getJson("/api/v1/mobile/work-orders/{$wo->id}")->assertOk()->assertJsonStructure(['data' => ['reports' => [['id', 'report_type', 'verification_status', 'photos']]]]);
        $this->as($this->poskoAccount)->postJson($this->url($wo, 'rpt-compat'))->assertStatus(405);
    }
}
