<?php

namespace App\Services\Ml\Validation;

use App\Enums\WorkOrderStatus;
use App\Services\Apkuk\SectionPoskoMap;
use App\Services\Ml\Capture\PointInTimeCapture;
use App\Services\Ml\Dataset\DatasetParameters;
use App\Services\Ml\Dataset\DatasetSourceReader;
use App\Services\Ml\Dataset\TemporalEvaluationContract;
use App\Services\Ml\Experiment\RetrospectiveExperimentPlanner;
use App\Services\ShiftService;
use App\Support\PenyulangName;
use App\Support\TestWorkOrder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Gerbang validasi ML berikutnya (BACA SAJA): bukti teknis yang ada vs yang belum, per syarat.
 *
 * Status: MET (terbukti dari data/kode terhadap ambang yang tercantum), NOT_MET (belum terbukti),
 * UNDEFINED (butuh keputusan bisnis ML-0; tidak dikarang). Ambang angka di sini (2 capture,
 * 12 bulan matang) adalah USULAN SEMENTARA, bukan kriteria yang disahkan; MET terhadap ambang
 * usulan tidak berarti valid point-in-time. training_ready, point_in_time_valid, dan
 * operational_approved SELALU false: gerbang ini hanya melaporkan. Tidak menulis artefak, tidak
 * melatih, tidak menyetel ulang model pada fold uji yang sudah pernah dilihat.
 */
final class MlValidationGate
{
    public const VERSION = 'ml.validation_gate.v2';

    public const MET = 'MET';

    public const NOT_MET = 'NOT_MET';

    public const UNDEFINED = 'UNDEFINED';

    public const THRESHOLD_PROPOSED = 'USULAN_SEMENTARA';

    /** Satu siklus musiman (dipakai blocker SHORT_MATURE_HISTORY yang sudah ada); usulan, belum disahkan. */
    public const MIN_MATURE_MONTHS = 12;

    /** Minimal dua capture agar koreksi antar-waktu dapat diamati; usulan, belum disahkan. */
    public const MIN_PIT_CAPTURES = 2;

