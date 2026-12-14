<?php

namespace App\Http\Controllers\Admin;

use App\Enums\WorkOrderStatus;
use App\Http\Controllers\Controller;
use App\Models\FieldTeam;
use App\Models\P0Item;
use App\Models\PasilaSession;
use App\Models\Posko;
use App\Models\ReferenceCode;
use App\Models\ShiftInstance;
use App\Models\WorkOrder;
use App\Models\WorkOrderReschedule;
use App\Services\Apkuk\Generation\ApkukShiftQuota;
use App\Services\Apkuk\SectionPoskoMap;
use App\Services\Pasila\P0Service;
use App\Services\Pasila\PasilaCrewReportReview;
use App\Services\Pasila\PasilaReadinessGate;
use App\Services\Pasila\PasilaSectionService;
use App\Services\Pasila\PasilaShiftOpener;
use App\Services\Pasila\PoskoCrewPreview;
use App\Services\ShiftService;
use App\Support\DataLoader;
use App\Support\QueryInput;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Monitor PASILA per Posko dan shift (Batch B3.1). Sejak B3.5 juga memantau sesi yang shift-nya
 * sudah berakhir tetapi belum ditutup tim POSKO, tanpa mengubah status sesi.
 *
 * Ditampilkan terpisah: sesi PASILA (pasila_sessions), laporan patroli (temuan per titik dan laporan
 * nihil dari aplikasi POSKO, B3.2; Admin hanya melihat), status WO APKUK shift yang sama
 * (work_orders), dan kewajiban P0 (belum aktif, B3.3). Section sesi berasal dari referensi
 * terverifikasi SectionPoskoMap; Admin dapat menentukan/mengganti Section hanya ke Section milik
 * Posko tersebut.
 */
class PasilaController extends Controller
{
    /** Batas baris daftar sesi yang belum ditutup setelah shift berakhir (terlama lebih dulu). */
    public const UNCLOSED_LIMIT = 50;

