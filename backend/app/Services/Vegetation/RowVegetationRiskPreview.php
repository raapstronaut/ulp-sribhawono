<?php

namespace App\Services\Vegetation;

use App\Models\Penyulang;
use App\Models\WorkOrder;
use App\Models\WorkOrderLocationTarget;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Batch read-only ROW vegetation risk preview over every VegetasiSourceRow.
 *
 * Query cost: a fixed set of setup reads (feeders, both reference tables,
 * active ROW targets, schema checks) plus two streamed passes over
 * vegetasi_source_rows (identity pass, then data pass), each costing about
 * ceil(rows / chunk) + 1 queries. Queries grow with the number of chunks, never
 * per candidate (no N+1). Everything runs in one consistent read-only snapshot
 * (ReadOnlySnapshot) that is never committed.
 *
 * Output separates actual condition, hypothetical projection (information only,
 * never a forecast or dispatch permission), data quality, identity validity,
 * ranking eligibility and a follow-up indicator. It never creates WO, never feeds
 * the generator and never links INSPEKSI findings by GPS/label/text.
 */
final class RowVegetationRiskPreview
{
    public const STATUS_ASSESSED = 'ASSESSED';

    public const STATUS_UNKNOWN = 'UNKNOWN';

    public const STATUS_NEEDS_REVIEW = 'NEEDS_REVIEW';

    public const MAX_DETAIL_LIMIT = 100;

    public const CHUNK = 1000;

    public const CONFLICT_SAME_TREE = ActiveRowTargetIndex::CONFLICT_SAME_TARGET;

    public const CONFLICT_AT_POINT = ActiveRowTargetIndex::CONFLICT_AT_POINT;

    public const ISSUE_REFERENCES_UNAVAILABLE = 'REFERENCE_TABLES_UNAVAILABLE';

    // Follow-up indicators, in precedence order for the primary action.
    public const FOLLOW_UP_CLARIFY_SPS = 'KLARIFIKASI_PEMILIK_DATA_SPS';

    public const FOLLOW_UP_VERIFY_FEEDER = 'VERIFIKASI_MAPPING_PENYULANG';

    public const FOLLOW_UP_AWAIT_DISTANCE_SEMANTICS = 'MENUNGGU_KONFIRMASI_SEMANTIK_JARAK_DT8';

    public const FOLLOW_UP_VERIFY_REFERENCES = 'VERIFIKASI_REFERENSI_SPS';

    public const FOLLOW_UP_COMPLETE_DATA = 'LENGKAPI_DATA_PEMERIKSAAN';

    public const FOLLOW_UP_HELD_ACTIVE_WO = 'TERTAHAN_WO_ROW_AKTIF';

    public const FOLLOW_UP_ADMIN_REVIEW_BURUK = 'REVIEW_ADMIN_KONDISI_BURUK';

    public const FOLLOW_UP_MONITOR = 'PANTAU_ADVISORY';

    public const FOLLOW_UP_ORDER = [
        self::FOLLOW_UP_CLARIFY_SPS, self::FOLLOW_UP_VERIFY_FEEDER, self::FOLLOW_UP_AWAIT_DISTANCE_SEMANTICS,
        self::FOLLOW_UP_VERIFY_REFERENCES, self::FOLLOW_UP_COMPLETE_DATA, self::FOLLOW_UP_HELD_ACTIVE_WO,
        self::FOLLOW_UP_ADMIN_REVIEW_BURUK, self::FOLLOW_UP_MONITOR,
    ];

    public const BLOCK_IDENTITY_OR_DATA_CONFLICT = 'IDENTITAS_ATAU_DATA_KONFLIK';

    public const BLOCK_RISK_UNKNOWN = 'RISIKO_UNKNOWN';

    public const BLOCK_ACTIVE_ROW_WO = 'WO_ROW_AKTIF';

    /** Assessment issues that only affect the hypothetical projection or unused inputs. */
    private const NON_BLOCKING_ASSESSMENT_ISSUES = [
        'GROWTH_REFERENCE_MISSING_AMBIGUOUS_OR_UNVERIFIED',
        'PROJECTION_OVERFLOW',
        'POLE_DISTANCE_MISSING_OR_INVALID',
    ];

    private const IDENTITY_LOCATION_ISSUES = [
        RowVegetationCandidateAdapter::ISSUE_PENYULANG_UNRESOLVED,
        RowVegetationCandidateAdapter::ISSUE_PENYULANG_INACTIVE,
        RowVegetationCandidateAdapter::ISSUE_COORDINATE_INVALID,
    ];

