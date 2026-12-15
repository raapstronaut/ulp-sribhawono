<?php

namespace Tests\Feature\Operations;

use App\Models\Penyulang;
use App\Models\WorkOrder;
use App\Services\Intelligence\DataReadinessSummary;
use App\Services\Intelligence\FeederRiskBaseline;
use App\Services\Intelligence\MaintenanceEffectiveness;
use App\Services\Intelligence\PriorityRecommendation;
use App\Support\IncidentReportSchema;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * WP-08 — Intelligence Engine: baseline risiko relatif (tanpa probabilitas palsu, uji mundur
 * tanpa kebocoran), kesiapan data, pratinjau prioritas read-only, efektivitas deskriptif.
 * Waktu uji: 28 Okt 2026 09:00 WIB (OperationsTestCase). SQLite :memory:.
 */
final class IntelligenceWp08Test extends OperationsTestCase
{
    private const AS_OF = '2026-10-28';

    protected function setUp(): void
    {
        parent::setUp();
        IncidentReportSchema::flush();
        foreach (['JAIPONG', 'KECAK', 'SAMAN'] as $name) {
            Penyulang::create(['kode_penyulang' => $name, 'nama_penyulang' => $name]);
        }
    }

    protected function tearDown(): void
    {
        IncidentReportSchema::flush();
        parent::tearDown();
    }

    public function test_baseline_ranks_relative_risk_without_fake_probability_and_reports_thin_backtest(): void
    {
        $this->incidents('REOG', 6, '2026-09-01', 'BINATANG');
        $this->incidents('REOG', 2, '2026-06-01', null);
        $this->incidents('JAIPONG', 2, '2026-08-01', 'PETIR');
        $this->incidents('KECAK', 1, '2026-07-01', 'BINATANG');
        $this->incidents('REOG', 3, '2026-11-15', 'BINATANG'); // sesudah as_of → tidak boleh terbaca

        $risk = app(FeederRiskBaseline::class)->evaluate(CarbonImmutable::parse(self::AS_OF));
        $rows = collect($risk['rows'])->keyBy('key');

        $this->assertSame(11, $risk['observation']['events'], 'Kejadian sesudah as_of tidak dipakai.');
        $this->assertSame(['REOG', 'JAIPONG', 'KECAK', 'SAMAN'], array_column($risk['rows'], 'key'));
        $this->assertSame(8, $rows['REOG']['events']);
        $this->assertSame(2, $rows['REOG']['cause_unknown'], 'Penyebab kosong tidak ditebak.');
        $this->assertSame(round(9 / (11 / 4 + 1), 2), $rows['REOG']['relative_index']);
        $this->assertSame('DI_ATAS_RATA_RATA', $rows['REOG']['band']);
        $this->assertSame(0, $rows['SAMAN']['events']);
        $this->assertSame('TIDAK_TERSEDIA', $risk['probability']['status']);
        $this->assertArrayNotHasKey('probability', $rows['REOG']);
        $this->assertSame(30, $risk['horizon_days']);

        $this->assertSame('DATA_TIDAK_MEMADAI', $risk['backtest']['status']);
        $this->assertFalse($risk['backtest']['date_split_violation']);
        $this->assertFalse($risk['backtest']['point_in_time']);
        $this->assertLessThan($risk['backtest']['cutoff'], $risk['backtest']['train']['to']);

        $only = app(FeederRiskBaseline::class)->evaluate(CarbonImmutable::parse(self::AS_OF), Penyulang::query()->where('kode_penyulang', 'JAIPONG')->value('id'));
        $this->assertSame(['JAIPONG'], array_column($only['rows'], 'key'));
    }

    public function test_backtest_uses_time_split_only_and_spearman_is_sane(): void
    {
        foreach (['REOG' => 14, 'JAIPONG' => 10, 'KECAK' => 6, 'SAMAN' => 2] as $feeder => $n) {
            $this->incidents($feeder, $n, '2026-05-01', 'BINATANG');
            $this->incidents($feeder, $n, '2026-09-01', 'BINATANG');
        }
        $bt = app(FeederRiskBaseline::class)->backtest(CarbonImmutable::parse(self::AS_OF));
        $this->assertSame('DESKRIPTIF', $bt['status']);
        $this->assertFalse($bt['date_split_violation']);
        $this->assertSame(32, $bt['train']['events']);
        $this->assertSame(32, $bt['evaluation']['events']);
        $this->assertSame(1.0, $bt['spearman']);

        $this->assertSame(1.0, FeederRiskBaseline::spearman(['a' => 1, 'b' => 2, 'c' => 3], ['a' => 10, 'b' => 20, 'c' => 30]));
        $this->assertSame(-1.0, FeederRiskBaseline::spearman(['a' => 1, 'b' => 2, 'c' => 3], ['a' => 3, 'b' => 2, 'c' => 1]));
        $this->assertNull(FeederRiskBaseline::spearman(['a' => 1, 'b' => 1, 'c' => 1], ['a' => 3, 'b' => 2, 'c' => 1]));
    }