    public function index(Request $request, ShiftService $shifts, PasilaShiftOpener $opener, PasilaReadinessGate $readinessGate, DataLoader $load): View
    {
        $context = $this->shiftContext($request, $shifts);
        $poskoId = QueryInput::uuid($request, 'posko_id');

        // Lintas tanggal: sesi yang shift-nya sudah berakhir tanpa penutupan dari tim POSKO (B3.5).
        // Hanya ditampilkan; status tetap DIBUKA dan tidak ada penutupan otomatis.
        $unclosedQuery = fn () => PasilaSession::query()->unclosedAfterShift()
            ->when($poskoId !== '', fn (Builder $query) => $query->where('pasila_sessions.posko_id', $poskoId));
        $unclosed = $load->attempt('unclosed', fn () => [
            'total' => $unclosedQuery()->count(),
            'sessions' => $unclosedQuery()
                ->join('shift_instances as s', 's.id', '=', 'pasila_sessions.shift_instance_id')
                ->select('pasila_sessions.*')
                ->with(['posko', 'shiftInstance', 'nilReport'])
                ->withCount('findings')
                ->orderBy('s.ends_at')
                ->limit(self::UNCLOSED_LIMIT)
                ->get(),
        ], ['total' => 0, 'sessions' => collect()]);

        $poskos = $load->attempt('poskos', fn () => Posko::query()
            ->where('is_active', true)
            ->orderBy('nama_posko')
            ->get(), collect());

        $sessions = $load->attempt('sessions', fn () => $this->sessionsFor($context), collect());
        $map = $load->attempt('sections', fn () => SectionPoskoMap::load());
        $entries = $map?->entries() ?? [];

        $progressRows = $load->attempt('work_orders', fn () => $this->shiftWorkOrders($context)
            ->where('status', '!=', WorkOrderStatus::Dibatalkan->value)
            ->select('posko_id', 'status', DB::raw('count(*) as total'))
            ->groupBy('posko_id', 'status')
            ->get(), collect());

        $pendingReschedules = $load->attempt('reschedules', fn () => DB::table('work_order_reschedules as r')
            ->join('work_orders as w', 'w.id', '=', 'r.work_order_id')
            ->where('r.status', WorkOrderReschedule::STATUS_MENUNGGU_ACC)
            ->where('w.team_type', WorkOrder::TEAM_POSKO)
            ->where('w.work_type', WorkOrder::TYPE_PEMASANGAN_APKUK)
            ->whereDate('w.work_date', $context['work_date'])
            ->where('w.shift_code', $context['shift_code'])
            ->select('w.posko_id', DB::raw('count(*) as total'))
            ->groupBy('w.posko_id')
            ->pluck('total', 'posko_id'), collect());

        $rows = $poskos
            ->when($poskoId !== '', fn ($collection) => $collection->where('id', $poskoId))
            ->map(function (Posko $posko) use ($progressRows, $pendingReschedules, $sessions, $map, $context, $readinessGate): array {
                $statusRows = $progressRows->where('posko_id', $posko->id);
                $session = $sessions->get($posko->id);

                return [
                    'posko' => $posko,
                    'session' => $session,
                    'p0' => $session ? P0Service::obligation($session->p0Items) : null,
                    'section_check' => $session && $map ? $this->sectionCheck($map, $session) : null,
                    'total' => (int) $statusRows->sum('total'),
                    'selesai' => (int) $statusRows->filter(fn ($row) => $row->status === WorkOrderStatus::Selesai)->sum('total'),
                    'aktif' => (int) $statusRows->filter(fn ($row) => $row->status->isActive())->sum('total'),
                    'reschedule' => (int) ($pendingReschedules[$posko->id] ?? 0),
                    'readiness' => $context['instance'] ? $readinessGate->assess($context['instance'], $posko) : [
                        'ready' => false,
                        'status' => PasilaReadinessGate::WAITING_GENERATOR,
                        'label' => 'PASILA belum tersedia',
                        'reason' => 'Menunggu penerbitan WO.',
                    ],
                ];
            })
            ->values();

        $verifiedByPosko = collect($entries)->whereNotNull('posko')->groupBy(fn (array $entry) => $entry['posko']->getKey());

        return view('admin.pasila.index', [
            'context' => $context,
            'filters' => ['posko_id' => $poskoId, 'work_date' => $context['work_date'], 'shift_code' => $context['shift_code']],
            'hasFilter' => $request->hasAny(['posko_id', 'work_date', 'shift_code']),
            'rows' => $rows,
            'poskos' => $poskos,
            'poskoOptions' => $poskos->pluck('nama_posko', 'id')->all(),
            'shiftOptions' => $this->shiftOptions($shifts),
            'targetPerShift' => ApkukShiftQuota::TARGET_PER_SHIFT,
            'verifiedByPosko' => $verifiedByPosko,
            'heldEntries' => collect($entries)->whereNull('posko')->values(),
            'blockedReason' => $opener->blockedReason(),
            'strategy' => $opener->strategy(),
            'unclosed' => $unclosed,
            'unclosedLimit' => self::UNCLOSED_LIMIT,
            'totals' => [
                'poskos' => $poskos->count(),
                'sessions' => $sessions->count(),
                'waiting' => $sessions->where('section_status', PasilaSession::SECTION_MENUNGGU)->count(),
                'closed' => $sessions->where('status', PasilaSession::STATUS_DITUTUP)->count(),
                'work_orders' => (int) $rows->sum('total'),
            ],
            'load' => $load,
        ]);
    }