    private const ISSUE_FOLLOW_UP = [
        RowVegetationCandidateAdapter::ISSUE_IDENTITY_CONFLICT => self::FOLLOW_UP_CLARIFY_SPS,
        RowVegetationCandidateAdapter::ISSUE_MEASUREMENT_CONFLICT => self::FOLLOW_UP_CLARIFY_SPS,
        RowVegetationCandidateAdapter::ISSUE_ID_FORMAT_SUSPECT => self::FOLLOW_UP_CLARIFY_SPS,
        RowVegetationCandidateAdapter::ISSUE_PENYULANG_AMBIGUOUS => self::FOLLOW_UP_VERIFY_FEEDER,
        RowVegetationCandidateAdapter::ISSUE_PENYULANG_UNRESOLVED => self::FOLLOW_UP_VERIFY_FEEDER,
        RowVegetationCandidateAdapter::ISSUE_PENYULANG_INACTIVE => self::FOLLOW_UP_VERIFY_FEEDER,
        RowVegetationCandidateAdapter::ISSUE_CABLE_SEMANTICS_UNVERIFIED => self::FOLLOW_UP_AWAIT_DISTANCE_SEMANTICS,
        'DISTANCE_REFERENCES_INVALID_OR_UNVERIFIED' => self::FOLLOW_UP_VERIFY_REFERENCES,
        'CABLE_DISTANCE_UNCLASSIFIED' => self::FOLLOW_UP_VERIFY_REFERENCES,
        self::ISSUE_REFERENCES_UNAVAILABLE => self::FOLLOW_UP_VERIFY_REFERENCES,
    ];

    public function __construct(
        private readonly VegetationRiskAssessment $assessment,
        private readonly RowVegetationPriorityRanking $ranking,
    ) {}

    /** @return array<string, mixed> */
    public function preview(int $days = 30, int $detailLimit = 20, int $chunk = self::CHUNK, ?string $asOf = null): array
    {
        if ($detailLimit < 1 || $detailLimit > self::MAX_DETAIL_LIMIT) {
            throw new InvalidArgumentException('Detail limit must be 1–'.self::MAX_DETAIL_LIMIT.'.');
        }
        if ($days < 0 || $days > 365) {
            throw new InvalidArgumentException('Projection horizon must be 0–365 days.');
        }
        if ($chunk < 1) {
            throw new InvalidArgumentException('Chunk size must be positive.');
        }
        $asOf ??= now('Asia/Jakarta')->toDateString();

        return ReadOnlySnapshot::run(DB::connection(), fn (): array => $this->build($days, $detailLimit, $chunk, $asOf));
    }

