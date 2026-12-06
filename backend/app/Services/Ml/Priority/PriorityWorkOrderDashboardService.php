<?php

namespace App\Services\Ml\Priority;

use App\Enums\WorkOrderStatus;
use App\Models\Penyulang;
use App\Models\Posko;
use App\Models\FieldTeam;
use App\Models\WorkOrder;
use App\Models\WorkOrderApkukTarget;
use App\Models\WorkOrderLocationTarget;
use App\Services\Pasila\PasilaPlanningPreview;
use App\Services\Pasila\PasilaReadinessAdapter;
use App\Support\QueryInput;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read-only application service for the WEB-01 dashboard.
 *
 * The query is intentionally separate from the pure ML-01B engines. It is the
 * only layer allowed to translate Eloquent models into a versioned snapshot.
 */
final class PriorityWorkOrderDashboardService
{
    public const PER_PAGE = 20;

    public const SNAPSHOT_CHUNK_SIZE = 200;

    public const SNAPSHOT_VERSION = 'ML-01B-WEB-01-SNAPSHOT-V1';

    /** @var array<string, string> */
    public const LANE_LABELS = [
        WorkOrderEligibilityEngine::LANE_POSKO_P0 => 'POSKO / P0',
        WorkOrderEligibilityEngine::LANE_POSKO_APKUK => 'POSKO / APKUK',
        WorkOrderEligibilityEngine::LANE_ROW => 'ROW',
        WorkOrderEligibilityEngine::LANE_HARSUS => 'HARSUS',
    ];

    public function __construct(
        private readonly WorkOrderSnapshotAdapter $adapter,
        private readonly WorkOrderEligibilityEngine $eligibilityEngine,
        private readonly WorkOrderAllocationPreview $allocationPreview,
        private readonly LanePriorityPreview $lanePriorityPreview,
        private readonly PasilaPlanningPreview $pasilaPreview,
        private readonly PasilaReadinessAdapter $pasilaReadinessAdapter,
    ) {}