    public function show(Request $request, Posko $posko, ShiftService $shifts, P0Service $p0, DataLoader $load, PoskoCrewPreview $crewService, PasilaCrewReportReview $crewReviewer): View
    {
        $context = $this->shiftContext($request, $shifts);
        $constrain = fn (Builder $query) => $query
            ->where('team_type', WorkOrder::TEAM_POSKO)
            ->where('work_type', WorkOrder::TYPE_PEMASANGAN_APKUK)
            ->where('posko_id', $posko->id)
            ->whereDate('work_date', $context['work_date'])
            ->where('shift_code', $context['shift_code']);

        $session = $load->attempt('sessions', fn () => $this->sessionsFor($context)->get($posko->id));
        $map = $load->attempt('sections', fn () => SectionPoskoMap::load());
        $findings = $session ? $load->attempt('findings', fn () => $session->findings()
            ->with(['media', 'personnel', 'submittedBy:id,name,username', 'submittedByTeam:id,code,name', 'keypoint:id,nama,jenis', 'penyulang:id,kode_penyulang,nama_penyulang'])
            ->orderBy('sequence')
            ->get(), collect()) : collect();
        $nilReport = $session ? $load->attempt('nil_report', fn () => $session->nilReport()->with(['personnel', 'submittedBy:id,name,username', 'supersededBy:id,sequence'])->first()) : null;
        $p0Items = $session ? $session->p0Items->sortBy('sequence')->values() : collect();
        $p0Sources = $session ? $load->attempt('p0_sources', fn () => $p0->candidates($session), []) : [];
        $sections = $map ? $map->sectionsForPosko($posko->getKey()) : [];
        $lastAssigned = $load->attempt('history', fn () => PasilaSession::query()
            ->join('shift_instances as s', 's.id', '=', 'pasila_sessions.shift_instance_id')
            ->where('pasila_sessions.posko_id', $posko->getKey())
            ->whereNotNull('pasila_sessions.section_key')
            ->orderByDesc('s.starts_at')
            ->get(['pasila_sessions.section_key', 's.operational_date', 's.shift_code'])
            ->unique('section_key')
            ->keyBy('section_key'), collect());

        return view('admin.pasila.show', [
            'posko' => $posko,
            'context' => $context,
            'crewPreview' => $load->attempt('posko_crew_preview', fn () => $crewService->forPosko($posko, $context['work_date'], $context['shift_code'])),
            'crewReportReview' => $session ? $load->attempt('pasila_crew_report_review', fn () => $crewReviewer->forSession($session)) : null,
            'filters' => ['work_date' => $context['work_date'], 'shift_code' => $context['shift_code']],
            'shiftOptions' => $this->shiftOptions($shifts),
            'targetPerShift' => ApkukShiftQuota::TARGET_PER_SHIFT,
            'session' => $session,
            'sectionCheck' => $session && $map ? $this->sectionCheck($map, $session) : null,
            'sections' => $sections,
            'sectionOptions' => collect($sections)->mapWithKeys(fn (array $entry) => [$entry['section'] => $entry['section'].' — '.$entry['penyulang']])->all(),
            'findings' => $findings,
            // Section temuan yang tidak lagi terverifikasi milik Posko ini pada referensi terkini (data dicatat apa adanya).
            'findingSectionNotes' => $map ? $findings->mapWithKeys(fn ($finding) => [$finding->id => $this->sectionNote($map, $finding->section_key, $posko->getKey())])->filter()->all() : [],
            'findingCodeLabels' => $load->attempt('codes', fn () => ReferenceCode::query()->where('category', ReferenceCode::CATEGORY_PASILA_FINDING)->pluck('label', 'code')->all(), []),
            'nilReport' => $nilReport,
            'p0Items' => $p0Items,
            'p0Obligation' => P0Service::obligation($p0Items),
            'p0SourceOptions' => collect($p0Sources)->mapWithKeys(fn (array $source) => [$source['source_type'].':'.$source['source_id'] => $source['label']])->all(),
            // Pengganti opsional (WP-03): usulan ditolak yang belum diganti, termasuk baris lama berstatus WAJIB.
            'p0ReplaceOptions' => $p0Items->filter(fn ($item) => in_array($item->stage(), [P0Item::STAGE_MENUNGGU_PENGGANTI, P0Item::STAGE_DITOLAK], true))->mapWithKeys(fn ($item) => [$item->id => $item->code.' (ditolak)'])->all(),
            'p0Schedule' => $session ? P0Controller::defaultSchedule($session, $shifts) : null,
            'p0Strategy' => $p0->strategy(),
            'lastAssigned' => $lastAssigned,
            'penyulangs' => $load->attempt('penyulangs', fn () => $posko->penyulangs()->orderBy('kode_penyulang')->get(), collect()),
            'fieldTeams' => $load->attempt('teams', fn () => FieldTeam::query()
                ->where('posko_id', $posko->id)
                ->withCount(['personnel' => fn ($query) => $query->where('is_active', true)])
                ->orderBy('name')
                ->get(), collect()),
            'workOrders' => $load->attempt('work_orders', fn () => $constrain(WorkOrder::query())
                ->with(['posko', 'penyulang', 'parent'])
                ->orderBy('code')
                ->paginate(20)
                ->withQueryString()
                ->tap(DataLoader::withinRange(...)), DataLoader::emptyPage(20)),
            'reschedules' => $load->attempt('reschedules', fn () => WorkOrderReschedule::query()
                ->with('workOrder')
                ->whereHas('workOrder', $constrain)
                ->latest()
                ->limit(20)
                ->get(), collect()),
            'load' => $load,
        ]);
    }

    public function open(Request $request, ShiftService $shifts, PasilaShiftOpener $opener): RedirectResponse
    {
        $result = $opener->openCurrent(PasilaSession::TRIGGER_ADMIN_WEB, $request->user());
        $current = $shifts->instanceAt();
        $redirect = redirect()->route('admin.pasila.index', ['work_date' => $current['operational_date'], 'shift_code' => $current['code']]);

        if ($result['status'] !== 'COMPLETED') {
            $detail = collect($result['blocked'] ?? [])->map(fn (array $row) => $row['posko'].': '.$row['reason'])->implode(' | ');

            return $redirect->withErrors(['opener' => trim(($result['message'] ?? 'PASILA belum tersedia.').' '.$detail)]);
        }

        return $redirect->with('flash', count($result['created']) > 0
            ? count($result['created']).' sesi PASILA dibuka untuk shift berjalan; '.$result['existing'].' sesi sudah ada sebelumnya.'
            : 'Semua Posko aktif sudah memiliki sesi PASILA untuk shift berjalan; tidak ada sesi baru.');
    }

