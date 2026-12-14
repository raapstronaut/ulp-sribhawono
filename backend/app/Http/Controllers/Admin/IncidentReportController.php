<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\IncidentReport;
use App\Models\IncidentReportMedia;
use App\Models\Penyulang;
use App\Models\Posko;
use App\Models\ReferenceCode;
use App\Services\Incident\IncidentReader;
use App\Services\Incident\IncidentReportService;
use App\Services\ShiftService;
use App\Services\Work\MediaStore;
use App\Support\IncidentReportSchema;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * WP-06 — modul Laporan Gangguan di Web Admin: ringkasan (legacy / internal belum tervalidasi /
 * internal tervalidasi), daftar dengan filter, berlangsung, pulih, antrean validasi, detail
 * (lokasi/aset, foto, riwayat, duplikat), koreksi, validasi TL, tindak lanjut, peta, dan ekspor CSV.
 */
final class IncidentReportController extends Controller
{
    public const VIEWS = ['semua', 'berlangsung', 'pulih', 'antrean', 'sps'];

    public function __construct(
        private readonly IncidentReportService $incidents,
        private readonly IncidentReader $reader,
    ) {}

    public function index(Request $request): View
    {
        $filters = $this->filters($request);
        $view = in_array($request->query('view'), self::VIEWS, true) ? $request->query('view') : 'semua';
        $ready = IncidentReportSchema::ready();

        $internal = null;
        $legacy = null;
        $mapPoints = [];
        if ($view === 'sps' || $filters['source'] === IncidentReport::SOURCE_LEGACY_SPS) {
            $legacy = $this->reader->legacyQuery($filters)->orderByDesc('tanggal_kejadian')->orderByDesc('id_gangguan')->paginate(30)->withQueryString();
        } elseif ($ready) {
            $query = $this->viewQuery($view, $filters)->with(['penyulang:id,nama_penyulang', 'posko:id,nama_posko', 'fieldTeam:id,code']);
            $mapPoints = (clone $query)->whereNotNull('latitude')->limit(300)->get(['id', 'code', 'latitude', 'longitude', 'recovery_status', 'validation_status'])
                ->map(fn (IncidentReport $r) => ['code' => $r->code, 'lat' => (float) $r->latitude, 'lng' => (float) $r->longitude, 'url' => route('admin.incidents.show', $r), 'recovery' => $r->recovery_status, 'validation' => $r->validation_status])->all();
            $internal = $query->orderByDesc('occurred_at')->paginate(30)->withQueryString();
        }

        return view('admin.incidents.index', [
            'ready' => $ready,
            'enabled' => IncidentReportService::enabled(),
            'view' => $view,
            'filters' => $filters,
            'summary' => $this->reader->summary($filters),
            'internal' => $internal,
            'legacy' => $legacy,
            'mapPoints' => $mapPoints,
            'penyulangOptions' => Penyulang::query()->orderBy('nama_penyulang')->pluck('nama_penyulang', 'id')->all(),
            'poskoOptions' => Posko::query()->orderBy('nama_posko')->pluck('nama_posko', 'id')->all(),
            'causeOptions' => ReferenceCode::options(ReferenceCode::CATEGORY_INCIDENT_CAUSE),
        ]);
    }

