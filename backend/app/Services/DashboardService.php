<?php

namespace App\Services;

use App\Enums\WorkOrderStatus;
use App\Models\ApkukSyncRun;
use App\Models\FieldFinding;
use App\Models\IncidentReport;
use App\Models\Inspection;
use App\Models\InspectionFinding;
use App\Models\P0Item;
use App\Models\PasilaSession;
use App\Models\Penyulang;
use App\Models\Posko;
use App\Models\WorkEscalation;
use App\Models\WorkOrder;
use App\Models\WorkOrderIssue;
use App\Models\WorkOrderReport;
use App\Models\WorkOrderReschedule;
use App\Models\WorkOrderStatusLog;
use App\Services\Apkuk\ApkukSourceState;
use App\Support\FieldWorkflowSchema;
use App\Support\IncidentReportSchema;
use App\Support\PenyulangName;
use App\Support\TestWorkOrder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Data Dashboard Admin dari database operasional. Tidak ada angka contoh: bila tabel
 * kosong, nilai 0 / daftar kosong ditampilkan apa adanya.
 */
class DashboardService
{
    public const APKUK_TARGET_PER_POSKO_SHIFT = 6;

    public const PERIODS = ['today' => 'Hari ini', '7d' => '7 hari', '30d' => '30 hari'];

    // Pengelompokan status untuk ringkasan operasional.
    public const STATUS_GROUPS = [
        'belum' => [WorkOrderStatus::Ditugaskan, WorkOrderStatus::DijadwalkanUlang],
        'dikerjakan' => [WorkOrderStatus::Dikerjakan],
        'menunggu' => [WorkOrderStatus::MenungguVerifikasi, WorkOrderStatus::RescheduleDiajukan],
        'selesai' => [WorkOrderStatus::Selesai],
        'diteruskan' => [WorkOrderStatus::SelesaiDiteruskan],
        'batal' => [WorkOrderStatus::Dibatalkan],
    ];

    public const GROUP_LABELS = [
        'belum' => 'Belum dikerjakan',
        'dikerjakan' => 'Sedang dikerjakan',
        'menunggu' => 'Menunggu keputusan',
        'selesai' => 'Selesai',
        'diteruskan' => 'Selesai diteruskan',
        'batal' => 'Dibatalkan',
    ];

    public function __construct(private readonly ShiftService $shiftService) {}

    /**
     * @return array<string, mixed>
     */
    public function getDashboardData(string $period = 'today'): array
    {
        $period = array_key_exists($period, self::PERIODS) ? $period : 'today';
        $now = CarbonImmutable::now(ShiftService::TIMEZONE);
        $shift = $this->shiftService->current($now) + ['operational_date' => $this->shiftService->operationalDate($now)];
        $from = match ($period) {
            '7d' => $now->subDays(6)->startOfDay(),
            '30d' => $now->subDays(29)->startOfDay(),
            default => $now->startOfDay(),
        };
        $poskos = Posko::query()->where('is_active', true)->orderBy('nama_posko')->get();

        return [
            'context' => [
                'updated_at' => $now->toIso8601String(),
                'updated_at_label' => $now->format('d/m/Y H:i').' WIB',
                'operational_date_label' => CarbonImmutable::parse($shift['operational_date'], ShiftService::TIMEZONE)->format('d/m/Y'),
                'period' => $period,
                'period_label' => self::PERIODS[$period],
                'period_from' => $from->toDateString(),
                'active_poskos' => $poskos->count(),
                'active_penyulangs' => Penyulang::query()->where('is_active', true)->count(),
            ],
            'shiftData' => $shift,
            'kpis' => $this->kpis($from, $now, $shift['operational_date']),
            'statusGroups' => $this->statusGroups(),
            'teamSummaries' => $this->teamSummaries($from),
            'poskoStatuses' => $this->poskoStatuses($poskos, $shift, $now),
            'byPenyulang' => $this->byPenyulang(),
            'trend' => $this->trend($now),
            'inventory' => $this->inventory(),
            'apkuk' => $this->apkuk($from),
            'gangguan' => $this->gangguan($now),
            'inspection' => $this->inspection($now),
            'pending' => $this->pending(),
            'queue' => $this->queue(),
            'recentActivities' => $this->recentActivities(),
        ];
    }