    public function assignSection(Request $request, PasilaSession $pasilaSession, PasilaSectionService $sections): RedirectResponse
    {
        $data = $request->validate([
            'section' => ['required', 'string', 'max:255'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $session = $sections->assign($pasilaSession, $request->user(), $data['section'], $data['reason']);
        $shift = $session->shiftInstance;

        return redirect()
            ->route('admin.pasila.show', ['posko' => $session->posko_id, 'work_date' => $shift->operational_date->toDateString(), 'shift_code' => $shift->shift_code])
            ->with('flash', 'Section sesi '.$session->code.' ditetapkan: '.$session->section_name.'.');
    }

    /**
     * @return array{work_date: string, shift_code: string, shift: array{code: string, name: string, time: string, index: string}, is_current: bool, phase: string, window: array{start: CarbonImmutable, end: CarbonImmutable}}
     */
    private function shiftContext(Request $request, ShiftService $shifts): array
    {
        $current = $shifts->current();
        $workDate = QueryInput::date($request, 'work_date') ?: $shifts->operationalDate();
        $shiftCode = QueryInput::choice($request, 'shift_code', $shifts->codes(), $current['code']);
        $window = $shifts->window($workDate, $shiftCode);
        $now = CarbonImmutable::now();

        return [
            'work_date' => $workDate,
            'shift_code' => $shiftCode,
            'shift' => $shifts->describe($shiftCode),
            'is_current' => $workDate === $shifts->operationalDate() && $shiftCode === $current['code'],
            // Fase shift terhadap sekarang: BELUM_MULAI | BERJALAN | BERAKHIR.
            'phase' => $now->lt($window['start']) ? 'BELUM_MULAI' : ($now->lt($window['end']) ? 'BERJALAN' : 'BERAKHIR'),
            'window' => $window,
            'instance' => ShiftInstance::query()->whereDate('operational_date', $workDate)->where('shift_code', $shiftCode)->first(),
        ];
    }

    /**
     * @return Collection<string, PasilaSession> sesi shift ini per posko_id
     */
    private function sessionsFor(array $context): Collection
    {
        $instance = ShiftInstance::query()->whereDate('operational_date', $context['work_date'])->where('shift_code', $context['shift_code'])->first();

        return $instance === null
            ? collect()
            : PasilaSession::query()->where('shift_instance_id', $instance->id)
                ->with(['penyulang', 'shiftInstance', 'sectionSetBy:id,name,username', 'openedBy:id,name,username', 'nilReport', 'p0Items.workOrder', 'closure'])
                ->withCount('findings')
                ->get()->keyBy('posko_id');
    }

    /**
     * Apakah Section sesi masih terverifikasi milik Posko yang sama pada referensi terkini.
     *
     * @return array{valid: bool, note: ?string}
     */
    private function sectionCheck(SectionPoskoMap $map, PasilaSession $session): array
    {
        if (! $session->hasSection()) {
            return ['valid' => false, 'note' => null];
        }
        $note = $this->sectionNote($map, $session->section_key, $session->posko_id);

        return ['valid' => $note === null, 'note' => $note];
    }

    /**
     * Catatan bila Section (ternormalisasi) tidak lagi terverifikasi milik Posko pada referensi terkini.
     */
    private function sectionNote(SectionPoskoMap $map, string $sectionKey, string $poskoId): ?string
    {
        $entry = $map->entry($sectionKey);

        return match (true) {
            $entry === null => 'Section tidak lagi ada pada referensi SECTION_PIC_RAW terkini.',
            $entry['posko'] === null => 'Referensi terkini menahan Section ini: '.(SectionPoskoMap::LABELS[$entry['reason']] ?? $entry['reason']).'.',
            $entry['posko']->getKey() !== $poskoId => 'Referensi terkini mencatat Section ini milik Posko '.$entry['posko']->nama_posko.'.',
            default => null,
        };
    }

    private function shiftWorkOrders(array $context): Builder
    {
        return WorkOrder::query()
            ->apkuk()
            ->whereDate('work_date', $context['work_date'])
            ->where('shift_code', $context['shift_code']);
    }

    /**
     * @return array<string, string>
     */
    private function shiftOptions(ShiftService $shifts): array
    {
        $options = [];
        foreach ($shifts->codes() as $code) {
            $shift = $shifts->describe($code);
            $options[$code] = "Shift {$code} ({$shift['name']}, {$shift['time']})";
        }

        return $options;
    }
}
