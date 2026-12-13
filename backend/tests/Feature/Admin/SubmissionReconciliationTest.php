<?php

namespace Tests\Feature\Admin;

use App\Enums\WorkOrderStatus;
use App\Models\AuditLog;
use App\Models\FieldTeam;
use App\Models\Inspection;
use App\Models\InspectionFinding;
use App\Models\InspectionFindingMedia;
use App\Models\P0Item;
use App\Models\PasilaFinding;
use App\Models\PasilaFindingMedia;
use App\Models\PasilaSession;
use App\Models\ReferenceCode;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderMedia;
use App\Models\WorkOrderReport;
use App\Models\WorkOrderStatusLog;
use App\Services\Admin\SubmissionReconciliation;
use App\Services\Pasila\P0Service;
use App\Services\Pasila\PasilaShiftOpener;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Operations\OperationsTestCase;

/**
 * Admin → Rekonsiliasi Kiriman: pencarian exact client_request_id di INSPEKSI, laporan WO
 * (APKUK/ROW/HARSUS/P0) dan temuan PASILA. Baca saja; cek file fisik hanya atas permintaan.
 */
class SubmissionReconciliationTest extends OperationsTestCase
{
    private const NOT_FOUND = 'Tidak ditemukan.';

    private User $poskoAccount;

    private PasilaSession $session;

    protected function setUp(): void
    {
        parent::setUp();
        config(['pasila.opener.enabled' => true]);
        DB::table('section_pic_source_rows')->insert(['penyulang_raw' => 'REOG', 'pemutus_raw' => 'LBSM GUNUNG MAS', 'posko_pic_raw' => 'PUGUNG', 'source_row_number' => 2, 'created_at' => now(), 'updated_at' => now()]);
        ReferenceCode::create(['category' => ReferenceCode::CATEGORY_PASILA_FINDING, 'code' => 'POHON_DEKAT_JTM', 'label' => 'Pohon dekat JTM']);
        $this->seedGeneratorReadinessForCurrentShift();
        app(PasilaShiftOpener::class)->openCurrent(PasilaSession::TRIGGER_CLI);
        config(['pasila.opener.enabled' => false]);
        $this->session = PasilaSession::query()->where('posko_id', $this->posko->id)->sole();
        $this->poskoAccount = $this->fieldAccount($this->poskoTeam, 'posko_hp');
    }

    private function api(User $user): static
    {
        auth()->forgetGuards();

        return $this->withToken($user->createToken('HP', ['field'])->plainTextToken)->withHeader('Accept', 'application/json');
    }

    /** @param  array<string, string>  $query */
    private function search(array $query, ?User $as = null): TestResponse
    {
        auth()->forgetGuards();
        $this->flushHeaders();

        return $this->actingAs($as ?? $this->admin)->get(route('admin.submission-reconciliation.index', $query));
    }

    private function inspection(string $key): void
    {
        $account = User::query()->where('username', 'inspeksi_hp')->first() ?? $this->fieldAccount($this->inspeksiTeam, 'inspeksi_hp');
        $this->api($account)->post('/api/v1/mobile/inspections', [
            'client_request_id' => $key, 'penyulang_id' => $this->penyulang->id, 'visited_at' => '2026-10-28 08:00:00',
            'latitude' => -5.2, 'longitude' => 105.7, 'personnel_ids' => [$this->inspeksiTeam->personnel()->first()->id],
            'findings' => [['finding_code' => 'POHON_DEKAT', 'description' => 'Pohon condong ke JTM', 'latitude' => -5.21, 'longitude' => 105.71,
                'photos' => [$this->photo(), $this->photo('dua.jpg')]]],
        ])->assertCreated();
    }

    private function report(User $user, WorkOrder $wo, string $key): void
    {
        $person = FieldTeam::query()->findOrFail($user->field_team_id)->personnel()->first();
        $this->api($user)->post("/api/v1/mobile/work-orders/{$wo->id}/reports", [
            'client_request_id' => $key,
            'report_type' => $wo->isApkuk() ? WorkOrderReport::TYPE_PEMASANGAN_SELESAI : WorkOrderReport::TYPE_PEKERJAAN_SELESAI,
            'installed_quantity' => $wo->isApkuk() ? 3 : null,
            'latitude' => -5.2, 'longitude' => 105.7, 'personnel_ids' => [$person->id],
            'photos_before' => [$this->photo('b1.jpg')], 'photos_after' => [$this->photo('a1.jpg')],
        ])->assertCreated();
    }