    /**
     * Read-only inventory from imported source records.
     * Staging counts are not verified physical asset counts.
     *
     * @return array<string, int|null>
     */
    private function inventory(): array
    {
        $schema = Schema::class;

        $count = static fn (string $table): ?int => $schema::hasTable($table)
                ? DB::table($table)->count()
                : null;

        $assetsReady = $schema::hasTable('asset_source_rows');

        $types = $assetsReady
            ? DB::table('asset_source_rows')
                ->selectRaw('UPPER(TRIM(jenis_aset_raw)) AS jenis, COUNT(*) AS total')
                ->groupByRaw('UPPER(TRIM(jenis_aset_raw))')
                ->pluck('total', 'jenis')
            : collect();

        return [
            'assets' => $count('asset_source_rows'),
            'poles' => $assetsReady ? (int) ($types['TIANG_TM'] ?? 0) : null,
            'transformers' => $assetsReady ? (int) ($types['GARDU'] ?? 0) : null,
            'vegetation' => $count('vegetasi_source_rows'),
            'jtm_total' => $count('jtm_source_rows'),
            'jtm_types' => $schema::hasTable('jtm_source_rows')
                ? DB::table('jtm_source_rows')
                    ->selectRaw('jenis_jaringan_raw, COUNT(*) AS total')
                    ->groupBy('jenis_jaringan_raw')
                    ->pluck('total', 'jenis_jaringan_raw')
                    ->all()
                : [],
            'keypoints' => $count('keypoints'),
            'faults' => $count('gangguans'),
        ];
    }

    /**
     * @return array<string, int>
     */
    private function kpis(CarbonImmutable $from, CarbonImmutable $now, string $operationalDate): array
    {
        $values = fn (array $statuses) => array_map(fn (WorkOrderStatus $s) => $s->value, $statuses);

        // WO uji (UJI INTEGRASI/[DEMO]) tidak pernah dihitung sebagai pekerjaan atau keterlambatan PLN;
        // jumlahnya ditampilkan terpisah dengan label jelas.
        $real = fn () => TestWorkOrder::excludeTests(WorkOrder::query());

        return [
            'total' => $real()->count(),
            'active' => $real()->active()->count(),
            'test_active' => TestWorkOrder::onlyTests(WorkOrder::query())->active()->count(),
            'test_overdue' => TestWorkOrder::onlyTests(WorkOrder::query())->overdue()->count(),
            // Pekerjaan hari ini = WO berjadwal pada hari operasional berjalan,
            // semua tim dan jenis pekerjaan, tanpa WO yang dibatalkan.
            'work_today' => $real()->whereDate('work_date', $operationalDate)
                ->where('status', '!=', WorkOrderStatus::Dibatalkan->value)->count(),
            'belum' => $real()->whereIn('status', $values(self::STATUS_GROUPS['belum']))->count(),
            'dikerjakan' => $real()->whereIn('status', $values(self::STATUS_GROUPS['dikerjakan']))->count(),
            'menunggu' => $real()->whereIn('status', $values(self::STATUS_GROUPS['menunggu']))->count(),
            'selesai_periode' => $real()->whereIn('status', $values(self::STATUS_GROUPS['selesai']))
                ->whereBetween('completed_at', [$from->utc(), $now->utc()])->count(),
            'diteruskan_periode' => $real()->whereIn('status', $values(self::STATUS_GROUPS['diteruskan']))
                ->whereBetween('completed_at', [$from->utc(), $now->utc()])->count(),
            'dibuat_periode' => $real()->whereBetween('created_at', [$from->utc(), $now->utc()])->count(),
            'terlambat' => $real()->overdue()->count(),
        ];
    }

