<?php

namespace Tests\Feature\Ml;

use App\Services\Apkuk\SectionPoskoMap;
use App\Services\Ml\Capture\PointInTimeCapture;
use App\Services\Ml\Validation\MlValidationGate;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Sprint 08: gerbang validasi ML berikutnya. Data sintetis; tidak melatih, tidak menulis artefak,
 * dan training_ready/point_in_time_valid tetap false walau bukti teknis lengkap.
 */
class MlValidationGateTest extends TestCase
{
    use RefreshDatabase;

    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir().'/ml-gate-'.uniqid();
        File::ensureDirectoryExists($this->storage);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    private function event(string $id, string $date, ?string $cause): void
    {
        DB::table('gangguans')->insert(['id_gangguan' => $id, 'tanggal_kejadian' => $date, 'penyulang' => 'REOG', 'penyebab' => $cause,
            'sumber_data' => 'PLN_PUSAT', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_short_history_with_gap_and_unlabeled_events_is_not_met_and_never_training_ready(): void
    {
        $this->event('G1', '2026-01-10', 'BINATANG');
        $this->event('G2', '2026-03-05', null);
        $this->event('G3', '2026-04-20', 'POHON');

        $report = (new MlValidationGate)->evaluate($this->storage, CarbonImmutable::parse('2026-12-11'));

        $this->assertFalse($report['training_ready']);
        $this->assertFalse($report['point_in_time_valid']);
        $c = $report['criteria'];
        $this->assertSame(MlValidationGate::NOT_MET, $c['data_availability']['status']);
        $this->assertSame(['2026-02'], $c['data_availability']['evidence']['empty_months']);
        $this->assertSame(MlValidationGate::NOT_MET, $c['label_coverage']['status']);
        $this->assertSame(1, $c['label_coverage']['evidence']['cause_empty']);
        $this->assertSame(MlValidationGate::NOT_MET, $c['pit_capture_history']['status']);
        $this->assertSame(MlValidationGate::NOT_MET, $c['minimum_dataset']['status']);
        $this->assertSame(['2026-03', '2026-04'], $c['label_maturity']['evidence']['immature_months']);
        $this->assertSame(['2026-03' => 1.0], $c['label_coverage']['evidence']['months_over_unlabeled_limit']);
        $this->assertSame(MlValidationGate::NOT_MET, $c['maintenance_history']['status']);
        $this->assertFalse($report['operational_approved']);
        $this->assertSame(MlValidationGate::NOT_MET, $c['feature_availability_contract']['status']);
        $this->assertSame(MlValidationGate::UNDEFINED, $c['acceptance_checklist']['status']);
        $this->assertSame(MlValidationGate::UNDEFINED, $report['purposes']['candidate_prioritisation']['status']);
        $this->assertSame(['risk_prediction', 'candidate_prioritisation', 'maintenance_effectiveness'], array_keys($report['purposes']));
    }

    public function test_complete_evidence_still_leaves_acceptance_undefined_and_training_not_ready(): void
    {
        $date = CarbonImmutable::parse('2025-01-15');
        for ($i = 0; $i < 15; $i++) {
            $this->event('G'.$i, $date->addMonths($i)->toDateString(), 'BINATANG');
        }
        // Capture nyata (terverifikasi SHA-256); folder kosong berpola pit-* tidak dihitung.
        File::ensureDirectoryExists($this->storage.'/app/private/ml-captures/pit-20260101T000000Z-000000000000');
        $capture = new PointInTimeCapture;
        $capture->write($this->storage, $capture->collect(SectionPoskoMap::load()), CarbonImmutable::parse('2026-12-01'));
        DB::table('gangguans')->where('id_gangguan', 'G3')->update(['penyebab' => 'POHON']);
        $capture->write($this->storage, $capture->collect(SectionPoskoMap::load()), CarbonImmutable::parse('2026-12-08'));
        File::ensureDirectoryExists($this->storage.'/app/private/ml-experiments/ml01-exp-x');

        $report = (new MlValidationGate)->evaluate($this->storage, CarbonImmutable::parse('2026-12-11'));

        $c = $report['criteria'];
        $this->assertSame(MlValidationGate::MET, $c['data_availability']['status']);
        $this->assertSame(MlValidationGate::MET, $c['label_coverage']['status']);
        $this->assertSame(MlValidationGate::MET, $c['pit_capture_history']['status']);
        $this->assertSame(2, $c['pit_capture_history']['evidence']['captures']);
        $this->assertSame(1, $c['pit_capture_history']['evidence']['unverified_folders']);
        $this->assertSame(MlValidationGate::THRESHOLD_PROPOSED, $c['pit_capture_history']['threshold']['status']);
        $this->assertSame(MlValidationGate::MET, $c['classification_change_observation']['status']);
        $this->assertSame(1, $c['classification_change_observation']['evidence']['cause_class_changes_observed']);
        $this->assertSame(MlValidationGate::MET, $c['minimum_dataset']['status']);
        $this->assertSame(MlValidationGate::THRESHOLD_PROPOSED, $c['minimum_dataset']['threshold']['status']);
        // Ketersediaan data tidak sama dengan kelengkapan observasi.
        $this->assertSame(MlValidationGate::NOT_MET, $c['observation_completeness']['status']);
        $this->assertSame(MlValidationGate::UNDEFINED, $c['grain_alignment']['status']);
        $this->assertFalse($report['operational_approved']);
        $this->assertSame(MlValidationGate::MET, $c['baseline_comparison']['status']);
        $this->assertSame(MlValidationGate::UNDEFINED, $c['acceptance_checklist']['status']);
        $this->assertFalse($report['training_ready']);
        $this->assertFalse($report['point_in_time_valid']);
    }

    public function test_field_completeness_and_first_availability_are_reported_without_filling_gaps(): void
    {
        $now = now();
        DB::table('gangguans')->insert([
            // Terlihat hari yang sama: dalam lag.
            ['id_gangguan' => 'F1', 'tanggal_kejadian' => '2026-12-01', 'penyulang' => 'REOG', 'lepas' => '10:00:00', 'penyebab' => 'BINATANG',
                'sumber_data' => 'PLN_PUSAT', 'created_at' => '2026-12-01 12:00:00', 'updated_at' => $now],
            // Backfill: kejadian Januari baru terlihat Desember; jam lepas kosong.
            ['id_gangguan' => 'F2', 'tanggal_kejadian' => '2026-01-05', 'penyulang' => 'REOG', 'lepas' => null, 'penyebab' => null,
                'sumber_data' => 'PLN_PUSAT', 'created_at' => '2026-12-01 12:00:00', 'updated_at' => $now],
            // Penyulang kosong; terlihat sebelum tanggal kejadian (jam/tanggal tidak konsisten).
            ['id_gangguan' => 'F3', 'tanggal_kejadian' => '2026-12-05', 'penyulang' => null, 'lepas' => '01:00:00', 'penyebab' => 'POHON',
                'sumber_data' => 'PLN_PUSAT', 'created_at' => '2026-12-01 12:00:00', 'updated_at' => $now],
        ]);

        $c = (new MlValidationGate)->evaluate($this->storage, CarbonImmutable::parse('2026-12-11'))['criteria'];

        $this->assertSame(MlValidationGate::NOT_MET, $c['field_completeness']['status']);
        $this->assertSame(2, $c['field_completeness']['evidence']['missing_core']);
        $this->assertSame(1, $c['field_completeness']['evidence']['missing_by_column']['lepas']);
        $this->assertSame(1, $c['field_completeness']['evidence']['missing_by_column']['penyulang']);
        $this->assertSame(1, $c['field_completeness']['evidence']['missing_by_column']['penyebab']);
        $this->assertSame(['seen_within_lag' => 1, 'backfilled' => 1, 'seen_before_event_date' => 1],
            array_intersect_key($c['first_availability']['evidence'], array_flip(['seen_within_lag', 'backfilled', 'seen_before_event_date'])));
        $this->assertSame(MlValidationGate::NOT_MET, $c['first_availability']['status']);
        $this->assertSame(3, DB::table('gangguans')->count());
        $this->assertNull(DB::table('gangguans')->where('id_gangguan', 'F2')->value('lepas'));
    }

    public function test_command_is_read_only_and_writes_no_artifacts(): void
    {
        $this->event('G1', '2026-01-10', 'BINATANG');
        $before = File::allFiles(storage_path('app'));
        $writes = [];
        DB::listen(function ($q) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete)\b/i', $q->sql)) {
                $writes[] = $q->sql;
            }
        });

        $this->assertSame(0, Artisan::call('ml:validation-gate', ['--json' => true]));
        $json = json_decode(Artisan::output(), true);

        $this->assertFalse($json['training_ready']);
        $this->assertSame([], $writes);
        $this->assertCount(count($before), File::allFiles(storage_path('app')));
    }
}