    /** @return array<string, mixed> */
    public function evaluate(string $storagePath, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now(ShiftService::TIMEZONE);
        $params = new DatasetParameters;
        $data = $this->dataAvailability($params);
        $pit = $this->pitHistory($storagePath);
        $mapping = $this->eventSectionMapping();
        $work = $this->maintenanceHistory();
        $fields = $this->fieldCompleteness();
        $experiments = count(glob($storagePath.'/app/private/ml-experiments/*', GLOB_ONLYDIR) ?: []);

        $criteria = [
            'data_availability' => [
                'status' => $data['events'] > 0 && $data['empty_months'] === [] ? self::MET : self::NOT_MET,
                'evidence' => array_diff_key($data, ['months' => 1]),
                'note' => 'Hanya berarti ada kejadian tercatat di setiap bulan rentang; bukan bukti kelengkapan observasi.',
            ],
            'observation_completeness' => [
                'status' => self::NOT_MET,
                'evidence' => ['verified_by_data_owner' => false, 'last_synced_at' => $data['last_synced_at']],
                'note' => 'Kelengkapan pencatatan gangguan per periode belum dikonfirmasi pemilik data (last_synced_at bukan bukti cakupan).',
            ],
            'label_coverage' => [
                'status' => $data['events'] > 0 && $data['cause_empty'] === 0 ? self::MET : self::NOT_MET,
                'evidence' => ['events' => $data['events'], 'cause_filled' => $data['events'] - $data['cause_empty'], 'cause_empty' => $data['cause_empty'],
                    'months_over_unlabeled_limit' => $data['months_over_unlabeled_limit'], 'max_unlabeled_share' => $params->maxUnlabeledShare],
                'note' => 'Penyebab kosong menjadi UNLABELED dan tidak dikarang. Batas porsi tanpa label per bulan mengikuti parameter default ML-01.',
            ],
            'label_maturity' => [
                'status' => $data['immature_months'] === [] ? self::MET : self::NOT_MET,
                'evidence' => ['immature_months' => $data['immature_months'], 'horizon_days' => $params->horizonDays],
                'note' => 'Bulan yang jendela labelnya belum lewat terhadap kejadian terakhir tidak boleh dipakai sebagai label.',
            ],
            'field_completeness' => [
                'status' => $fields['events'] > 0 && $fields['missing_core'] === 0 ? self::MET : self::NOT_MET,
                'evidence' => $fields,
                'note' => 'Kolom inti (tanggal, penyulang, jam lepas) wajib untuk setiap target; kolom lain dilaporkan saja. Nilai kosong tidak diisi atau ditebak.',
            ],
            'first_availability' => [
                'status' => self::NOT_MET,
                'evidence' => $fields['first_seen'],
                'note' => 'created_at gangguan = pertama kali terlihat di database ini (upsert tidak mengubahnya). Kejadian yang terlihat jauh setelah terjadi adalah backfill: tanggal tersedianya tidak diketahui, sehingga fitur dan label dari kejadian itu tidak point-in-time.',
            ],
            'event_section_mapping' => [
                'status' => self::NOT_MET,
                'evidence' => $mapping,
                'note' => 'Section kejadian diturunkan dari keypoint_pusat; interpretasi ini belum disahkan (SECTION_JOIN_UNVALIDATED).',
            ],
            'feature_availability_contract' => [
                'status' => self::NOT_MET,
                'evidence' => ['retrospective_allowlist' => RetrospectiveExperimentPlanner::featureAllowlist($params), 'known_at_timestamps' => false],
                'note' => 'Allowlist fitur retrospektif ada, tetapi tidak ada stempel kapan penyebab/Section diketahui sebelum capture PIT.',
            ],
            'pit_capture_history' => [
                'status' => $pit['captures'] >= self::MIN_PIT_CAPTURES ? self::MET : self::NOT_MET,
                'threshold' => ['min_captures' => self::MIN_PIT_CAPTURES, 'status' => self::THRESHOLD_PROPOSED],
                'evidence' => $pit,
                'note' => 'Terpenuhinya jumlah capture tidak membuktikan validitas point-in-time; lamanya riwayat yang cukup belum disahkan (ML-0).',
            ],
            'classification_change_observation' => [
                'status' => $pit['captures_with_diff'] > 0 ? self::MET : self::NOT_MET,
                'evidence' => ['captures_with_diff' => $pit['captures_with_diff'], 'cause_class_changes_observed' => $pit['cause_class_changes']],
                'note' => 'Perubahan klasifikasi penyebab hanya dapat diamati antar-capture PIT; sebelum capture pertama tidak dapat direkonstruksi.',
            ],
            'minimum_dataset' => [
                'status' => $data['mature_months'] >= self::MIN_MATURE_MONTHS ? self::MET : self::NOT_MET,
                'threshold' => ['min_mature_months' => self::MIN_MATURE_MONTHS, 'status' => self::THRESHOLD_PROPOSED],
                'evidence' => ['mature_months_estimate' => $data['mature_months']],
                'note' => 'Jumlah minimum kejadian positif dan bulan matang resmi belum disahkan.',
            ],
            'maintenance_history' => [
                'status' => $work['completed_total'] > 0 ? self::MET : self::NOT_MET,
                'evidence' => $work,
                'note' => 'Efektivitas pemeliharaan butuh WO selesai fisik yang terkait aset/Section; WO dibatalkan, selesai-diteruskan (limpahan), dan WO uji tidak dihitung.',
            ],
            'grain_alignment' => [
                'status' => self::UNDEFINED,
                'evidence' => ['dataset_grain' => DatasetParameters::GRAIN, 'dataset_target' => DatasetParameters::TARGET, 'apkuk_work_grain' => 'TIANG_PER_SHIFT'],
                'note' => 'Model Section-minggu untuk gangguan BINATANG tidak langsung memilih tiang APKUK per shift; cara menurunkannya butuh keputusan ML-0.',
            ],
            'temporal_evaluation_contract' => [
                'status' => self::MET,
                'evidence' => ['contract' => TemporalEvaluationContract::VERSION, 'experiment_contract' => RetrospectiveExperimentPlanner::CONTRACT_VERSION],
                'note' => 'Fold uji yang sudah dilihat ML-02 tidak boleh dipakai untuk tuning lagi; evaluasi berikutnya butuh periode baru.',
            ],
            'baseline_comparison' => [
                'status' => $experiments > 0 ? self::MET : self::NOT_MET,
                'evidence' => ['experiment_runs_stored' => $experiments],
                'note' => 'Baseline retrospektif ada; tidak membuktikan kinerja operasional.',
            ],
            'acceptance_checklist' => [
                'status' => self::UNDEFINED,
                'evidence' => [],
                'note' => 'Target, grain, horizon, metrik utama, dan ambang lulus belum disahkan (ML-0). Tidak dikarang.',
            ],
        ];

        return [
            'version' => self::VERSION,
            'evaluated_at' => $now->toIso8601String(),
            'training_ready' => false,
            'point_in_time_valid' => false,
            'operational_approved' => false,
            'criteria' => $criteria,
            'purposes' => [
                'risk_prediction' => [
                    'status' => self::NOT_MET,
                    'needs' => ['ML-0 disahkan', 'riwayat PIT berkelanjutan', 'validasi join Section kejadian', 'konfirmasi kelengkapan pencatatan gangguan'],
                ],
                'candidate_prioritisation' => [
                    'status' => self::UNDEFINED,
                    'needs' => ['aturan prioritas bisnis yang disahkan', 'definisi hasil yang dinilai (bukan sekadar risiko)', 'kuota dan kepemilikan kandidat yang final'],
                ],
                'maintenance_effectiveness' => [
                    'status' => self::NOT_MET,
                    'evidence' => ['completed_work_orders' => $work['completed_total']],
                    'needs' => ['histori WO selesai yang cukup', 'identitas aset/Section yang stabil antara WO dan gangguan', 'jendela pengamatan pasca-pekerjaan yang disahkan'],
                ],
            ],
        ];
    }