    public function test_unvalidated_internal_reports_are_never_labels(): void
    {
        $this->incidents('REOG', 1, '2026-10-01', 'BINATANG');
        $account = $this->fieldAccount($this->poskoTeam, 'POSKO_WP08');
        config(['incident.reporting.enabled' => true]);
        $this->withHeader('Authorization', 'Bearer '.$account->createToken('HP', ['field'])->plainTextToken)->withHeader('Accept', 'application/json')
            ->post('/api/v1/mobile/incidents', ['client_request_id' => 'wp08-a', 'penyulang_id' => $this->penyulang->id, 'occurred_at' => '2026-10-20 07:00', 'description' => 'Trip penyulang', 'latitude' => -5.2, 'longitude' => 105.7, 'photos' => [$this->photo()]])
            ->assertCreated();
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        $risk = app(FeederRiskBaseline::class)->evaluate(CarbonImmutable::parse(self::AS_OF));
        $this->assertSame(1, $risk['observation']['events'], 'Laporan internal MENUNGGU tidak menjadi label.');
    }

    public function test_readiness_wraps_gate_without_weakening_it(): void
    {
        $this->incidents('REOG', 3, '2026-09-01', null);
        $this->incidents('KECAK', 2, '2026-09-01', 'PETIR');
        $r = app(DataReadinessSummary::class)->summarize();

        $this->assertFalse($r['gate']['training_ready']);
        $this->assertFalse($r['gate']['operational_approved']);
        $this->assertSame(5, $r['history']['events']);
        $this->assertSame(3, $r['history']['cause_unknown']);
        $this->assertSame(2, $r['history']['feeders']);
        $this->assertSame('TIDAK_ADA', $r['history']['coordinates']);
        $this->assertNotEmpty($r['blockers']['training']);
        $this->assertNotEmpty($r['blockers']['operational']);
        $this->assertContains('maintenance_history', array_column($r['criteria'], 'key'));
    }