    private function pasilaFinding(string $key): PasilaFinding
    {
        $this->api($this->poskoAccount)->post("/api/v1/mobile/pasila/{$this->session->id}/findings", [
            'client_request_id' => $key, 'finding_code' => 'POHON_DEKAT_JTM', 'description' => 'Ranting bambu menyentuh JTM',
            'latitude' => -5.2001, 'longitude' => 105.7001, 'occurred_at' => '2026-10-28T08:45:00+07:00',
            'personnel_ids' => [$this->poskoPerson->id], 'photos' => [$this->photo('p1.jpg'), $this->photo('p2.jpg')],
        ])->assertCreated();

        return PasilaFinding::query()->where('client_request_id', $key)->sole();
    }

    /** WO tindak lanjut ROW/HARSUS lewat jalur Admin yang ada (ACC temuan INSPEKSI). */
    private function followUpWorkOrder(string $teamType, FieldTeam $team): WorkOrder
    {
        $finding = $teamType === WorkOrder::TEAM_HARSUS
            ? ['finding_code' => 'POHON_DEKAT', 'description' => 'Isolator retak', 'keypoint_id' => $this->keypoint(['nama' => 'LBS UJI '.uniqid(), 'jenis' => 'LBS'])]
            : ['finding_code' => 'POHON_DEKAT', 'description' => 'Bambu menyentuh kabel', 'latitude' => '-5.25', 'longitude' => '105.75'];
        auth()->forgetGuards();
        $this->flushHeaders();
        $this->actingAs($this->admin)->post(route('admin.inspeksi.store'), [
            'field_team_id' => $this->inspeksiTeam->id, 'penyulang_id' => $this->penyulang->id, 'visited_at' => '2026-10-28T08:15',
            'personnel_ids' => [$this->inspeksiTeam->personnel()->first()->id], 'findings' => [$finding],
        ])->assertSessionHasNoErrors();
        $record = Inspection::query()->latest('created_at')->latest('id')->first()->findings()->sole();
        $this->actingAs($this->admin)->post(route('admin.inspeksi.findings.approve', $record), [
            'follow_up' => $teamType === WorkOrder::TEAM_HARSUS ? 'HARSUS|PEKERJAAN_KHUSUS' : 'ROW|RABAS',
            'field_team_id' => $team->id, 'work_date' => '2026-10-28', 'due_date' => '2026-10-29',
        ])->assertSessionHasNoErrors();

        return WorkOrder::query()->findOrFail(InspectionFinding::query()->findOrFail($record->id)->follow_up_work_order_id);
    }

    private function p0WorkOrder(PasilaFinding $finding): WorkOrder
    {
        return app(P0Service::class)->createManual($this->session->fresh(), $this->admin, [
            'source_type' => P0Item::SOURCE_PASILA_FINDING, 'source_id' => $finding->id,
            'description' => 'Pangkas bambu dekat JTM', 'work_date' => '2026-10-28', 'shift_code' => 'A',
        ])->workOrder;
    }

    /** @return list<int> */
    private function counts(): array
    {
        return [
            Inspection::query()->count(), InspectionFinding::query()->count(), InspectionFindingMedia::query()->count(),
            WorkOrder::query()->count(), WorkOrderReport::query()->count(), WorkOrderMedia::query()->count(), WorkOrderStatusLog::query()->count(),
            PasilaSession::query()->count(), PasilaFinding::query()->count(), PasilaFindingMedia::query()->count(), P0Item::query()->count(),
            AuditLog::query()->count(), count(Storage::disk('local')->allFiles()),
        ];
    }

    /** @return array<string, mixed> */
    private function states(): array
    {
        return [
            'wo' => WorkOrder::query()->orderBy('id')->get(['id', 'status', 'field_team_id', 'updated_at'])->toArray(),
            'reports' => WorkOrderReport::query()->orderBy('id')->get(['id', 'verification_status', 'updated_at'])->toArray(),
            'findings' => InspectionFinding::query()->orderBy('id')->get(['id', 'validation_status', 'updated_at'])->toArray(),
            'sessions' => PasilaSession::query()->orderBy('id')->get(['id', 'status', 'updated_at'])->toArray(),
            'p0' => P0Item::query()->orderBy('id')->get(['id', 'approval_status', 'updated_at'])->toArray(),
        ];
    }