    /**
     * @return array<string, int>
     */
    private function statusGroups(): array
    {
        $counts = WorkOrder::query()->select('status', DB::raw('count(*) as total'))->groupBy('status')->pluck('total', 'status');
        $result = [];
        foreach (self::STATUS_GROUPS as $group => $statuses) {
            $result[$group] = (int) collect($statuses)->sum(fn (WorkOrderStatus $s) => $counts[$s->value] ?? 0);
        }

        return $result;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function teamSummaries(CarbonImmutable $from): array
    {
        $rows = TestWorkOrder::excludeTests(WorkOrder::query())->select('team_type', 'status', DB::raw('count(*) as total'))->groupBy('team_type', 'status')->toBase()->get();
        $overdue = TestWorkOrder::excludeTests(WorkOrder::query())->overdue()->select('team_type', DB::raw('count(*) as total'))->groupBy('team_type')->pluck('total', 'team_type');
        $done = WorkOrder::query()->where('status', WorkOrderStatus::Selesai->value)->where('completed_at', '>=', $from->utc())
            ->select('team_type', DB::raw('count(*) as total'))->groupBy('team_type')->pluck('total', 'team_type');
        $forwarded = WorkOrder::query()->where('status', WorkOrderStatus::SelesaiDiteruskan->value)->where('completed_at', '>=', $from->utc())
            ->select('team_type', DB::raw('count(*) as total'))->groupBy('team_type')->pluck('total', 'team_type');

        $summaries = [];
        foreach (WorkOrder::TEAM_LABELS as $team => $label) {
            $teamRows = $rows->where('team_type', $team);
            $summaries[] = [
                'team' => $team,
                'label' => $label,
                'work_types' => array_map(fn ($t) => WorkOrder::WORK_TYPE_LABELS[$t], WorkOrder::WORK_TYPES_BY_TEAM[$team]),
                'active' => (int) $teamRows->filter(fn ($r) => WorkOrderStatus::from($r->status)->isActive())->sum('total'),
                'waiting' => (int) $teamRows->whereIn('status', [WorkOrderStatus::MenungguVerifikasi->value, WorkOrderStatus::RescheduleDiajukan->value])->sum('total'),
                'overdue' => (int) ($overdue[$team] ?? 0),
                'completed_period' => (int) ($done[$team] ?? 0),
                'forwarded_period' => (int) ($forwarded[$team] ?? 0),
                'route' => match ($team) {
                    WorkOrder::TEAM_HARSUS => 'admin.harsus.index',
                    WorkOrder::TEAM_ROW => 'admin.row.index',
                    default => 'admin.work-orders.index',
                },
            ];
        }

        return $summaries;
    }

    /**
     * Progres WO APKUK per Posko pada shift berjalan terhadap target 6 WO per shift.
     *
     * @return array<int, array<string, mixed>>
     */
    private function poskoStatuses(Collection $poskos, array $shift, CarbonImmutable $now): array
    {
        $rows = WorkOrder::query()->apkuk()
            ->whereDate('work_date', $shift['operational_date'])
            ->where('shift_code', $shift['code'])
            ->where('status', '!=', WorkOrderStatus::Dibatalkan->value)
            ->select('posko_id', 'status', DB::raw('count(*) as total'))
            ->groupBy('posko_id', 'status')
            ->toBase()
            ->get();
        $overdue = TestWorkOrder::excludeTests(WorkOrder::query())->overdue()->whereNotNull('posko_id')->select('posko_id', DB::raw('count(*) as total'))->groupBy('posko_id')->pluck('total', 'posko_id');
        $teams = DB::table('field_teams')->where('role', 'POSKO')->whereNotNull('posko_id')->select('posko_id', DB::raw('count(*) as total'))->groupBy('posko_id')->pluck('total', 'posko_id');

        return $poskos->map(function (Posko $posko) use ($rows, $overdue, $teams): array {
            $posRows = $rows->where('posko_id', $posko->id);

            return [
                'id' => $posko->id,
                'name' => $posko->nama_posko,
                'apkuk_target' => self::APKUK_TARGET_PER_POSKO_SHIFT,
                'apkuk_total' => (int) $posRows->sum('total'),
                'apkuk_completed' => (int) $posRows->where('status', WorkOrderStatus::Selesai->value)->sum('total'),
                'apkuk_active' => (int) $posRows->filter(fn ($r) => WorkOrderStatus::from($r->status)->isActive())->sum('total'),
                'overdue' => (int) ($overdue[$posko->id] ?? 0),
                'teams' => (int) ($teams[$posko->id] ?? 0),
            ];
        })->values()->all();
    }

    /**
     * @return array<int, array{name: string, active: int, overdue: int}>
     */
    private function byPenyulang(): array
    {
        $active = TestWorkOrder::excludeTests(WorkOrder::query())->active()->whereNotNull('penyulang_id')->select('penyulang_id', DB::raw('count(*) as total'))->groupBy('penyulang_id')->pluck('total', 'penyulang_id');
        $overdue = TestWorkOrder::excludeTests(WorkOrder::query())->overdue()->whereNotNull('penyulang_id')->select('penyulang_id', DB::raw('count(*) as total'))->groupBy('penyulang_id')->pluck('total', 'penyulang_id');

        return Penyulang::query()->where('is_active', true)->orderBy('kode_penyulang')->get()
            ->map(fn (Penyulang $p) => ['name' => $p->nama_penyulang, 'active' => (int) ($active[$p->id] ?? 0), 'overdue' => (int) ($overdue[$p->id] ?? 0)])
            ->sortByDesc('active')
            ->values()
            ->all();
    }

    /**
     * WO dibuat vs diselesaikan per hari WIB, 14 hari terakhir.
     *
     * @return array<int, array{date: string, label: string, created: int, completed: int, forwarded: int}>
     */
    private function trend(CarbonImmutable $now): array
    {
        $start = $now->subDays(13)->startOfDay();
        $created = WorkOrder::query()->where('created_at', '>=', $start->utc())->get(['created_at'])
            ->countBy(fn ($wo) => $wo->created_at->copy()->timezone(ShiftService::TIMEZONE)->toDateString());
        $completed = WorkOrder::query()->where('status', WorkOrderStatus::Selesai->value)->whereNotNull('completed_at')->where('completed_at', '>=', $start->utc())->get(['completed_at'])
            ->countBy(fn ($wo) => $wo->completed_at->copy()->timezone(ShiftService::TIMEZONE)->toDateString());
        $forwarded = WorkOrder::query()->where('status', WorkOrderStatus::SelesaiDiteruskan->value)->whereNotNull('completed_at')->where('completed_at', '>=', $start->utc())->get(['completed_at'])
            ->countBy(fn ($wo) => $wo->completed_at->copy()->timezone(ShiftService::TIMEZONE)->toDateString());

        $days = [];
        for ($day = $start; $day->lte($now); $day = $day->addDay()) {
            $key = $day->toDateString();
            $days[] = ['date' => $key, 'label' => $day->format('d/m'), 'created' => (int) ($created[$key] ?? 0), 'completed' => (int) ($completed[$key] ?? 0), 'forwarded' => (int) ($forwarded[$key] ?? 0)];
        }

        return $days;
    }

    /**
     * @return array<string, int|string|null>
     */
    private function apkuk(CarbonImmutable $from): array
    {
        return [
            // Pending (tidak ada di snapshot SPS BOS terakhir) tidak dihitung sebagai laporan aktif.
            'active_reports' => ApkukSourceState::active(DB::table('apkuks'))->count(),
            'pending_reports' => ApkukSourceState::pending(DB::table('apkuks'))->count(),
            'history_reports' => ApkukSourceState::history(DB::table('apkuks'))->count(),
            'last_synced_at' => DB::table('apkuks')->max('last_synced_at'),
            'last_run_status' => ApkukSyncRun::query()->latest('id')->first()?->statusLabel(),
            'wo_active' => WorkOrder::query()->apkuk()->active()->count(),
            'installed_period' => (int) DB::table('work_order_apkuk_targets as t')
                ->join('work_orders as w', 'w.id', '=', 't.work_order_id')
                ->where('w.completed_at', '>=', $from->utc())
                ->sum('t.installed_quantity'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function gangguan(CarbonImmutable $now): array
    {
        $since30 = $now->subDays(29)->toDateString();

        return [
            'last_7_days' => DB::table('gangguans')->where('tanggal_kejadian', '>=', $now->subDays(6)->toDateString())->count(),
            'last_30_days' => DB::table('gangguans')->where('tanggal_kejadian', '>=', $since30)->count(),
            'top_penyulang' => DB::table('gangguans')->where('tanggal_kejadian', '>=', $since30)->whereNotNull('penyulang')
                ->select(DB::raw(PenyulangName::sqlCanonical('penyulang').' as penyulang'), DB::raw('count(*) as total'))
                ->groupBy(DB::raw(PenyulangName::sqlCanonical('penyulang')))->orderByDesc('total')->limit(5)->get()
                ->map(fn ($r) => ['name' => $r->penyulang, 'total' => (int) $r->total])->all(),
            'last_synced_at' => DB::table('gangguans')->max('last_synced_at'),
        ];
    }

    /**
     * @return array<string, int>
     */
    private function inspection(CarbonImmutable $now): array
    {
        $today = $now->startOfDay()->utc();

        return [
            'visits_today' => Inspection::query()->where('visited_at', '>=', $today)->count(),
            'findings_today' => InspectionFinding::query()->whereHas('inspection', fn ($q) => $q->where('visited_at', '>=', $today))->count(),
        ];
    }

    /**
     * @return array<string, int>
     */
    private function pending(): array
    {
        return [
            'reports' => WorkOrderReport::query()->where('verification_status', WorkOrderReport::VERIFICATION_MENUNGGU)->count(),
            'reschedules' => WorkOrderReschedule::query()->where('status', WorkOrderReschedule::STATUS_MENUNGGU_ACC)->count(),
            'escalations' => WorkEscalation::query()->where('status', WorkEscalation::STATUS_MENUNGGU_ACC)->count(),
            'findings' => InspectionFinding::query()->where('validation_status', InspectionFinding::VALIDATION_MENUNGGU)->count(),
            'issues' => WorkOrderIssue::query()->where('status', WorkOrderIssue::STATUS_TERBUKA)->count(),
        ];
    }

    /**
     * Antrean keputusan dan situasi harian TL Teknik, masing-masing menaut ke antrean domain yang sudah
     * ada (tidak ada mekanisme approval kedua). Fitur yang skemanya belum terpasang bernilai null.
     *
     * @return array<string, int|null>
     */
    private function queue(): array
    {
        $incidents = IncidentReportSchema::ready();

        return [
            'p0_waiting_acc' => P0Item::query()->where('approval_status', P0Item::APPROVAL_MENUNGGU)->count(),
            'p0_active' => P0Item::query()->whereIn('approval_status', [P0Item::APPROVAL_DISETUJUI, P0Item::APPROVAL_TIDAK_PERLU])
                ->whereHas('workOrder', fn ($q) => $q->active())->count(),
            'incidents_waiting_validation' => $incidents ? IncidentReport::query()->whereIn('validation_status', [IncidentReport::VALIDATION_MENUNGGU, IncidentReport::VALIDATION_PERLU_KOREKSI])->count() : null,
            'incidents_ongoing' => $incidents ? IncidentReport::query()->where('recovery_status', IncidentReport::RECOVERY_BELUM)->where('validation_status', '!=', IncidentReport::VALIDATION_DITOLAK)->count() : null,
            'pasila_open' => PasilaSession::query()->where('status', PasilaSession::STATUS_DIBUKA)->count(),
            'field_findings' => FieldWorkflowSchema::ready() ? FieldFinding::query()->where('validation_status', FieldFinding::VALIDATION_MENUNGGU)->count() : null,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function recentActivities(): array
    {
        return WorkOrderStatusLog::query()
            ->with(['workOrder:id,code,team_type,work_type', 'actor:id,username,name'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(10)
            ->get()
            ->map(fn (WorkOrderStatusLog $log) => [
                'id' => $log->id,
                'work_order_id' => $log->work_order_id,
                'code' => $log->workOrder?->code,
                'action' => $log->action,
                'action_label' => WorkOrderStatusLog::ACTION_LABELS[$log->action] ?? $log->action,
                'to_status' => $log->to_status,
                'actor' => $log->actor?->displayName() ?? 'Sistem',
                'at' => $log->created_at?->copy()->timezone(ShiftService::TIMEZONE)->format('d/m H:i'),
            ])
            ->all();
    }
}