    /** Ambang hari untuk menandai kejadian sebagai backfill (dilihat jauh setelah terjadi); pelaporan saja. */
    public const BACKFILL_LAG_DAYS = 7;

    /**
     * Kelengkapan kolom per kejadian dan lag pertama-terlihat (created_at − tanggal_kejadian). Baca saja.
     *
     * @return array<string, mixed>
     */
    private function fieldCompleteness(): array
    {
        $missing = ['tanggal_kejadian' => 0, 'penyulang' => 0, 'lepas' => 0, 'masuk' => 0, 'penyebab' => 0, 'keypoint_pusat' => 0, 'no_tiang' => 0, 'peralatan' => 0];
        $events = $core = $backfilled = $sameWeek = $negativeLag = 0;
        $firstSeenMin = $firstSeenMax = null;
        foreach (DB::table('gangguans')->select(['tanggal_kejadian', 'penyulang', 'lepas', 'masuk', 'penyebab', 'keypoint_pusat', 'no_tiang', 'peralatan', 'created_at'])
            ->orderBy('id_gangguan')->cursor() as $row) {
            $events++;
            $rowMissingCore = false;
            foreach ($missing as $column => $count) {
                if (trim((string) $row->{$column}) === '') {
                    $missing[$column]++;
                    $rowMissingCore = $rowMissingCore || in_array($column, ['tanggal_kejadian', 'penyulang', 'lepas'], true);
                }
            }
            $core += $rowMissingCore ? 1 : 0;
            if ($row->created_at === null || $row->tanggal_kejadian === null) {
                continue;
            }
            $seen = CarbonImmutable::parse((string) $row->created_at);
            $firstSeenMin = $firstSeenMin === null || $seen->lessThan($firstSeenMin) ? $seen : $firstSeenMin;
            $firstSeenMax = $firstSeenMax === null || $seen->greaterThan($firstSeenMax) ? $seen : $firstSeenMax;
            $lag = CarbonImmutable::parse(substr((string) $row->tanggal_kejadian, 0, 10))->diffInDays($seen, false);
            match (true) {
                $lag < 0 => $negativeLag++,
                $lag > self::BACKFILL_LAG_DAYS => $backfilled++,
                default => $sameWeek++,
            };
        }

        return [
            'events' => $events,
            'missing_core' => $core,
            'missing_by_column' => $missing,
            'first_seen' => [
                'first_seen_range' => [$firstSeenMin?->toDateString(), $firstSeenMax?->toDateString()],
                'seen_within_lag' => $sameWeek,
                'backfilled' => $backfilled,
                'seen_before_event_date' => $negativeLag,
                'backfill_lag_days' => self::BACKFILL_LAG_DAYS,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function dataAvailability(DatasetParameters $params): array
    {
        $months = [];
        $unlabeled = [];
        foreach (DB::table('gangguans')->whereNotNull('tanggal_kejadian')->select(['tanggal_kejadian', 'penyebab'])->orderBy('id_gangguan')->cursor() as $row) {
            $month = substr((string) $row->tanggal_kejadian, 0, 7);
            $months[$month] = ($months[$month] ?? 0) + 1;
            $unlabeled[$month] = ($unlabeled[$month] ?? 0) + (trim((string) $row->penyebab) === '' ? 1 : 0);
        }
        ksort($months);
        $min = array_key_first($months);
        $max = DB::table('gangguans')->max('tanggal_kejadian');
        $empty = [];
        $immature = [];
        $overLimit = [];
        $mature = 0;
        if ($min !== null && $max !== null) {
            $lastMature = CarbonImmutable::parse(substr((string) $max, 0, 10))->subDays($params->horizonDays)->startOfMonth();
            $cursor = CarbonImmutable::parse($min.'-01');
            $end = CarbonImmutable::parse(substr((string) $max, 0, 10))->startOfMonth();
            while ($cursor <= $end) {
                $key = $cursor->format('Y-m');
                $count = $months[$key] ?? 0;
                $share = $count > 0 ? ($unlabeled[$key] ?? 0) / $count : 0.0;
                if ($count === 0) {
                    $empty[] = $key;
                }
                if ($cursor >= $lastMature) {
                    $immature[] = $key;
                } elseif ($count > 0 && $share <= $params->maxUnlabeledShare) {
                    $mature++;
                }
                if ($count > 0 && $share > $params->maxUnlabeledShare) {
                    $overLimit[$key] = round($share, 3);
                }
                $cursor = $cursor->addMonth();
            }
        }

        return [
            'events' => DB::table('gangguans')->count(),
            'first_event' => $min === null ? null : substr((string) DB::table('gangguans')->min('tanggal_kejadian'), 0, 10),
            'last_event' => $max === null ? null : substr((string) $max, 0, 10),
            'months_in_range' => count($months) + count($empty),
            'empty_months' => $empty,
            'immature_months' => $immature,
            'months_over_unlabeled_limit' => $overLimit,
            'without_date' => DB::table('gangguans')->whereNull('tanggal_kejadian')->count(),
            'cause_empty' => DB::table('gangguans')->where(fn ($q) => $q->whereNull('penyebab')->orWhere('penyebab', ''))->count(),
            'mature_months' => $mature,
            'last_synced_at' => DB::table('gangguans')->max('last_synced_at'),
        ];
    }

    /** @return array<string, int> metode resolusi Section kejadian → jumlah */
    private function eventSectionMapping(): array
    {
        $reference = DatasetSourceReader::sectionIndex(SectionPoskoMap::load());
        $counts = [];
        foreach (DB::table('gangguans')->select(['keypoint_pusat', 'penyulang'])->orderBy('id_gangguan')->cursor() as $row) {
            [, $method] = DatasetSourceReader::resolveSection($reference['index'], $reference['held'], $row->keypoint_pusat, PenyulangName::canonical($row->penyulang));
            $counts[$method] = ($counts[$method] ?? 0) + 1;
        }
        ksort($counts);

        return $counts;
    }

    /** @return array<string, mixed> */
    private function maintenanceHistory(): array
    {
        // Hanya realisasi fisik: SELESAI, bukan WO uji. SELESAI_DITERUSKAN (dilimpahkan) dan DIBATALKAN dilaporkan terpisah.
        $selesai = WorkOrderStatus::Selesai->value;
        $byTeam = TestWorkOrder::excludeTests(DB::table('work_orders')->where('status', $selesai))
            ->selectRaw('team_type, count(*) as n')->groupBy('team_type')->pluck('n', 'team_type')->map(fn ($n) => (int) $n)->all();
        ksort($byTeam);

        return [
            'completed_total' => array_sum($byTeam),
            'completed_by_team' => $byTeam,
            'forwarded_excluded' => DB::table('work_orders')->where('status', WorkOrderStatus::SelesaiDiteruskan->value)->count(),
            'test_excluded' => TestWorkOrder::onlyTests(DB::table('work_orders')->where('status', $selesai))->count(),
            'cancelled_excluded' => DB::table('work_orders')->where('status', WorkOrderStatus::Dibatalkan->value)->count(),
        ];
    }

    /** @return array<string, mixed> */
    private function pitHistory(string $storagePath): array
    {
        $dirs = glob($storagePath.'/'.PointInTimeCapture::DIR.'/pit-*', GLOB_ONLYDIR) ?: [];
        sort($dirs);
        $capture = new PointInTimeCapture;
        $verified = 0;
        $withDiff = 0;
        $causeChanges = 0;
        $stamps = [];
        foreach ($dirs as $dir) {
            $loaded = $capture->verify($dir);
            if ($loaded === null) {
                continue;
            }
            $verified++;
            $stamps[] = $loaded['manifest']['observed_at'] ?? null;
            $changes = $loaded['manifest']['changes'] ?? null;
            if (is_array($changes)) {
                $withDiff++;
                $causeChanges += (int) ($changes['events.csv']['cause_class_changed'] ?? 0);
            }
        }

        return ['captures' => $verified, 'unverified_folders' => count($dirs) - $verified, 'first' => $stamps[0] ?? null, 'last' => $stamps === [] ? null : end($stamps),
            'captures_with_diff' => $withDiff, 'cause_class_changes' => $causeChanges];
    }
}