    public function test_priority_preview_is_read_only_and_never_classifies_unknown_vegetation(): void
    {
        $this->incidents('REOG', 5, '2026-09-01', 'BINATANG');
        $this->vegetation(['kondisi_raw' => 'UNKNOWN']);
        $this->apkuk(['section' => 'SEC 1']);
        $tables = ['work_orders', 'work_order_apkuk_targets', 'apkuk_generation_runs', 'apkuk_shift_allocations', 'shift_instances', 'audit_logs'];
        $before = collect($tables)->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()]);

        $risk = app(FeederRiskBaseline::class)->evaluate(CarbonImmutable::parse(self::AS_OF));
        $p = app(PriorityRecommendation::class)->preview($risk);

        $this->assertFalse($p['issues_work_orders']);
        $this->assertSame('PREVIEW', $p['posko']['status']);
        $this->assertSame('MANUAL', $p['harsus']['status']);
        $this->assertSame('REOG', $p['inspeksi']['items'][0]['key']);
        $this->assertSame(0, $p['inspeksi']['items'][0]['inspections_90d']);
        if ($p['row']['status'] === 'PREVIEW') {
            $this->assertSame('TIDAK_DIPAKAI', $p['row']['vegetation_source']['status']);
            $this->assertSame(0, $p['row']['approved_findings']);
        }
        $this->assertEquals($before, collect($tables)->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()]), 'Pratinjau tidak menulis apa pun.');
    }

    public function test_effectiveness_counts_physical_completion_once_and_reports_insufficient_data(): void
    {
        $this->incidents('REOG', 4, '2026-03-01', 'BINATANG');
        $real = $this->wo('REAL-1', 'SELESAI', '2026-05-10', 'Pemasangan selesai');
        $this->wo('UJI-1', 'SELESAI', '2026-05-11', 'UJI INTEGRASI WP-04');
        $this->wo('DEMO-1', 'SELESAI', '2026-05-11', '[DEMO] contoh');
        $this->wo('FWD-1', 'SELESAI_DITERUSKAN', '2026-05-12', null);
        $this->wo('BTL-1', 'DIBATALKAN', null, null);
        // Reopen: riwayat status tidak menambah hitungan.
        foreach (['SELESAI', 'DIKERJAKAN', 'SELESAI'] as $i => $status) {
            DB::table('work_order_status_logs')->insert(['work_order_id' => $real->id, 'action' => 'STATUS', 'to_status' => $status, 'created_at' => now()->subMinutes(10 - $i)]);
        }

        $e = app(MaintenanceEffectiveness::class)->evaluate(CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse(self::AS_OF));
        $this->assertSame('DATA_TIDAK_MEMADAI', $e['status']);
        $this->assertSame(1, $e['completed']);
        $this->assertSame(['selesai_diteruskan' => 1, 'dibatalkan' => 1, 'uji_integrasi' => 2], $e['exclusions']);
        $this->assertStringContainsString('Realisasi belum cukup', $e['reason']);
        $group = $e['groups'][0];
        $this->assertSame('REOG', $group['key']);
        $this->assertSame(4, $group['before']);
        $this->assertTrue($group['mature']);
        $this->assertSame(0, $group['after']);
        $this->assertStringContainsString('tidak membuktikan sebab-akibat', $e['caveat']);
    }

    public function test_effectiveness_becomes_descriptive_only_with_enough_mature_realisation(): void
    {
        $i = 0;
        foreach (['REOG' => 4, 'JAIPONG' => 3, 'KECAK' => 3] as $feeder => $n) {
            $penyulang = Penyulang::query()->where('kode_penyulang', $feeder)->value('id');
            for ($k = 0; $k < $n; $k++) {
                $this->wo('OK-'.(++$i), 'SELESAI', '2026-04-1'.$k, null, $penyulang);
            }
        }
        $this->wo('BARU-1', 'SELESAI', '2026-10-01', null);

        $e = app(MaintenanceEffectiveness::class)->evaluate(CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse(self::AS_OF));
        $this->assertSame('DESKRIPTIF', $e['status']);
        $this->assertSame(11, $e['completed']);
        $this->assertSame(3, $e['mature_groups']);
        $reog = collect($e['groups'])->firstWhere('key', 'REOG');
        $this->assertSame(5, $reog['completed'], 'Satu kelompok per penyulang; acuan = penyelesaian pertama.');
        $this->assertSame('2026-04-10', $reog['first_completed']);
        $this->assertTrue($reog['mature']);
    }

    public function test_intelligence_page_tabs_render_for_admin_only_and_show_preview_status(): void
    {
        $this->incidents('REOG', 2, '2026-09-01', 'BINATANG');
        foreach (['risiko', 'histori', 'prioritas', 'efektivitas', 'kesiapan', 'penjelasan'] as $tab) {
            $this->actingAs($this->admin)->get(route('admin.intelligence.index', ['tab' => $tab]))->assertOk()
                ->assertSee('data-intelligence-tab="'.$tab.'"', false)
                ->assertSee('data-intelligence-operational="false"', false);
        }
        $this->actingAs($this->admin)->get(route('admin.intelligence.index', ['tab' => 'risiko']))
            ->assertSee('data-probability-status="TIDAK_TERSEDIA"', false)->assertSee('Bukan probabilitas');
        $this->actingAs($this->admin)->get(route('admin.intelligence.index', ['tab' => 'efektivitas']))
            ->assertSee('data-effectiveness-status="DATA_TIDAK_MEMADAI"', false);
        $this->actingAs($this->admin)->get(route('admin.intelligence.index', ['tab' => 'prioritas']))
            ->assertSee('data-priority-issues-wo="false"', false);

        $field = $this->fieldAccount($this->poskoTeam, 'POSKO_INTEL');
        $this->actingAs($field)->get(route('admin.intelligence.index'))->assertForbidden();
    }

    private function incidents(string $feeder, int $count, string $date, ?string $cause): void
    {
        static $seq = 0;
        for ($i = 0; $i < $count; $i++) {
            $seq++;
            DB::table('gangguans')->insert([
                'id_gangguan' => 'WP08-'.$seq, 'tanggal_kejadian' => CarbonImmutable::parse($date)->addDays($i)->toDateString(), 'penyulang' => $feeder,
                'lepas' => '10:00:00', 'masuk' => '11:00:00', 'penyebab' => $cause, 'sumber_data' => 'PLN_PUSAT', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function wo(string $code, string $status, ?string $completedDate, ?string $notes, ?string $penyulangId = null): WorkOrder
    {
        return WorkOrder::create([
            'code' => 'WO-'.$code, 'team_type' => WorkOrder::TEAM_HARSUS, 'work_type' => WorkOrder::TYPE_PEKERJAAN_KHUSUS, 'source' => WorkOrder::SOURCE_ADMIN_MANUAL,
            'status' => $status, 'penyulang_id' => $penyulangId ?? $this->penyulang->id, 'work_date' => $completedDate ?? '2026-05-01',
            'completed_at' => $completedDate ? CarbonImmutable::parse($completedDate.' 10:00', 'Asia/Jakarta')->utc() : null, 'notes' => $notes,
        ]);
    }
}