    public function test_admin_finds_every_submission_type_with_links_and_no_write_actions(): void
    {
        $this->inspection('k-ins');
        $apkuk = $this->createApkukWorkOrder($this->apkuk());
        $this->report($this->poskoAccount, $apkuk, 'k-apkuk');
        $row = $this->followUpWorkOrder(WorkOrder::TEAM_ROW, $this->rowTeam);
        $this->report($this->fieldAccount($this->rowTeam, 'row_hp'), $row, 'k-row');
        $harsus = $this->followUpWorkOrder(WorkOrder::TEAM_HARSUS, $this->harsusTeam);
        $this->report($this->fieldAccount($this->harsusTeam, 'harsus_hp'), $harsus, 'k-harsus');
        $finding = $this->pasilaFinding('k-pasila');
        $p0 = $this->p0WorkOrder($finding);
        $this->api($this->poskoAccount)->postJson("/api/v1/mobile/work-orders/{$p0->id}/start")->assertOk();
        $this->report($this->poskoAccount, $p0, 'k-p0');

        $expect = [
            'k-ins' => ['INSPEKSI', Inspection::query()->where('client_request_id', 'k-ins')->sole()->code, 'Tim Inspeksi', route('admin.inspeksi.show', Inspection::query()->where('client_request_id', 'k-ins')->sole())],
            'k-apkuk' => ['LAPORAN_WO', $apkuk->code, 'Tim Pugung A', route('admin.work-orders.show', $apkuk)],
            'k-row' => ['LAPORAN_WO', $row->code, 'Tim ROW', route('admin.work-orders.show', $row)],
            'k-harsus' => ['LAPORAN_WO', $harsus->code, 'Tim HARSUS', route('admin.work-orders.show', $harsus)],
            'k-p0' => ['LAPORAN_WO', $p0->code, 'Tim Pugung A', route('admin.p0.show', $p0->p0Item)],
            'k-pasila' => ['TEMUAN_PASILA', $this->session->code.' #1', 'Tim Pugung A', route('admin.p0.show', $p0->p0Item)],
        ];
        $before = [$this->counts(), $this->states()];

        foreach ($expect as $key => [$type, $code, $team, $link]) {
            $html = $this->search(['client_request_id' => $key])->assertOk()
                ->assertSee('data-submission-type="'.$type.'"', false)
                ->assertSee($code)->assertSee($team)->assertSee('DITERIMA')
                ->assertSee('href="'.e($link).'"', false)
                ->assertDontSee(self::NOT_FOUND)
                ->getContent();
            $this->assertSame(1, substr_count($html, 'data-submission-type='), $key);
            // Tanpa aksi ubah: satu-satunya form di halaman adalah GET (cari dan cek file).
            $this->assertDoesNotMatchRegularExpression('/<form[^>]*method="POST"[^>]*action="[^"]*(rekonsiliasi|reports|p0|inspeksi)/i', $html);
        }
        $this->search(['client_request_id' => 'k-p0'])->assertSee('Verifikasi: '.WorkOrderReport::VERIFICATION_LABELS[WorkOrderReport::VERIFICATION_MENUNGGU]);

        $this->assertSame($before, [$this->counts(), $this->states()]);
    }

    public function test_non_admin_and_guest_are_denied(): void
    {
        $this->pasilaFinding('k-rahasia');
        foreach ([$this->poskoAccount, $this->fieldAccount($this->inspeksiTeam, 'inspeksi_hp')] as $field) {
            $this->search(['client_request_id' => 'k-rahasia'], $field)->assertForbidden()->assertDontSee('k-rahasia');
        }
        auth()->forgetGuards();
        $this->flushHeaders();
        $this->app['auth']->guard('web')->logout();
        $this->get(route('admin.submission-reconciliation.index', ['client_request_id' => 'k-rahasia']))->assertRedirect(route('login'));
        // Token API field tidak membuka halaman web Admin.
        $this->api($this->poskoAccount)->get(route('admin.submission-reconciliation.index', ['client_request_id' => 'k-rahasia']))->assertDontSee('data-submission-type', false);
    }

    public function test_same_key_in_two_tables_is_shown_as_two_separate_submissions(): void
    {
        $this->inspection('k-sama');
        $this->pasilaFinding('k-sama');

        $html = $this->search(['client_request_id' => 'k-sama'])->assertOk()
            ->assertSee('data-submission-type="INSPEKSI"', false)
            ->assertSee('data-submission-type="TEMUAN_PASILA"', false)
            ->assertSee('Kunci yang sama ada di 2 jenis kiriman.')
            ->getContent();
        $this->assertSame(2, substr_count($html, 'data-submission-type='));
    }