    /**
     * @return array<string, string>
     */
    public function filters(Request $request): array
    {
        return [
            'team_type' => QueryInput::text($request, 'team_type', 24),
            'work_type' => QueryInput::text($request, 'work_type', 40),
            'posko_id' => QueryInput::uuid($request, 'posko_id'),
            'penyulang_id' => QueryInput::uuid($request, 'penyulang_id'),
            'status' => QueryInput::text($request, 'status', 32),
            'q' => QueryInput::text($request, 'q'),
            'pasila_work_order_id' => QueryInput::uuid($request, 'pasila_work_order_id'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function page(Request $request): array
    {
        $filters = $this->filters($request);
        // Keep the exact all-filtered-set semantics required for summary,
        // duplicate-target detection, and APKUK b2.1 ranking, while releasing
        // Eloquent models after each eager-loaded chunk. The previous version
        // retained the full model graph until the response was rendered.
        $snapshots = $this->snapshotsInChunks($filters);

        $currentTargetKeys = collect($snapshots)
            ->map(fn (array $snapshot): ?string => $snapshot['active_target_key'] ?? null)
            ->filter()
            ->values()
            ->all();
        $externalActiveTargetKeys = array_values(array_diff($this->activeTargetKeys(), $currentTargetKeys));

        $evaluation = $this->eligibilityEngine->evaluate($snapshots, [
            'active_target_keys' => $externalActiveTargetKeys,
            // Cross-lane ordering is not approved; the dashboard shows separate lanes.
            'require_cross_lane_order' => false,
            'cross_lane_policy_approved' => false,
        ]);
        $lanePriority = $this->lanePriorityPreview->preview($evaluation, $snapshots, now()->toIso8601String());
        $allocationPreview = $this->allocationPreview->preview([
            'mode' => WorkOrderAllocationPreview::MODE_PREVIEW_ONLY,
            'write_intent' => false,
            'snapshot_version' => self::SNAPSHOT_VERSION,
            'planning_cutoff_at' => now()->toIso8601String(),
            'computed_at' => now()->toIso8601String(),
            'work_orders' => $snapshots,
            'eligibility' => $evaluation,
            'teams' => collect($snapshots)->map(fn (array $snapshot): array => $snapshot['team'] ?? [])
                ->filter(fn (array $team): bool => ($team['id'] ?? null) !== null)->unique('id')->values()->all(),
            // No universal capacity contract is currently approved for all lanes.
            'capacities' => [],
            'policies' => [],
        ]);

        $snapshotsById = collect($snapshots)->keyBy(fn (array $snapshot): string => (string) $snapshot['id']);
        $items = collect($evaluation['items'])
            ->map(function (array $item) use ($snapshotsById): array {
                $id = (string) ($item['identity']['id'] ?? '');
                $item['source_snapshot'] = $snapshotsById->get($id, []);
                $item['display_state'] = $this->displayState($item);

                return $item;
            })
            ->sortBy(fn (array $item): array => [
                $this->laneOrder((string) ($item['lane'] ?? '')),
                $item['recommendation_rank'] ?? PHP_INT_MAX,
                (string) ($item['identity']['code'] ?? ''),
            ])
            ->values();

        $pageNumber = LengthAwarePaginator::resolveCurrentPage();
        $pagedItems = new LengthAwarePaginator(
            $items->forPage($pageNumber, self::PER_PAGE)->values(),
            $items->count(),
            self::PER_PAGE,
            $pageNumber,
            ['path' => $request->url(), 'query' => $request->query()],
        );

        $pageIds = $pagedItems->getCollection()
            ->map(fn (array $item): string => (string) ($item['identity']['id'] ?? ''))
            ->filter()
            ->values()
            ->all();
        $modelsById = $pageIds === []
            ? collect()
            : $this->activeQuery($filters)->whereIn('id', $pageIds)->get()
                ->keyBy(fn (WorkOrder $workOrder): string => (string) $workOrder->getKey());
        $pagedItems->setCollection($pagedItems->getCollection()->map(function (array $item) use ($modelsById): array {
            $item['work_order'] = $modelsById->get((string) ($item['identity']['id'] ?? ''));

            return $item;
        }));

        $pasila = $this->pasila($filters['pasila_work_order_id']);

        return [
            'items' => $pagedItems,
            'lanes' => $this->laneItems($pagedItems->getCollection()),
            'filters' => $filters,
            'summary' => $this->summary($items, $evaluation),
            'priority_warning' => $items->contains(fn (array $item): bool => $item['ranking_status'] === 'UNDECIDED'),
            'missing_data' => $items
                ->flatMap(fn (array $item): array => $item['missing_data'])
                ->unique()
                ->values()
                ->all(),
            'lanes_labels' => self::LANE_LABELS,
            'poskos' => Posko::query()->where('is_active', true)->orderBy('nama_posko')->get(['id', 'kode_posko', 'nama_posko']),
            'penyulangs' => Penyulang::query()->where('is_active', true)->orderBy('kode_penyulang')->get(['id', 'kode_penyulang', 'nama_penyulang']),
            'team_options' => array_keys(WorkOrder::TEAM_LABELS),
            'work_type_options' => WorkOrder::WORK_TYPES_BY_TEAM,
            'status_options' => array_map(
                static fn (WorkOrderStatus $status): string => $status->value,
                WorkOrderStatus::active(),
            ),
            'snapshot_version' => self::SNAPSHOT_VERSION,
            'snapshot_at' => now()->toIso8601String(),
            'read_only' => true,
            'pasila' => $pasila,
            'allocation_preview' => $allocationPreview,
            'lane_priority_preview' => $lanePriority,
            'workload' => $this->workloadSummary($snapshots),
        ];
    }

    /**
     * @param array<string, string> $filters
     */
    private function activeQuery(array $filters): Builder
    {
        $query = WorkOrder::query()
            ->active()
            ->whereIn('team_type', array_keys(WorkOrder::WORK_TYPES_BY_TEAM))
            ->with($this->snapshotRelations());

        if (in_array($filters['team_type'], array_keys(WorkOrder::WORK_TYPES_BY_TEAM), true)) {
            $query->where('team_type', $filters['team_type']);
        }
        if ($filters['work_type'] !== '' && in_array($filters['work_type'], $this->allWorkTypes(), true)) {
            $query->where('work_type', $filters['work_type']);
        }
        if ($filters['posko_id'] !== '') {
            $query->where('posko_id', $filters['posko_id']);
        }
        if ($filters['penyulang_id'] !== '') {
            $query->where('penyulang_id', $filters['penyulang_id']);
        }
        if ($status = WorkOrderStatus::tryFrom($filters['status'])) {
            if ($status->isActive()) {
                $query->where('status', $status->value);
            }
        }
        if ($filters['q'] !== '') {
            $term = '%'.mb_strtoupper($filters['q']).'%';
            $query->where(function (Builder $builder) use ($term): void {
                $builder->where(DB::raw('upper(code)'), 'like', $term)
                    ->orWhere(DB::raw('upper(section_name)'), 'like', $term);
            });
        }

        return $query;
    }

    /** @return array<int, string> */
    private function snapshotRelations(): array
    {
        return [
            'posko:id,kode_posko,nama_posko,is_active',
            'penyulang:id,kode_penyulang,nama_penyulang,is_active',
            'fieldTeam:id,code,name,role,posko_id,is_active',
            'apkukTarget.inspectionFinding',
            'locationTarget',
            'p0Item',
            'reports',
            'reschedules',
        ];
    }

    /**
     * @param array<string, string> $filters
     * @return array<int, array<string, mixed>>
     */
    private function snapshotsInChunks(array $filters): array
    {
        $snapshots = [];
        $offset = 0;
        do {
            $chunk = $this->activeQuery($filters)
                ->orderBy('work_date')
                ->orderBy('shift_code')
                ->orderBy('code')
                ->forPage(intdiv($offset, self::SNAPSHOT_CHUNK_SIZE) + 1, self::SNAPSHOT_CHUNK_SIZE)
                ->get();
            foreach ($chunk as $workOrder) {
                $snapshots[] = $this->adapter->toSnapshot($workOrder);
            }
            $received = $chunk->count();
            $offset += $received;
            unset($chunk);
        } while ($received === self::SNAPSHOT_CHUNK_SIZE);

        return $snapshots;
    }

    /** @return array<int, string> */
    private function allWorkTypes(): array
    {
        return array_values(array_unique(array_merge(...array_values(WorkOrder::WORK_TYPES_BY_TEAM))));
    }

    /** @return array<int, string> */
    private function activeTargetKeys(): array
    {
        $apkukKeys = WorkOrderApkukTarget::query()
            ->whereNotNull('active_target_key')
            ->whereHas('workOrder', fn (Builder $query): Builder => $query->active())
            ->pluck('active_target_key')
            ->map(fn (mixed $key): string => trim((string) $key))
            ->filter()
            ->values()
            ->all();

        $locationKeys = WorkOrderLocationTarget::query()
            ->whereNotNull('active_target_key')
            ->whereHas('workOrder', fn (Builder $query): Builder => $query->active())
            ->pluck('active_target_key')
            ->map(fn (mixed $key): string => trim((string) $key))
            ->filter()
            ->values()
            ->all();

        return array_values(array_unique(array_merge($apkukKeys, $locationKeys)));
    }

    /**
     * The UI classification is diagnostic only. Eligibility remains the engine result.
     *
     * @param array<string, mixed> $item
     */
    private function displayState(array $item): string
    {
        if ($item['eligibility'] === 'ELIGIBLE') {
            return 'ELIGIBLE';
        }

        $blockedReasons = [
            WorkOrderEligibilityEngine::REASON_DATA_INCOMPLETE,
            WorkOrderEligibilityEngine::REASON_OWNERSHIP_UNVERIFIED,
            WorkOrderEligibilityEngine::REASON_OWNERSHIP_MISMATCH,
            WorkOrderEligibilityEngine::REASON_TARGET_REQUIRED,
            WorkOrderEligibilityEngine::REASON_TARGET_INVALID,
            WorkOrderEligibilityEngine::REASON_APPROVAL_REQUIRED,
            WorkOrderEligibilityEngine::REASON_SOURCE_NOT_APPROVED,
            WorkOrderEligibilityEngine::REASON_DUE_MISSING,
        ];
        $reasons = (array) ($item['reason_codes'] ?? []);

        return $item['missing_data'] !== [] || array_intersect($blockedReasons, $reasons) !== []
            ? 'BLOCKED'
            : 'INELIGIBLE';
    }

    private function laneOrder(string $lane): int
    {
        $index = array_search($lane, array_keys(self::LANE_LABELS), true);

        return $index === false ? 99 : $index;
    }

    /**
     * @param Collection<int, array<string, mixed>> $items
     * @return array<string, Collection<int, array<string, mixed>>>
     */
    private function laneItems(Collection $items): array
    {
        $lanes = [];
        foreach (array_keys(self::LANE_LABELS) as $lane) {
            $lanes[$lane] = $items->where('lane', $lane)->values();
        }

        return $lanes;
    }

    /**
     * @param Collection<int, array<string, mixed>> $items
     * @param array<string, mixed> $evaluation
     * @return array<string, int>
     */
    private function summary(Collection $items, array $evaluation): array
    {
        return [
            'active' => $items->count(),
            'eligible' => $items->where('display_state', 'ELIGIBLE')->count(),
            'ineligible' => $items->where('display_state', 'INELIGIBLE')->count(),
            'blocked' => $items->where('display_state', 'BLOCKED')->count(),
            'undecided_priority' => (int) ($evaluation['summary']['undecided_priority'] ?? 0),
        ];
    }

    /**
     * Workload is an observed active-WO count only. It is never presented as
     * effort or capacity. Teams without a canonical capacity source remain
     * UNKNOWN even when their count is known.
     *
     * @param array<int, array<string, mixed>> $snapshots
     * @return array<string, mixed>
     */
    private function workloadSummary(array $snapshots): array
    {
        $rows = [];
        $teams = FieldTeam::query()->where('is_active', true)
            ->orderBy('code')->orderBy('id')
            ->get(['id', 'code', 'name', 'role', 'posko_id']);
        foreach ($teams as $team) {
            $id = (string) $team->getKey();
            $rows[$id] = [
                'field_team_id' => $id,
                'team_code' => $team->code,
                'team_name' => $team->name,
                'team_type' => $team->role,
                'posko_id' => $team->posko_id,
                'active_wo' => 0,
                'overdue' => 0,
                'by_shift' => [],
                'by_work_type' => [],
                'by_lane' => [],
                'capacity' => ['status' => 'UNKNOWN', 'reason_codes' => [WorkOrderAllocationPreview::REASON_CAPACITY_UNAVAILABLE]],
            ];
        }

        $unknown = [
            'field_team_id' => null,
            'team_code' => null,
            'team_name' => 'Team belum teridentifikasi',
            'team_type' => null,
            'posko_id' => null,
            'active_wo' => 0,
            'overdue' => 0,
            'by_shift' => [],
            'by_work_type' => [],
            'by_lane' => [],
            'capacity' => ['status' => 'UNKNOWN', 'reason_codes' => ['WORKLOAD_UNKNOWN', WorkOrderAllocationPreview::REASON_CAPACITY_UNAVAILABLE]],
        ];

        foreach ($snapshots as $snapshot) {
            $teamId = (string) ($snapshot['field_team_id'] ?? ($snapshot['team']['id'] ?? ''));
            $isKnownTeam = $teamId !== '' && isset($rows[$teamId]);
            if ($isKnownTeam) {
                $row =& $rows[$teamId];
            } else {
                $row =& $unknown;
            }
            $row['active_wo']++;
            if (($snapshot['overdue'] ?? false) === true) {
                $row['overdue']++;
            }
            $shift = trim((string) ($snapshot['shift_code'] ?? '')) ?: 'UNKNOWN';
            $type = trim((string) ($snapshot['work_type'] ?? '')) ?: 'UNKNOWN';
            $lane = $this->workloadLane($snapshot);
            $row['by_shift'][$shift] = ($row['by_shift'][$shift] ?? 0) + 1;
            $row['by_work_type'][$type] = ($row['by_work_type'][$type] ?? 0) + 1;
            $row['by_lane'][$lane] = ($row['by_lane'][$lane] ?? 0) + 1;
            unset($row);
        }

        if ($unknown['active_wo'] > 0) {
            $rows['__unknown__'] = $unknown;
        }

        return [
            'scope' => 'FILTERED_ACTIVE_WORK_ORDERS',
            'rows' => array_values($rows),
            'capacity_basis' => 'UNKNOWN_UNLESS_EXPLICIT_SOURCE',
            'count_is_not_effort' => true,
            'read_only' => true,
        ];
    }

    /** @param array<string, mixed> $snapshot */
    private function workloadLane(array $snapshot): string
    {
        $teamType = strtoupper(trim((string) ($snapshot['team_type'] ?? '')));
        $workType = strtoupper(trim((string) ($snapshot['work_type'] ?? '')));

        if ($teamType === WorkOrder::TEAM_POSKO && $workType === WorkOrder::TYPE_P0) {
            return WorkOrderEligibilityEngine::LANE_POSKO_P0;
        }
        if ($teamType === WorkOrder::TEAM_POSKO && $workType === WorkOrder::TYPE_PEMASANGAN_APKUK) {
            return WorkOrderEligibilityEngine::LANE_POSKO_APKUK;
        }
        if ($teamType === WorkOrder::TEAM_ROW) {
            return WorkOrderEligibilityEngine::LANE_ROW;
        }
        if ($teamType === WorkOrder::TEAM_HARSUS) {
            return WorkOrderEligibilityEngine::LANE_HARSUS;
        }

        return 'UNKNOWN';
    }

    /**
     * @return array<string, mixed>
     */
    private function pasila(string $selectedId): array
    {
        $query = WorkOrder::query()
            ->where('team_type', WorkOrder::TEAM_POSKO)
            ->where('work_type', WorkOrder::TYPE_PEMASANGAN_APKUK)
            ->where('status', WorkOrderStatus::Selesai->value)
            ->with([
                'posko:id,kode_posko,nama_posko,is_active',
                'fieldTeam:id,code,name,role,posko_id,is_active',
                'reports',
            ])
            ->orderByDesc('completed_at');

        $options = $query->limit(50)->get();
        $selected = $selectedId !== ''
            ? $options->firstWhere(fn (WorkOrder $workOrder): bool => (string) $workOrder->getKey() === $selectedId)
            : $options->first();

        $preview = $selected === null
            ? $this->pasilaPreview->preview([])
            : $this->pasilaPreview->preview($this->pasilaReadinessAdapter->toPlanningInput($selected));

        return [
            'options' => $options,
            'selected' => $selected,
            'preview' => $preview,
            'available' => $options->isNotEmpty(),
            'mode' => 'PREVIEW_ONLY',
        ];
    }
}