    /** @return array<string, mixed> */
    private function build(int $days, int $limit, int $chunk, string $asOf): array
    {
        $semantics = SpsVegetationSemantics::fromConfig();
        $adapter = new RowVegetationCandidateAdapter($semantics);
        $referencesAvailable = Schema::hasTable('vegetation_growth_references')
            && Schema::hasTable('vegetation_distance_references');
        $growth = $referencesAvailable
            ? DB::table('vegetation_growth_references')->get()->map(fn ($r) => (array) $r)->all() : [];
        $distances = $referencesAvailable
            ? DB::table('vegetation_distance_references')->get()->map(fn ($r) => (array) $r)->all() : [];
        $penyulangIndex = RowVegetationCandidateAdapter::penyulangIndex(Penyulang::query()->get());
        $active = new ActiveRowTargetIndex(WorkOrderLocationTarget::query()->whereNotNull('active_target_key')
            ->whereHas('workOrder', fn ($q) => $q->where('team_type', WorkOrder::TEAM_ROW))
            ->get(['target_key', 'target_type', 'latitude', 'longitude'])
            ->map(fn (WorkOrderLocationTarget $t) => $t->getAttributes()));

        // Identity pass: count rows per ID POHON with the exact PHP normalisation the
        // adapter and LocationTargetResolver use, so SQL trim() (spaces only) can never
        // split one identity into two candidates. Keys are strings with leading zeros.
        $rowsPerId = [];
        DB::table('vegetasi_source_rows')->select(['id', 'id_pohon_raw'])->lazyById($chunk)
            ->each(function ($row) use (&$rowsPerId): void {
                $id = RowVegetationCandidateAdapter::idPohon($row->id_pohon_raw);
                if ($id !== '') {
                    $rowsPerId[$id] = ($rowsPerId[$id] ?? 0) + 1;
                }
            });

        $state = [
            'summary' => [
                'rows_scanned' => 0, 'rejected_rows' => 0, 'rejected_by_reason' => [],
                'candidates' => 0, 'valid_candidates' => 0, 'data_complete' => 0,
                'by_status' => [self::STATUS_ASSESSED => 0, self::STATUS_UNKNOWN => 0, self::STATUS_NEEDS_REVIEW => 0],
                'requires_review' => 0, 'by_cable_category' => [], 'by_priority_hint' => [],
                'by_issue' => [], 'by_follow_up' => [], 'by_ranking_block' => [],
                'active_row_conflicts' => 0, 'rankable' => 0,
                // Observasi mentah SPS (semantik belum diverifikasi): tidak dipakai untuk status,
                // kategori, ranking, maupun dispatch. Hanya agar Admin melihat apa yang belum terpakai.
                'by_sps_kondisi_raw' => [],
                'section_raw_present' => 0, 'section_raw_missing' => 0,
            ],
            'top' => [], 'unknown' => [], 'review' => [], 'conflict' => [], 'rejected' => [],
        ];
        $groups = [];
        $consume = function (array $candidate) use (&$state, $growth, $distances, $days, $active, $limit, $referencesAvailable): void {
            $this->accumulate($state, $this->evaluate($candidate, $growth, $distances, $days, $active, $referencesAvailable), $limit);
        };

        DB::table('vegetasi_source_rows')->select(RowVegetationCandidateAdapter::COLUMNS)
            ->lazyById($chunk)
            ->each(function ($raw) use (&$state, &$groups, $rowsPerId, $adapter, $penyulangIndex, $consume, $limit, $asOf): void {
                $row = (array) $raw;
                $state['summary']['rows_scanned']++;
                if (($rejection = $adapter->rejection($row)) !== null) {
                    $state['summary']['rejected_rows']++;
                    $reason = $rejection['reason'];
                    $state['summary']['rejected_by_reason'][$reason] = ($state['summary']['rejected_by_reason'][$reason] ?? 0) + 1;
                    if (count($state['rejected']) < $limit) {
                        $state['rejected'][] = $rejection;
                    }

                    return;
                }
                $id = RowVegetationCandidateAdapter::idPohon($row['id_pohon_raw']);
                if (($rowsPerId[$id] ?? 1) > 1) {
                    $groups[$id][] = $row;

                    return;
                }
                $consume($adapter->adapt([$row], $penyulangIndex, $asOf));
            });
        uksort($groups, fn ($a, $b): int => strcmp((string) $a, (string) $b));
        foreach ($groups as $rows) {
            $consume($adapter->adapt($rows, $penyulangIndex, $asOf));
        }

        $summary = $state['summary'];
        foreach (['by_cable_category', 'by_priority_hint', 'by_issue', 'rejected_by_reason', 'by_follow_up', 'by_ranking_block', 'by_sps_kondisi_raw'] as $key) {
            ksort($summary[$key], SORT_STRING);
        }

        return [
            'read_only' => true,
            'generation_enabled' => false,
            'affects_generator' => false,
            'automatic_dispatch_allowed' => false,
            'as_of' => $asOf,
            'projection_days' => $days,
            'detail_limit' => $limit,
            'summary' => $summary,
            'ranking' => $this->ranking->rank($state['top'], $limit, $summary['rankable']),
            'unknown_sample' => $state['unknown'],
            'needs_review_sample' => $state['review'],
            'active_conflict_sample' => $state['conflict'],
            'rejected_sample' => $state['rejected'],
            'inspection_link_policy' => [
                'status' => 'NOT_LINKED',
                'rule' => 'EXPLICIT_ID_POHON_ONLY',
                'note' => 'Temuan INSPEKSI tidak dicocokkan ke ID POHON berdasarkan kedekatan GPS, label, atau deskripsi.',
            ],
            'provenance' => [
                'source_table' => 'vegetasi_source_rows',
                'identity' => 'ID_POHON',
                'identity_normalisation' => 'PHP trim() on the raw string; no numeric cast (leading zeros kept)',
                'semantics' => $semantics->describe(),
                'references_available' => $referencesAvailable,
                'growth_references' => count($growth),
                'growth_references_verified' => count(array_filter($growth, fn (array $r) => in_array($r['is_verified'] ?? false, [true, 1, '1'], true))),
                'distance_references' => count($distances),
                'distance_references_verified' => count(array_filter($distances, fn (array $r) => in_array($r['is_verified'] ?? false, [true, 1, '1'], true))),
                'active_row_targets' => $active->count(),
                'chunk_size' => $chunk,
                'snapshot' => 'SINGLE_READ_ONLY_TRANSACTION_ROLLED_BACK',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @return array<string, mixed>
     */
    private function evaluate(array $candidate, array $growth, array $distances, int $days, ActiveRowTargetIndex $active, bool $referencesAvailable): array
    {
        $risk = $this->assessment->assess([
            'tree_name' => $candidate['species'] ?? '',
            'cable_distance_m' => $candidate['cable_distance_m'],
            'pole_distance_m' => null, // Not mapped; pole distance never substitutes cable distance.
        ], $growth, $distances, $days);

        $review = array_values(array_intersect($candidate['issues'], RowVegetationCandidateAdapter::REVIEW_ISSUES));
        $incomplete = array_values(array_diff($candidate['issues'], $review));
        if (! $referencesAvailable) {
            $incomplete[] = self::ISSUE_REFERENCES_UNAVAILABLE;
        }
        $informational = $candidate['informational'];
        foreach ($risk['issues'] as $issue) {
            if (in_array($issue, self::NON_BLOCKING_ASSESSMENT_ISSUES, true)) {
                $informational[] = $issue;
            } elseif (! in_array($issue, $incomplete, true)) {
                $incomplete[] = $issue;
            }
        }
        $incomplete = array_values(array_unique($incomplete));

        $category = $risk['cable_category'];
        $status = $review !== [] ? self::STATUS_NEEDS_REVIEW
            : ($incomplete !== [] || $category === null ? self::STATUS_UNKNOWN : self::STATUS_ASSESSED);
        $assessed = $status === self::STATUS_ASSESSED;
        $conflict = $active->conflict($candidate['target']);
        $identityValid = $review === [] && array_intersect($candidate['issues'], self::IDENTITY_LOCATION_ISSUES) === [];
        $block = match (true) {
            $status === self::STATUS_NEEDS_REVIEW => self::BLOCK_IDENTITY_OR_DATA_CONFLICT,
            ! $assessed => self::BLOCK_RISK_UNKNOWN,
            $conflict !== null => self::BLOCK_ACTIVE_ROW_WO,
            default => null,
        };

        return [
            'id_pohon' => $candidate['id_pohon'],
            'target_key' => $candidate['target']['target_key'],
            'label' => $candidate['label'],
            'penyulang' => $candidate['penyulang'],
            'section' => $candidate['section'],
            'status' => $status,
            'valid_candidate' => $identityValid,
            'requires_review' => $status === self::STATUS_NEEDS_REVIEW || ($assessed && $category === 'BURUK'),
            'checks' => [
                'identity_valid' => $identityValid,
                'data_complete' => $incomplete === [],
                'ranking_eligible' => $block === null,
                'ranking_block_reason' => $block,
            ],
            'follow_up' => $this->followUp($review, $incomplete, $conflict, $assessed ? $category : null),
            'actual_condition' => [
                'sps_kondisi_raw' => $candidate['sps_kondisi_raw'],
                'inspected_on' => $candidate['inspected_on'],
                'cable_distance_m' => $assessed ? $risk['cable_distance_m'] : null,
                'cable_distance_column' => $candidate['cable_distance_column'],
                'cable_category' => $assessed ? $category : null,
                'raw_unverified' => $candidate['raw_unverified'],
            ],
            'hypothetical_projection' => [
                'projection_days' => $days,
                'growth_cm_per_day' => $risk['growth_cm_per_day'],
                'reference_growth_m' => $risk['reference_growth_m'],
                'hypothetical_cable_distance_m' => $assessed ? $risk['hypothetical_cable_distance_m'] : null,
                'hypothetical_cable_category' => $assessed ? $risk['hypothetical_cable_category'] : null,
                'assumption' => $risk['projection_assumption'],
                'is_forecast' => false,
                'used_for_ranking' => false,
                'dispatch_permission' => false,
            ],
            'data_quality' => [
                'review_issues' => $review,
                'incomplete_issues' => $incomplete,
                'informational' => array_values(array_unique($informational)),
            ],
            'priority_hint' => [
                'value' => $assessed ? $risk['row_priority_hint'] : null,
                'status' => $assessed ? 'ADVISORY' : self::STATUS_UNKNOWN,
                'automatic_dispatch_allowed' => false,
            ],
            'operational_guard' => [
                'active_row_conflict' => $conflict,
            ],
            'provenance' => $candidate['provenance'] + [
                'growth_reference_row' => $risk['growth_reference_row'],
            ],
        ];
    }

    /**
     * @param  array<int, string>  $review
     * @param  array<int, string>  $incomplete
     * @return array{primary: string, actions: array<int, string>}
     */
    private function followUp(array $review, array $incomplete, ?string $conflict, ?string $category): array
    {
        $actions = [];
        foreach (array_merge($review, $incomplete) as $issue) {
            $actions[] = self::ISSUE_FOLLOW_UP[$issue] ?? self::FOLLOW_UP_COMPLETE_DATA;
        }
        // Missing cable value is implied by the unverified semantics; do not ask for data entry twice.
        if (in_array(self::FOLLOW_UP_AWAIT_DISTANCE_SEMANTICS, $actions, true)
            && array_diff($incomplete, [RowVegetationCandidateAdapter::ISSUE_CABLE_SEMANTICS_UNVERIFIED, 'CABLE_DISTANCE_MISSING_OR_INVALID']) === []) {
            $actions = array_diff($actions, [self::FOLLOW_UP_COMPLETE_DATA]);
        }
        if ($conflict !== null) {
            $actions[] = self::FOLLOW_UP_HELD_ACTIVE_WO;
        }
        if ($category === 'BURUK') {
            $actions[] = self::FOLLOW_UP_ADMIN_REVIEW_BURUK; // Manual Admin decision; never auto-dispatch.
        }
        if ($actions === []) {
            $actions[] = self::FOLLOW_UP_MONITOR;
        }
        $actions = array_values(array_intersect(self::FOLLOW_UP_ORDER, array_unique($actions)));

        return ['primary' => $actions[0], 'actions' => $actions];
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $item
     */
    private function accumulate(array &$state, array $item, int $limit): void
    {
        $s = &$state['summary'];
        $s['candidates']++;
        $s['by_status'][$item['status']]++;
        $s['valid_candidates'] += $item['checks']['identity_valid'] ? 1 : 0;
        $s['data_complete'] += $item['checks']['data_complete'] ? 1 : 0;
        $s['requires_review'] += $item['requires_review'] ? 1 : 0;
        $category = $item['actual_condition']['cable_category'] ?? 'UNKNOWN';
        $s['by_cable_category'][$category] = ($s['by_cable_category'][$category] ?? 0) + 1;
        $hint = (string) ($item['priority_hint']['value'] ?? 'UNKNOWN');
        $s['by_priority_hint'][$hint] = ($s['by_priority_hint'][$hint] ?? 0) + 1;
        foreach (array_merge($item['data_quality']['review_issues'], $item['data_quality']['incomplete_issues']) as $issue) {
            $s['by_issue'][$issue] = ($s['by_issue'][$issue] ?? 0) + 1;
        }
        $primary = $item['follow_up']['primary'];
        $s['by_follow_up'][$primary] = ($s['by_follow_up'][$primary] ?? 0) + 1;
        $block = $item['checks']['ranking_block_reason'] ?? 'NONE';
        $s['by_ranking_block'][$block] = ($s['by_ranking_block'][$block] ?? 0) + 1;
        $kondisi = (string) ($item['actual_condition']['sps_kondisi_raw'] ?? '(kosong)');
        $s['by_sps_kondisi_raw'][$kondisi] = ($s['by_sps_kondisi_raw'][$kondisi] ?? 0) + 1;
        $s[trim((string) $item['section']) === '' ? 'section_raw_missing' : 'section_raw_present']++;

        if ($item['operational_guard']['active_row_conflict'] !== null) {
            $s['active_row_conflicts']++;
            // Bounded: lets Admin see why an otherwise visible tree is absent from the ranking.
            if (count($state['conflict']) < $limit) {
                $state['conflict'][] = $item;
            }
        }

        if (RowVegetationPriorityRanking::isRankable($item)) {
            $s['rankable']++;
            // Bounded top-N: keep at most 2N, trim to N when exceeded.
            $state['top'][] = $item;
            if (count($state['top']) > 2 * $limit) {
                usort($state['top'], [RowVegetationPriorityRanking::class, 'compare']);
                $state['top'] = array_slice($state['top'], 0, $limit);
            }
        } elseif ($item['status'] === self::STATUS_NEEDS_REVIEW && count($state['review']) < $limit) {
            $state['review'][] = $item;
        } elseif ($item['status'] === self::STATUS_UNKNOWN && count($state['unknown']) < $limit) {
            $state['unknown'][] = $item;
        }
    }
}