    public function test_not_found_is_reported_honestly_and_search_is_exact(): void
    {
        $this->pasilaFinding('k-ada-123');

        foreach (['k-tidak-ada', 'k-ada', 'K-ADA-123', 'ada-123'] as $key) {
            $this->search(['client_request_id' => $key])->assertOk()
                ->assertSee(self::NOT_FOUND)->assertSee('<strong>bukan bukti</strong> kiriman gagal', false)
                ->assertSee('tidak dapat menjamin permintaan lama tidak akan tercatat')
                ->assertDontSee('data-submission-type', false);
        }
        // Spasi tepi dibuang seperti TrimStrings pada POST.
        $this->search(['client_request_id' => '  k-ada-123  '])->assertOk()->assertSee('data-submission-type="TEMUAN_PASILA"', false);
        $this->search(['client_request_id' => str_repeat('a', 65)])->assertOk()->assertSee('Kunci tidak valid.')->assertDontSee('Tidak ditemukan.');
        $this->search(['client_request_id' => ['x']])->assertOk()->assertSee('Kunci tidak valid.');
        $this->search([])->assertOk()->assertDontSee('Tidak ditemukan.')->assertDontSee('data-submission-type', false);
    }

    public function test_work_order_moved_to_another_team_and_final_statuses_are_explained(): void
    {
        $row = $this->followUpWorkOrder(WorkOrder::TEAM_ROW, $this->rowTeam);
        $this->report($this->fieldAccount($this->rowTeam, 'row_hp'), $row, 'k-pindah');
        $otherRow = FieldTeam::create(['code' => 'ROW-2', 'name' => 'Tim ROW Dua', 'role' => 'ROW']);
        $row->forceFill(['field_team_id' => $otherRow->id])->save();

        $this->search(['client_request_id' => 'k-pindah'])->assertOk()
            ->assertSee('Tim ROW')->assertSee('di luar cakupan tim pengirim');

        $apkuk = $this->createApkukWorkOrder($this->apkuk());
        $this->report($this->poskoAccount, $apkuk, 'k-selesai');
        $this->assertSame(WorkOrderStatus::Selesai, $apkuk->fresh()->status);
        $this->search(['client_request_id' => 'k-selesai'])->assertOk()
            ->assertSee('sudah berstatus akhir (Selesai)', false)->assertDontSee('di luar cakupan tim pengirim');

        $apkuk->forceFill(['status' => WorkOrderStatus::Dibatalkan])->save();
        $this->search(['client_request_id' => 'k-selesai'])->assertOk()
            ->assertSee('sudah berstatus akhir ('.WorkOrderStatus::Dibatalkan->label().')', false);
    }

    public function test_moved_away_follows_field_work_scope_for_posko_team_assignment(): void
    {
        $apkuk = $this->createApkukWorkOrder($this->apkuk(['no_tiang' => 'T-SCOPE']));
        $this->api($this->poskoAccount)->postJson("/api/v1/mobile/work-orders/{$apkuk->id}/start")->assertOk();
        // Laporan tanpa SELESAI agar WO tidak berstatus akhir.
        $person = $this->poskoPerson;
        $this->api($this->poskoAccount)->post("/api/v1/mobile/work-orders/{$apkuk->id}/reports", [
            'client_request_id' => 'k-scope', 'report_type' => WorkOrderReport::TYPE_TEMUAN_SUDAH_LENGKAP, 'notes' => 'Temuan sudah lengkap di lokasi',
            'latitude' => -5.2, 'longitude' => 105.7, 'personnel_ids' => [$person->id],
            'photos_before' => [$this->photo('b.jpg')], 'photos_after' => [$this->photo('a.jpg')],
        ])->assertCreated();

        // Ditunjuk ke tim pengirim sendiri: masih dalam cakupan.
        $apkuk->forceFill(['field_team_id' => $this->poskoTeam->id])->save();
        $this->search(['client_request_id' => 'k-scope'])->assertOk()->assertDontSee('di luar cakupan tim pengirim');
        $this->api($this->poskoAccount)->getJson("/api/v1/mobile/work-orders/{$apkuk->id}/reports/by-client-request-id/k-scope")->assertOk();

        // Ditunjuk ke tim POSKO lain di Posko yang sama: tim pengirim mendapat 404, Admin melihat catatan.
        $sibling = FieldTeam::create(['code' => 'POSKO-PUGUNG-B', 'name' => 'Tim Pugung B', 'role' => 'POSKO', 'posko_id' => $this->posko->id]);
        $apkuk->forceFill(['field_team_id' => $sibling->id])->save();
        $this->api($this->poskoAccount)->getJson("/api/v1/mobile/work-orders/{$apkuk->id}/reports/by-client-request-id/k-scope")->assertNotFound();
        $this->search(['client_request_id' => 'k-scope'])->assertOk()->assertSee('di luar cakupan tim pengirim');
    }