    public function create(): View
    {
        return view('admin.incidents.create', [
            'ready' => IncidentReportSchema::ready(),
            'enabled' => IncidentReportService::enabled(),
            'penyulangOptions' => Penyulang::query()->where('is_active', true)->orderBy('nama_penyulang')->pluck('nama_penyulang', 'id')->all(),
            'poskoOptions' => Posko::query()->where('is_active', true)->orderBy('nama_posko')->pluck('nama_posko', 'id')->all(),
            'causeOptions' => ReferenceCode::options(ReferenceCode::CATEGORY_INCIDENT_CAUSE),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate($this->rules() + [
            'posko_id' => ['required', 'uuid'],
            'admin_reason' => ['required', 'string', 'max:1000'],
            'photos' => ['nullable', 'array', 'max:10'],
            'photos.*' => ['file', 'mimes:'.implode(',', MediaStore::MIMES), 'max:'.MediaStore::MAX_KILOBYTES],
        ]);
        $report = $this->incidents->createFromAdmin($request->user(), $data, $request->file('photos', []));

        return redirect()->route('admin.incidents.show', $report)->with('status', "Laporan {$report->code} tercatat (menunggu validasi TL).");
    }

    public function show(string $incident): View
    {
        $report = $this->find($incident);
        $report->load(['penyulang', 'posko', 'fieldTeam', 'keypoint', 'reportedBy:id,name', 'validatedBy:id,name', 'followUpWorkOrder:id,code,status', 'media', 'events.actor:id,name']);

        return view('admin.incidents.show', [
            'report' => $report,
            'duplicates' => $this->incidents->possibleDuplicates($report),
            'penyulangOptions' => Penyulang::query()->where('is_active', true)->orderBy('nama_penyulang')->pluck('nama_penyulang', 'id')->all(),
            'causeOptions' => ReferenceCode::options(ReferenceCode::CATEGORY_INCIDENT_CAUSE),
            'local' => fn ($at) => $at === null ? null : CarbonImmutable::instance($at)->setTimezone(ShiftService::TIMEZONE)->format('Y-m-d\TH:i'),
        ]);
    }

    public function approve(Request $request, string $incident): RedirectResponse
    {
        $this->incidents->approve($this->find($incident), $request->user(), $request->input('note'), $request->boolean('confirm_distinct'));

        return back()->with('status', 'Laporan divalidasi TL.');
    }

    public function requestCorrection(Request $request, string $incident): RedirectResponse
    {
        $request->validate(['note' => ['required', 'string', 'max:2000']]);
        $this->incidents->requestCorrection($this->find($incident), $request->user(), (string) $request->input('note'));

        return back()->with('status', 'Permintaan koreksi dikirim ke POSKO.');
    }

    public function reject(Request $request, string $incident): RedirectResponse
    {
        $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        $this->incidents->reject($this->find($incident), $request->user(), (string) $request->input('reason'));

        return back()->with('status', 'Laporan ditolak.');
    }

    public function correct(Request $request, string $incident): RedirectResponse
    {
        $data = $request->validate($this->rules() + ['note' => ['required', 'string', 'max:2000']]);
        $input = array_intersect_key($data, array_flip(IncidentReportService::CORRECTABLE));
        $this->incidents->correct($this->find($incident), $request->user(), $input, $data['note']);

        return back()->with('status', 'Koreksi tersimpan; laporan kembali menunggu validasi.');
    }

    public function linkLegacy(Request $request, string $incident): RedirectResponse
    {
        $data = $request->validate(['linked_gangguan_id' => ['nullable', 'string', 'max:100'], 'note' => ['required', 'string', 'max:2000']]);
        $this->incidents->linkLegacy($this->find($incident), $request->user(), $data['linked_gangguan_id'] ?? null, $data['note']);

        return back()->with('status', 'Tautan riwayat SPS diperbarui.');
    }

    public function linkFollowUp(Request $request, string $incident): RedirectResponse
    {
        $data = $request->validate(['work_order_code' => ['required', 'string', 'max:40'], 'note' => ['nullable', 'string', 'max:2000']]);
        $this->incidents->linkFollowUp($this->find($incident), $request->user(), $data['work_order_code'], $data['note'] ?? null);

        return back()->with('status', 'WO tindak lanjut ditautkan.');
    }

    public function media(string $media): Response
    {
        abort_unless(IncidentReportSchema::ready(), 404);
        $file = IncidentReportMedia::query()->findOrFail($media);
        abort_unless(Storage::disk($file->disk)->exists($file->storage_path), 404, 'File foto tidak ditemukan di penyimpanan.');

        return Storage::disk($file->disk)->response($file->storage_path, basename($file->storage_path), [
            'Content-Type' => $file->mime_type ?: 'application/octet-stream',
            'Cache-Control' => 'private, max-age=600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Ekspor CSV sesuai filter; internal dan SPS dipisah oleh kolom "sumber". */
    public function export(Request $request): StreamedResponse
    {
        $filters = $this->filters($request);
        $view = in_array($request->query('view'), self::VIEWS, true) ? $request->query('view') : 'semua';
        $filename = 'laporan-gangguan-'.$filters['from'].'-'.$filters['to'].'.csv';

        return response()->streamDownload(function () use ($filters, $view): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['sumber', 'kode/id', 'posko', 'penyulang', 'no_tiang', 'waktu_kejadian_wib', 'waktu_pulih_wib', 'durasi_menit', 'status_pemulihan', 'status_validasi', 'penyebab', 'uraian', 'nomor_apkt', 'diterima_server_wib']);
            $includeInternal = $filters['source'] !== IncidentReport::SOURCE_LEGACY_SPS && $view !== 'sps';
            $includeLegacy = in_array($filters['source'], [null, IncidentReport::SOURCE_LEGACY_SPS], true) && in_array($view, ['semua', 'sps'], true) && empty($filters['posko_id']);
            if ($includeInternal && IncidentReportSchema::ready()) {
                $this->viewQuery($view, $filters)->with(['penyulang:id,nama_penyulang', 'posko:id,nama_posko'])->orderBy('occurred_at')
                    ->chunk(500, function ($rows) use ($out): void {
                        foreach ($rows as $r) {
                            fputcsv($out, [IncidentReport::SOURCE_INTERNAL, $r->code, $r->posko?->nama_posko, $r->penyulang?->nama_penyulang, $r->no_tiang,
                                IncidentReport::wib($r->occurred_at), IncidentReport::wib($r->recovered_at), $r->durationMinutes(), $r->recoveryLabel(), $r->validationLabel(),
                                $r->cause_code ?? $r->cause_note, $this->csvText($r->description), $r->apkt_number, IncidentReport::wib($r->received_at)]);
                        }
                    });
            }
            if ($includeLegacy) {
                $this->reader->legacyQuery($filters)->orderBy('tanggal_kejadian')->orderBy('id_gangguan')
                    ->select(['id_gangguan', 'tanggal_kejadian', 'penyulang', 'no_tiang', 'lepas', 'masuk', 'lama_padam_menit', 'penyebab', 'uraian_penyebab'])
                    ->chunk(500, function ($rows) use ($out): void {
                        foreach ($rows as $g) {
                            fputcsv($out, [IncidentReport::SOURCE_LEGACY_SPS, $g->id_gangguan, null, $g->penyulang, $g->no_tiang,
                                trim($g->tanggal_kejadian.' '.$g->lepas), trim($g->tanggal_kejadian.' '.$g->masuk), $g->lama_padam_menit, null, 'Riwayat SPS',
                                $g->penyebab, $this->csvText($g->uraian_penyebab), $g->id_gangguan, null]);
                        }
                    });
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    // ------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function filters(Request $request): array
    {
        $today = CarbonImmutable::now(ShiftService::TIMEZONE);
        $date = fn (?string $v, CarbonImmutable $fallback) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $v) ? (string) $v : $fallback->toDateString();
        $from = $date($request->query('from'), $today->subDays(30));
        $to = $date($request->query('to'), $today);
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        $source = in_array($request->query('source'), [IncidentReport::SOURCE_INTERNAL, IncidentReport::SOURCE_LEGACY_SPS], true) ? $request->query('source') : null;

        return [
            'from' => $from,
            'to' => $to,
            'penyulang_id' => preg_match('/^[0-9a-f-]{36}$/i', (string) $request->query('penyulang_id')) ? $request->query('penyulang_id') : null,
            'posko_id' => preg_match('/^[0-9a-f-]{36}$/i', (string) $request->query('posko_id')) ? $request->query('posko_id') : null,
            'cause' => filled($request->query('cause')) ? mb_substr((string) $request->query('cause'), 0, 64) : null,
            'source' => $source,
            'validation_status' => array_key_exists((string) $request->query('validation_status'), IncidentReport::VALIDATION_LABELS) ? $request->query('validation_status') : null,
        ];
    }

    /** @param array<string, mixed> $filters */
    private function viewQuery(string $view, array $filters): Builder
    {
        $query = $this->reader->internalQuery($filters);

        return match ($view) {
            'berlangsung' => $query->where('recovery_status', IncidentReport::RECOVERY_BELUM)->where('validation_status', '!=', IncidentReport::VALIDATION_DITOLAK),
            'pulih' => $query->where('recovery_status', IncidentReport::RECOVERY_PULIH),
            'antrean' => $query->whereIn('validation_status', [IncidentReport::VALIDATION_MENUNGGU]),
            default => $query,
        };
    }

    /** @return array<string, array<int, mixed>> */
    private function rules(): array
    {
        return [
            'penyulang_id' => ['required', 'uuid'],
            'occurred_at' => ['required', 'date'],
            'recovered_at' => ['nullable', 'date'],
            'description' => ['required', 'string', 'max:4000'],
            'actions_taken' => ['nullable', 'string', 'max:4000'],
            'cause_code' => ['nullable', 'string', 'max:64'],
            'cause_note' => ['nullable', 'string', 'max:2000'],
            'no_tiang' => ['nullable', 'string', 'max:64'],
            'keypoint_id' => ['nullable', 'integer', 'min:1'],
            'asset_label' => ['nullable', 'string', 'max:255'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'apkt_number' => ['nullable', 'string', 'max:64'],
        ];
    }

    private function find(string $id): IncidentReport
    {
        abort_unless(IncidentReportSchema::ready() && preg_match('/^[0-9a-f-]{36}$/i', $id), 404);

        return IncidentReport::query()->findOrFail($id);
    }

    /** Cegah formula injection pada Excel. */
    private function csvText(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return preg_match('/^[=+\-@]/', $value) ? "'".$value : $value;
    }
}
