<?php

namespace Tests\Feature\Operations;

use App\Models\AuditLog;
use App\Models\FieldTeam;
use App\Models\IncidentReport;
use App\Models\IncidentReportEvent;
use App\Models\IncidentReportMedia;
use App\Models\PasilaSession;
use App\Models\Posko;
use App\Models\ReferenceCode;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Incident\IncidentReader;
use App\Support\IncidentReportSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use LogicException;

/**
 * WP-06: laporan gangguan internal POSKO tanpa SPS/PASILA/WO, validasi TL terpisah dari pemulihan,
 * idempotensi client_request_id, riwayat, isolasi peran, dan analitik tanpa hitung ganda.
 * SQLite :memory: — konkurensi PostgreSQL tidak diuji di sini.
 */
final class IncidentReportWp06Test extends OperationsTestCase
{
    private User $poskoAccount;

    protected function setUp(): void
    {
        parent::setUp();
        IncidentReportSchema::flush();
        config(['incident.reporting.enabled' => true]);
        $this->poskoAccount = $this->fieldAccount($this->poskoTeam, 'POSKO_WP06');
        DB::table('gangguans')->insert([
            ['id_gangguan' => 'J1720001', 'tanggal_kejadian' => '2026-10-27', 'penyulang' => 'REOG', 'lepas' => '13:00:00', 'masuk' => '14:00:00', 'penyebab' => 'BINATANG', 'sumber_data' => 'PLN_PUSAT', 'created_at' => now(), 'updated_at' => now()],
            ['id_gangguan' => 'J1720002', 'tanggal_kejadian' => '2026-10-20', 'penyulang' => 'LAIN', 'lepas' => '01:00:00', 'masuk' => '02:00:00', 'penyebab' => 'PETIR', 'sumber_data' => 'PLN_PUSAT', 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    protected function tearDown(): void
    {
        IncidentReportSchema::flush();
        parent::tearDown();
    }

    public function test_posko_reports_ongoing_incident_without_work_order_or_pasila_and_recovery_computes_duration(): void
    {
        $this->assertSame(0, WorkOrder::query()->count());
        $this->assertSame(0, PasilaSession::query()->count());

        $created = $this->report('gg-1', ['occurred_at' => '2026-10-28T07:15:00+07:00'])->assertCreated()
            ->assertJsonPath('data.recovery_status', 'BELUM_PULIH')
            ->assertJsonPath('data.validation_status', 'MENUNGGU')
            ->assertJsonPath('data.duration_minutes', null)
            ->assertJsonPath('data.cause_code', null)
            ->assertJsonPath('data.apkt_number', null)
            ->assertJsonPath('meta.idempotent_replay', false);
        $report = IncidentReport::query()->sole();
        $this->assertMatchesRegularExpression('/^GGI-20261028-0001$/', $report->code);
        $this->assertSame(IncidentReport::SOURCE_INTERNAL, $report->source);
        $this->assertSame($this->posko->id, $report->posko_id);
        $this->assertSame($this->poskoTeam->id, $report->field_team_id);
        $this->assertSame('2026-10-28 00:15:00', $report->occurred_at->utc()->format('Y-m-d H:i:s'), 'WIB disimpan sebagai UTC.');
        $this->assertNotNull($report->received_at);
        $this->assertSame(1, IncidentReportMedia::query()->where('photo_type', 'KEJADIAN')->count());
        $this->assertSame(0, WorkOrder::query()->count(), 'Tidak ada WO otomatis.');

        $this->api($this->poskoAccount)->post("/api/v1/mobile/incidents/{$created->json('data.id')}/recovery", [
            'client_request_id' => 'rec-1', 'recovered_at' => '2026-10-28 08:45', 'actions_taken' => 'Ganti FCO', 'photos' => [$this->photo('pulih.jpg')],
        ])->assertOk()->assertJsonPath('data.recovery_status', 'PULIH')->assertJsonPath('data.duration_minutes', 90);
        // Retry identik = replay tanpa event kedua; kunci sama isi beda = 422.
        $this->api($this->poskoAccount)->post("/api/v1/mobile/incidents/{$report->id}/recovery", [
            'client_request_id' => 'rec-1', 'recovered_at' => '2026-10-28 08:45', 'actions_taken' => 'Ganti FCO', 'photos' => [$this->photo('pulih.jpg')],
        ])->assertOk();
        $this->api($this->poskoAccount)->post("/api/v1/mobile/incidents/{$report->id}/recovery", [
            'client_request_id' => 'rec-1', 'recovered_at' => '2026-10-28 08:50',
        ])->assertUnprocessable()->assertJsonValidationErrors('client_request_id');
        $this->assertSame(1, IncidentReportEvent::query()->where('event_type', 'RECOVERY_UPDATED')->count());
        // Sudah pulih: pembaruan baru = 409, ubah lewat koreksi TL.
        $this->api($this->poskoAccount)->post("/api/v1/mobile/incidents/{$report->id}/recovery", [
            'client_request_id' => 'rec-2', 'recovered_at' => '2026-10-28 08:50',
        ])->assertStatus(409)->assertJsonPath('errors.code.0', 'INCIDENT_ALREADY_RECOVERED');
        $this->assertSame(90, $report->fresh()->durationMinutes());
    }

    public function test_recovered_report_with_unknown_cause_and_validation_of_times(): void
    {
        $this->report('gg-2', ['occurred_at' => '2026-10-28 06:00', 'recovered_at' => '2026-10-28 06:20'])->assertCreated()
            ->assertJsonPath('data.recovery_status', 'PULIH')->assertJsonPath('data.duration_minutes', 20);
        $this->report('gg-3', ['occurred_at' => '2026-10-28 06:00', 'recovered_at' => '2026-10-28 05:59'])
            ->assertUnprocessable()->assertJsonValidationErrors('recovered_at');
        $this->report('gg-4', ['occurred_at' => '2026-10-29 06:00'])->assertUnprocessable()->assertJsonValidationErrors('occurred_at');
        $this->report('gg-5', ['cause_code' => 'NGARANG'])->assertUnprocessable()->assertJsonValidationErrors('cause_code');
        ReferenceCode::create(['category' => ReferenceCode::CATEGORY_INCIDENT_CAUSE, 'code' => 'POHON', 'label' => 'Pohon']);
        $this->report('gg-6', ['cause_code' => 'POHON', 'apkt_number' => 'J1729999'])->assertCreated()
            ->assertJsonPath('data.cause_code', 'POHON')->assertJsonPath('data.apkt_number', 'J1729999');
    }

    public function test_idempotent_retry_timeout_reconciliation_and_same_key_different_payload(): void
    {
        $first = $this->report('gg-key')->assertCreated();
        $this->report('gg-key')->assertCreated()->assertJsonPath('meta.idempotent_replay', true)->assertJsonPath('data.id', $first->json('data.id'));
        $this->report('gg-key', ['description' => 'Isi lain untuk kunci yang sama'])->assertUnprocessable()->assertJsonValidationErrors('client_request_id');
        $this->assertSame(1, IncidentReport::query()->count());
        $this->assertSame(1, IncidentReportMedia::query()->count(), 'Replay tidak menyimpan foto lagi.');

        $this->api($this->poskoAccount)->getJson('/api/v1/mobile/incidents/by-client-request-id/gg-key')->assertOk()->assertJsonPath('data.id', $first->json('data.id'));
        $this->api($this->poskoAccount)->getJson('/api/v1/mobile/incidents/by-client-request-id/tidak-ada')->assertNotFound();
    }

    public function test_role_isolation_scope_and_flag(): void
    {
        $id = $this->report('gg-scope')->assertCreated()->json('data.id');

        $otherPosko = Posko::create(['kode_posko' => 'LAIN', 'nama_posko' => 'LAIN']);
        $otherTeam = FieldTeam::create(['code' => 'POSKO-LAIN', 'name' => 'Tim Lain', 'role' => 'POSKO', 'posko_id' => $otherPosko->id]);
        $other = $this->fieldAccount($otherTeam, 'POSKO_LAIN');
        $this->api($other)->getJson("/api/v1/mobile/incidents/{$id}")->assertNotFound();
        $this->api($other)->getJson('/api/v1/mobile/incidents')->assertOk()->assertJsonCount(0, 'data');
        $this->api($other)->getJson('/api/v1/mobile/incidents/by-client-request-id/gg-scope')->assertNotFound();
        $this->api($other)->post("/api/v1/mobile/incidents/{$id}/recovery", ['client_request_id' => 'x', 'recovered_at' => '2026-10-28 08:00'])->assertNotFound();

        $row = $this->fieldAccount($this->rowTeam, 'ROW_WP06');
        $this->api($row)->getJson('/api/v1/mobile/incidents')->assertForbidden()->assertJsonPath('errors.code.0', 'INCIDENT_POSKO_ONLY');
        $this->api($row)->post('/api/v1/mobile/incidents', $this->payload('gg-row'))->assertForbidden();
        $this->api($this->poskoAccount)->getJson('/api/v1/mobile/incidents')->assertOk()->assertJsonCount(1, 'data');

        config(['incident.reporting.enabled' => false]);
        $this->report('gg-off')->assertForbidden()->assertJsonPath('errors.code.0', 'INCIDENT_REPORTING_DISABLED');
        $this->api($this->poskoAccount)->getJson("/api/v1/mobile/incidents/{$id}")->assertOk();
        $this->flushHeaders()->actingAs($this->fieldAccount($this->inspeksiTeam, 'INS_WP06'))->get(route('admin.incidents.index'))->assertForbidden();
    }

    public function test_tl_validation_correction_rejection_history_and_follow_up_without_auto_work_order(): void
    {
        $id = $this->report('gg-tl')->assertCreated()->json('data.id');
        $report = IncidentReport::query()->findOrFail($id);

        $this->asAdmin()->post(route('admin.incidents.request-correction', $id), ['note' => 'Lengkapi nomor tiang'])->assertRedirect();
        $this->assertSame('PERLU_KOREKSI', $report->fresh()->validation_status);
        $this->asAdmin()->post(route('admin.incidents.approve', $id))->assertSessionHasErrors();

        $this->api($this->poskoAccount)->post("/api/v1/mobile/incidents/{$id}/corrections", [
            'client_request_id' => 'cor-1', 'no_tiang' => 'T.REOG.12', 'note' => 'Tiang ditambahkan',
        ])->assertOk()->assertJsonPath('data.validation_status', 'MENUNGGU')->assertJsonPath('data.no_tiang', 'T.REOG.12');
        // WP-09: retry koreksi dengan kunci sama hanya diterima bila isinya sama.
        $this->api($this->poskoAccount)->post("/api/v1/mobile/incidents/{$id}/corrections", [
            'client_request_id' => 'cor-1', 'no_tiang' => ' T.REOG.12 ', 'note' => 'Tiang ditambahkan',
        ])->assertOk()->assertJsonPath('data.no_tiang', 'T.REOG.12');
        $this->api($this->poskoAccount)->post("/api/v1/mobile/incidents/{$id}/corrections", [
            'client_request_id' => 'cor-1', 'no_tiang' => 'T.REOG.99', 'note' => 'Tiang ditambahkan',
        ])->assertUnprocessable()->assertJsonValidationErrors('client_request_id');
        $this->api($this->poskoAccount)->post("/api/v1/mobile/incidents/{$id}/corrections", [
            'client_request_id' => 'cor-1', 'no_tiang' => 'T.REOG.12', 'note' => 'Catatan lain',
        ])->assertUnprocessable()->assertJsonValidationErrors('client_request_id');
        $this->assertSame('T.REOG.12', $report->fresh()->no_tiang);
        $this->assertSame(1, $report->events()->where('event_type', 'CORRECTED')->count());
        $this->api($this->poskoAccount)->post("/api/v1/mobile/incidents/{$id}/corrections", [
            'client_request_id' => 'cor-2', 'no_tiang' => 'T.REOG.13',
        ])->assertStatus(409)->assertJsonPath('errors.code.0', 'INCIDENT_NOT_CORRECTABLE');

        $this->asAdmin()->post(route('admin.incidents.approve', $id), ['note' => 'Sesuai'])->assertRedirect();
        $report->refresh();
        $this->assertSame('DISETUJUI', $report->validation_status);
        $this->assertSame('BELUM_PULIH', $report->recovery_status, 'Disetujui ≠ pulih.');

        // Pemulihan setelah validasi → kembali menunggu validasi (data analitik berubah).
        $this->api($this->poskoAccount)->post("/api/v1/mobile/incidents/{$id}/recovery", ['client_request_id' => 'rec-tl', 'recovered_at' => '2026-10-28 08:30'])->assertOk()
            ->assertJsonPath('data.validation_status', 'MENUNGGU');
        $this->asAdmin()->post(route('admin.incidents.approve', $id))->assertRedirect();

        $wo = WorkOrder::create([
            'code' => 'HARSUS-TEST-1', 'team_type' => WorkOrder::TEAM_HARSUS, 'work_type' => 'PEMELIHARAAN', 'source' => WorkOrder::SOURCE_ADMIN_MANUAL,
            'status' => 'DITUGASKAN', 'penyulang_id' => $this->penyulang->id, 'work_date' => '2026-10-28',
        ]);
        $this->asAdmin()->post(route('admin.incidents.follow-up', $id), ['work_order_code' => 'HARSUS-TEST-1'])->assertRedirect();
        $this->assertSame($wo->id, $report->fresh()->follow_up_work_order_id);

        $types = IncidentReportEvent::query()->where('incident_report_id', $id)->orderBy('created_at')->pluck('event_type')->all();
        $this->assertSame(['CREATED', 'CORRECTION_REQUESTED', 'CORRECTED', 'APPROVED', 'RECOVERY_UPDATED', 'APPROVED', 'FOLLOW_UP_LINKED'], $types);
        $corrected = IncidentReportEvent::query()->where('event_type', 'CORRECTED')->sole();
        $this->assertNull($corrected->before['no_tiang']);
        $this->assertSame('T.REOG.12', $corrected->after['no_tiang']);
        $this->assertGreaterThanOrEqual(5, AuditLog::query()->where('entity_type', 'incident_report')->count());

        $this->asAdmin()->get(route('admin.incidents.show', $id))->assertOk()
            ->assertSee('data-incident-history', false)->assertSee('Divalidasi TL')->assertSee('WIB')->assertDontSee('+00:00');

        $second = $this->report('gg-tl-2')->assertCreated()->json('data.id');
        $this->asAdmin()->post(route('admin.incidents.reject', $second), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->asAdmin()->post(route('admin.incidents.reject', $second), ['reason' => 'Laporan uji'])->assertRedirect();
        $this->assertSame('DITOLAK', IncidentReport::query()->find($second)->validation_status);

        $this->expectException(LogicException::class);
        $corrected->forceFill(['note' => 'ubah'])->save();
    }

    public function test_duplicates_are_flagged_not_merged_and_analytics_never_double_count(): void
    {
        $a = $this->report('dup-a', ['apkt_number' => 'J1720001', 'occurred_at' => '2026-10-27 13:05'])->assertCreated()->json('data.id');
        $b = $this->report('dup-b', ['occurred_at' => '2026-10-27 13:30'])->assertCreated()->json('data.id');
        $c = $this->report('dup-c', ['occurred_at' => '2026-10-28 06:00'])->assertCreated()->json('data.id');
        $this->assertSame(3, IncidentReport::query()->count(), 'Tidak ada penggabungan otomatis.');

        $this->asAdmin()->get(route('admin.incidents.show', $a))->assertOk()
            ->assertSee('data-incident-duplicates', false)->assertSee('data-duplicate-legacy="J1720001"', false)->assertSee(IncidentReport::query()->find($b)->code);

        $this->asAdmin()->post(route('admin.incidents.approve', $a))->assertRedirect();
        // b berada di jendela waktu yang sama dengan a (sudah tervalidasi): TL wajib menyatakan berbeda.
        $this->asAdmin()->post(route('admin.incidents.approve', $b))->assertSessionHasErrors();
        $this->assertSame('MENUNGGU', IncidentReport::query()->find($b)->validation_status);
        $this->asAdmin()->post(route('admin.incidents.approve', $b), ['confirm_distinct' => '1'])->assertRedirect();
        $this->assertStringContainsString('Dikonfirmasi TL berbeda', (string) IncidentReport::query()->find($b)->validation_note);
        $reader = app(IncidentReader::class);
        $summary = $reader->summary(['from' => '2026-10-01', 'to' => '2026-10-31']);
        $this->assertSame(2, $summary['legacy']);
        $this->assertSame(1, $summary['internal_unvalidated'], 'c belum tervalidasi.');
        $this->assertSame(2, $summary['internal_validated']);
        $this->assertSame(1, $summary['validated_overlap_legacy'], 'a = APKT SPS yang sama.');
        $this->assertSame(3, $summary['combined_validated'], '2 SPS + 2 internal − 1 tumpang tindih; c tidak dihitung.');

        $this->asAdmin()->post(route('admin.incidents.link-legacy', $b), ['linked_gangguan_id' => 'J1720001', 'note' => 'Kejadian sama'])->assertRedirect();
        $this->assertSame(2, $reader->summary(['from' => '2026-10-01', 'to' => '2026-10-31'])['combined_validated']);
        $this->asAdmin()->post(route('admin.incidents.link-legacy', $c), ['linked_gangguan_id' => 'TIDAK-ADA', 'note' => 'x x x'])->assertSessionHasErrors('linked_gangguan_id');

        // Riwayat SPS utuh.
        $this->assertSame(2, DB::table('gangguans')->count());
        $this->assertSame('BINATANG', DB::table('gangguans')->where('id_gangguan', 'J1720001')->value('penyebab'));
        $this->assertSame(0, IncidentReport::query()->where('source', 'LEGACY_SPS')->count());

        $page = $this->asAdmin()->get(route('admin.incidents.index', ['from' => '2026-10-01', 'to' => '2026-10-31']))->assertOk()
            ->assertSee('data-incident-summary', false)->assertSee('INTERNAL');
        $this->assertSame(2, $page->viewData('summary')['legacy']);
        $this->asAdmin()->get(route('admin.incidents.index', ['view' => 'sps', 'from' => '2026-10-01', 'to' => '2026-10-31']))->assertOk()->assertSee('J1720002');
        $this->asAdmin()->get(route('admin.incidents.index', ['view' => 'antrean', 'from' => '2026-10-01', 'to' => '2026-10-31']))->assertOk()
            ->assertSee(IncidentReport::query()->find($c)->code)->assertDontSee(IncidentReport::query()->find($a)->code);

        $csv = $this->asAdmin()->get(route('admin.incidents.export', ['from' => '2026-10-27', 'to' => '2026-10-27']))->assertOk()->streamedContent();
        $this->assertStringContainsString('LEGACY_SPS,J1720001', $csv);
        $this->assertStringContainsString(IncidentReport::query()->find($a)->code, $csv);
        $this->assertStringNotContainsString(IncidentReport::query()->find($c)->code, $csv, 'Ekspor mengikuti filter tanggal.');
        $this->assertStringNotContainsString('J1720002', $csv);
    }

    public function test_admin_fallback_entry_requires_reason_and_is_audited(): void
    {
        $this->asAdmin()->post(route('admin.incidents.store'), [
            'posko_id' => $this->posko->id, 'penyulang_id' => $this->penyulang->id, 'occurred_at' => '2026-10-28T07:00', 'description' => 'Laporan via telepon',
        ])->assertSessionHasErrors('admin_reason');
        $this->asAdmin()->post(route('admin.incidents.store'), [
            'posko_id' => $this->posko->id, 'penyulang_id' => $this->penyulang->id, 'occurred_at' => '2026-10-28T07:00', 'description' => 'Laporan via telepon',
            'admin_reason' => 'POSKO menelepon, HP rusak',
        ])->assertRedirect();
        $report = IncidentReport::query()->sole();
        $this->assertSame([IncidentReport::CHANNEL_ADMIN, null, 'MENUNGGU'], [$report->entry_channel, $report->field_team_id, $report->validation_status]);
        $this->assertSame('POSKO menelepon, HP rusak', AuditLog::query()->where('entity_type', 'incident_report')->sole()->reason);
        $this->asAdmin()->get(route('admin.incidents.create'))->assertOk();
    }

    public function test_without_schema_reads_degrade_and_writes_get_recoverable_503(): void
    {
        IncidentReportSchema::assume(false);
        $this->report('gg-noschema')->assertStatus(503)->assertJsonPath('errors.code.0', 'INCIDENT_SCHEMA_UNAVAILABLE');
        $this->api($this->poskoAccount)->getJson('/api/v1/mobile/incidents')->assertOk()->assertJsonPath('meta.available', false);
        $this->asAdmin()->get(route('admin.incidents.index', ['from' => '2026-10-01', 'to' => '2026-10-31']))->assertOk()
            ->assertSee('data-wp06-schema-missing', false);
        $this->asAdmin()->get(route('admin.incidents.index', ['view' => 'sps', 'from' => '2026-10-01', 'to' => '2026-10-31']))->assertOk()->assertSee('J1720001');
        IncidentReportSchema::assume(true);
        $this->assertSame(0, IncidentReport::query()->count());
    }

    // ---------------------------------------------------------------- Helper

    public function test_internal_incidents_feed_map_layer_and_analytics_breakdown_without_double_counting(): void
    {
        $valid = $this->report('map-a', ['apkt_number' => 'J1720001', 'occurred_at' => '2026-10-27 13:05'])->assertCreated()->json('data.id');
        $pending = $this->report('map-b', ['occurred_at' => '2026-10-20 08:00', 'latitude' => 10.0, 'longitude' => 10.0])->assertCreated()->json('data.id');
        $rejected = $this->report('map-c', ['occurred_at' => '2026-10-21 08:00'])->assertCreated()->json('data.id');
        $this->asAdmin()->post(route('admin.incidents.approve', $valid))->assertRedirect();
        $this->asAdmin()->post(route('admin.incidents.reject', $rejected), ['reason' => 'Laporan uji'])->assertRedirect();

        $json = $this->asAdmin()->getJson(route('admin.maps.data'))->assertOk()->json();
        $ids = array_column($json['incidents_internal'], 'id');
        $this->assertSame([$valid], $ids, 'Koordinat di luar wilayah tidak ditebak; laporan ditolak tidak ditampilkan.');
        $this->assertSame(1, $json['meta']['incident_internal_unmapped']);
        $this->assertSame('DISETUJUI', $json['incidents_internal'][0]['validation_status']);
        $this->assertStringContainsString('/admin/gangguan/'.$valid, $json['incidents_internal'][0]['detail_url']);

        $reader = app(IncidentReader::class);
        $rows = collect($reader->breakdown(['from' => '2026-10-01', 'to' => '2026-10-31'], 'month'))->keyBy('key');
        $oct = $rows->first();
        $this->assertSame(2, $oct['legacy']);
        $this->assertSame(1, $oct['internal_validated_overlap'], 'APKT sama dengan SPS → tidak dihitung dua kali.');
        $this->assertSame(0, $oct['internal_validated_new']);
        $this->assertSame(1, $oct['internal_unvalidated']);
        $this->assertSame(2, $oct['combined']);

        // Label baseline WP-08 hanya legacy + internal tervalidasi yang tidak tumpang tindih.
        $events = $reader->validatedEvents('2026-10-01', '2026-10-31');
        $this->assertCount(2, $events);
        $this->assertSame(['LEGACY_SPS'], array_values(array_unique(array_column($events, 'source'))));

        $this->asAdmin()->get(route('admin.analytics.index', ['tab' => 'gangguan']))->assertOk()->assertSee('data-incident-summary', false);
    }

    /** @param array<string, mixed> $overrides */
    private function payload(string $key, array $overrides = []): array
    {
        return array_merge([
            'client_request_id' => $key, 'penyulang_id' => $this->penyulang->id, 'occurred_at' => '2026-10-28 07:00',
            'description' => 'Penyulang trip, padam sebagian', 'latitude' => -5.2, 'longitude' => 105.7,
            'photos' => [$this->photo('kejadian.jpg')],
        ], $overrides);
    }

    /** @param array<string, mixed> $overrides */
    private function report(string $key, array $overrides = []): TestResponse
    {
        return $this->api($this->poskoAccount)->post('/api/v1/mobile/incidents', $this->payload($key, $overrides));
    }

    private function asAdmin(): static
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($this->admin);
    }

    private function api(User $account): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$account->createToken('HP', ['field'])->plainTextToken)->withHeader('Accept', 'application/json');
    }
}