    public function test_lookup_uses_a_bounded_number_of_queries_and_storage_calls(): void
    {
        $this->inspection('k-batas');
        $this->pasilaFinding('k-batas');
        $this->app->instance(SubmissionReconciliation::class, new SubmissionReconciliation(3));

        DB::enableQueryLog();
        $html = $this->search(['client_request_id' => 'k-batas', 'check_files' => '1'])->assertOk()->getContent();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        // 2 foto INSPEKSI + 2 foto PASILA, batas 3: satu media tidak diperiksa.
        $this->assertStringContainsString('File ada: 2 · hilang: 0 · gagal diperiksa: 0', $html);
        $this->assertStringContainsString('File ada: 1 · hilang: 0 · gagal diperiksa: 0 · tidak diperiksa (batas', $html);
        $this->assertLessThan(40, $queries, 'Jumlah query lookup harus tetap terbatas (tanpa N+1).');
    }

    public function test_closed_pasila_session_and_p0_awaiting_acc_are_visible_to_admin(): void
    {
        $finding = $this->pasilaFinding('k-tutup');
        $proposal = app(P0Service::class)->proposeSystem($this->session, P0Item::SOURCE_PASILA_FINDING, $finding->id, 'Pangkas ranting bambu yang menyentuh JTM', []);
        $this->api($this->poskoAccount)->postJson("/api/v1/mobile/pasila/{$this->session->id}/close", [
            'client_request_id' => 'k-close', 'occurred_at' => '2026-10-28T08:50:00+07:00', 'personnel_ids' => [$this->poskoPerson->id],
        ])->assertCreated();
        $this->assertSame(PasilaSession::STATUS_DITUTUP, $this->session->fresh()->status);

        $this->search(['client_request_id' => 'k-tutup'])->assertOk()
            ->assertSee('Sesi PASILA sudah ditutup')
            ->assertSee('P0 '.$proposal->code.': '.$proposal->fresh()->stageLabel())
            ->assertSee('href="'.e(route('admin.p0.show', $proposal)).'"', false);
    }

    public function test_file_check_runs_only_on_request_and_separates_records_from_files(): void
    {
        $finding = $this->pasilaFinding('k-foto');
        [$kept, $lost] = PasilaFindingMedia::query()->where('pasila_finding_id', $finding->id)->orderBy('id')->get()->all();
        Storage::disk('local')->delete($lost->storage_path);
        $before = [$this->counts(), $this->states()];

        $this->search(['client_request_id' => 'k-foto'])->assertOk()
            ->assertSee('2 record')->assertDontSee('data-file-check', false)
            ->assertSee('Periksa keberadaan file foto');

        $this->search(['client_request_id' => 'k-foto', 'check_files' => '1'])->assertOk()
            ->assertSee('2 record')->assertSee('File ada: 1 · hilang: 1 · gagal diperiksa: 0')
            ->assertSee('SHA-256 tidak dihitung');

        // Penyimpanan tidak dapat diakses: dihitung gagal diperiksa, bukan hilang, tanpa 500.
        DB::table('pasila_finding_media')->where('id', $kept->id)->update(['disk' => 'disk_tidak_ada']);
        $this->search(['client_request_id' => 'k-foto', 'check_files' => '1'])->assertOk()
            ->assertSee('File ada: 0 · hilang: 1 · gagal diperiksa: 1');
        DB::table('pasila_finding_media')->where('id', $kept->id)->update(['disk' => 'local']);

        $this->assertSame($before, [$this->counts(), $this->states()]);
    }

    public function test_page_does_not_leak_storage_paths_tokens_or_password_hashes(): void
    {
        $this->inspection('k-aman');
        $this->pasilaFinding('k-aman');
        $plain = $this->poskoAccount->createToken('HP', ['field'])->plainTextToken;

        $html = $this->search(['client_request_id' => 'k-aman', 'check_files' => '1'])->assertOk()->getContent();
        $paths = InspectionFindingMedia::query()->pluck('storage_path')->merge(PasilaFindingMedia::query()->pluck('storage_path'));
        $this->assertNotEmpty($paths);
        foreach ($paths as $path) {
            $this->assertStringNotContainsString($path, $html);
            $this->assertStringNotContainsString(basename($path), $html);
        }
        foreach (User::query()->pluck('password') as $hash) {
            $this->assertStringNotContainsString($hash, $html);
        }
        $this->assertStringNotContainsString(explode('|', $plain)[1], $html);
        foreach (DB::table('personal_access_tokens')->pluck('token') as $hashedToken) {
            $this->assertStringNotContainsString($hashedToken, $html);
        }
        $this->assertStringNotContainsString('storage_path', $html);
    }
}
