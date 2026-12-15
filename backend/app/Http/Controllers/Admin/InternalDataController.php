<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ApkukInternalNeed;
use App\Models\FieldTeam;
use App\Models\IncidentReport;
use App\Models\InspectionFinding;
use App\Models\NetworkAsset;
use App\Models\Penyulang;
use App\Models\Posko;
use App\Models\SectionAliasDecision;
use App\Models\VegetationObservation;
use App\Models\VegetationTree;
use App\Models\WorkOrder;
use App\Models\WorkOrderLocationTarget;
use App\Services\Apkuk\ApkukNeedPool;
use App\Services\Apkuk\ApkukNeedService;
use App\Services\Apkuk\SectionPoskoMap;
use App\Services\ApkukCandidateService;
use App\Services\DataQuality\ApkukDataQuality;
use App\Services\DataQuality\SectionMappingSimulation;
use App\Services\MasterData\InternalMasterDataService;
use App\Services\MasterData\NetworkAssetService;
use App\Services\MasterData\SectionAliasDecisionService;
use App\Services\ShiftService;
use App\Services\Vegetation\ReadOnlySnapshot;
use App\Support\DataIndependenceSchema;
use App\Support\Export\XlsxWriter;
use App\Support\IncidentReportSchema;
use App\Support\InspectionRowSchema;
use App\Support\InternalAssetSchema;
use App\Support\PenyulangName;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * WP-07 — Data Internal: master POSKO/penyulang/pohon dikelola TL, keputusan alias Section,
 * relasi aset, kualitas data internal, dan ekspor. SPS/AppSheet hanya sumber historis/transisi;
 * halaman ini tidak menjalankan sinkronisasi apa pun.
 */
final class InternalDataController extends Controller
{
    public const TABS = ['posko' => 'POSKO', 'penyulang' => 'Penyulang & POSKO', 'aset' => 'Aset Jaringan', 'apkuk' => 'Kebutuhan APKUK', 'pohon' => 'Identitas Pohon', 'alias' => 'Alias Section', 'kualitas' => 'Kualitas Data Internal', 'ekspor' => 'Ekspor'];

    /** Batas baris tampilan cetak; data lebih besar memakai CSV/XLSX. */
    private const PRINT_LIMIT = 2000;

    public const EXPORTS = [
        'work-orders' => 'WO dan realisasi',
        'inspection-findings' => 'Temuan INSPEKSI',
        'incidents' => 'Laporan gangguan internal',
        'assets' => 'Aset internal (POSKO, penyulang, pohon, aset jaringan)',
        'apkuk-needs' => 'Kebutuhan APKUK internal',
        'vegetation' => 'Observasi vegetasi',
        'team-history' => 'Riwayat kerja per tim',
    ];

    public function __construct(private readonly InternalMasterDataService $masters) {}

    public function index(Request $request): View
    {
        $tab = array_key_exists((string) $request->query('tab'), self::TABS) ? (string) $request->query('tab') : 'posko';
        $ready = DataIndependenceSchema::ready();
        $data = ['tab' => $tab, 'ready' => $ready, 'tabs' => self::TABS, 'exports' => self::EXPORTS];

        $data += match ($tab) {
            'posko' => ['rows' => Posko::query()->withCount(['penyulangs'])->orderBy('kode_posko')->get()],
            'penyulang' => ['rows' => Penyulang::query()->with('poskos:id,kode_posko,nama_posko')->orderBy('kode_penyulang')->get()],
            'pohon' => ['rows' => $ready ? VegetationTree::query()->with('penyulang:id,nama_penyulang')->orderBy('id_pohon')->paginate(50)->withQueryString() : null],
            'aset' => ['assetReady' => InternalAssetSchema::ready(), 'rows' => InternalAssetSchema::ready() ? NetworkAsset::query()->with('penyulang:id,nama_penyulang')
                ->when(in_array($request->query('type'), array_keys(NetworkAsset::TYPES), true), fn ($q) => $q->where('asset_type', $request->query('type')))
                ->orderBy('asset_type')->orderBy('asset_code')->paginate(50)->withQueryString() : null],
            'apkuk' => $this->needData(),
            'alias' => $this->aliasData(),
            'kualitas' => ['quality' => $this->quality()],
            default => [],
        };

        return view('admin.internal-data.index', $data);
    }

    public function form(string $type, ?string $id = null): View
    {
        $model = $id === null ? null : $this->find($type, $id);

        return view('admin.internal-data.form', [
            'type' => $type,
            'model' => $model,
            'ready' => $type === 'aset' ? InternalAssetSchema::ready() : DataIndependenceSchema::ready(),
            'assetTypes' => NetworkAsset::TYPES,
            'inUse' => $model === null ? false : match (true) {
                $model instanceof NetworkAsset => app(NetworkAssetService::class)->inUse($model),
                $model instanceof Posko => $this->masters->poskoInUse($model),
                $model instanceof Penyulang => $this->masters->penyulangInUse($model),
                $model instanceof VegetationTree => $this->masters->treeInUse($model->id_pohon),
            },
            'poskoOptions' => Posko::query()->orderBy('nama_posko')->get(['id', 'kode_posko', 'nama_posko', 'is_active']),
            'penyulangOptions' => Penyulang::query()->orderBy('nama_penyulang')->pluck('nama_penyulang', 'id')->all(),
            'selectedPoskos' => $model instanceof Penyulang ? $model->poskos()->pluck('poskos.id')->all() : [],
        ]);
    }

    public function save(Request $request, string $type, ?string $id = null): RedirectResponse
    {
        $model = $id === null ? null : $this->find($type, $id);
        $reason = $request->input('reason');
        $user = $request->user();
        match ($type) {
            'posko' => $this->masters->savePosko($user, $model, $request->validate([
                'kode_posko' => ['required', 'string', 'max:50'],
                'nama_posko' => ['required', 'string', 'max:255'],
                'is_active' => ['nullable', 'boolean'],
            ]) + ['is_active' => $request->boolean('is_active')], $reason),
            'penyulang' => $this->masters->savePenyulang($user, $model, $request->validate([
                'kode_penyulang' => ['required', 'string', 'max:50'],
                'nama_penyulang' => ['required', 'string', 'max:255'],
                'gardu_induk' => ['nullable', 'string', 'max:255'],
                'is_active' => ['nullable', 'boolean'],
                'posko_ids' => ['nullable', 'array'],
                'posko_ids.*' => ['uuid'],
            ]) + ['is_active' => $request->boolean('is_active')], $reason),
            'pohon' => $this->masters->saveTree($user, $model, $request->validate([
                'id_pohon' => ['required', 'string', 'max:64'],
                'penyulang_id' => ['nullable', 'uuid'],
                'label' => ['nullable', 'string', 'max:255'],
                'no_tiang_terdekat' => ['nullable', 'string', 'max:64'],
                'latitude' => ['nullable', 'numeric', 'between:-90,90'],
                'longitude' => ['nullable', 'numeric', 'between:-180,180'],
                'is_active' => ['nullable', 'boolean'],
                'note' => ['nullable', 'string', 'max:2000'],
            ]) + ['is_active' => $request->boolean('is_active')], $reason),
            'aset' => app(NetworkAssetService::class)->save($user, $model, $request->validate([
                'asset_type' => ['required', 'string', 'in:'.implode(',', array_keys(NetworkAsset::TYPES))],
                'asset_code' => ['required', 'string', 'max:100'],
                'penyulang_id' => ['required', 'uuid'],
                'name' => ['nullable', 'string', 'max:255'],
                'latitude' => ['nullable', 'numeric', 'between:-90,90'],
                'longitude' => ['nullable', 'numeric', 'between:-180,180'],
                'reference' => ['nullable', 'string', 'max:255'],
                'note' => ['nullable', 'string', 'max:2000'],
                'is_active' => ['nullable', 'boolean'],
            ]) + ['is_active' => $request->boolean('is_active')], $reason),
            default => abort(404),
        };

        return redirect()->route('admin.internal-data.index', ['tab' => $type])->with('status', 'Data tersimpan dan tercatat di Audit Log.');
    }

    public function destroy(Request $request, string $type, string $id): RedirectResponse
    {
        $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']]);
        $this->masters->delete($request->user(), $this->find($type, $id), (string) $request->input('reason'));

        return redirect()->route('admin.internal-data.index', ['tab' => $type])->with('status', 'Data dihapus (tanpa riwayat).');
    }

    public function decideAlias(Request $request, SectionAliasDecisionService $decisions): RedirectResponse
    {
        $data = $request->validate([
            'penyulang' => ['required', 'string', 'max:120'],
            'alias' => ['required', 'string', 'max:255'],
            'canonical' => ['required', 'string', 'max:255'],
            'decision' => ['required', 'in:APPROVED,REJECTED,REVOKED'],
            'reference' => ['required', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        $impact = collect($this->aliasData()['simulation']['aliases'] ?? [])
            ->first(fn (array $a) => SectionAliasDecisionService::key($a['penyulang'], $a['alias'], $a['canonical']) === SectionAliasDecisionService::key($data['penyulang'], $data['alias'], $data['canonical']));
        $decisions->decide($request->user(), $data['penyulang'], $data['alias'], $data['canonical'], $data['decision'], $data['reference'], $data['note'] ?? null,
            $impact === null ? null : array_intersect_key($impact, array_flip(['active_reports', 'held_now', 'released_if_approved', 'proposed_posko', 'state'])));

        return redirect()->route('admin.internal-data.index', ['tab' => 'alias'])->with('status', 'Keputusan alias tercatat. Hanya berlaku untuk pemetaan kandidat baru; WO aktif tidak dipindah.');
    }

    public function storeNeed(Request $request, ApkukNeedService $needs): RedirectResponse
    {
        $data = $request->validate([
            'penyulang_id' => ['required', 'uuid'],
            'no_tiang' => ['nullable', 'required_without:network_asset_id', 'string', 'max:100'],
            'network_asset_id' => ['nullable', 'uuid'],
            'quantity' => ['required', 'integer', 'min:1', 'max:50'],
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
            'reference' => ['nullable', 'string', 'max:255'],
            'section_name' => ['nullable', 'string', 'max:255'],
            'latitude' => ['nullable', 'numeric'],
            'longitude' => ['nullable', 'numeric'],
        ]);
        $need = $needs->create($request->user(), $data + ['supersede_legacy' => $request->boolean('supersede_legacy')]);

        return redirect()->route('admin.internal-data.index', ['tab' => 'apkuk'])->with('status', "Kebutuhan APKUK tiang {$need->no_tiang} tercatat. Masuk kolam kandidat POSKO; belum ada WO yang diterbitkan.");
    }

    public function cancelNeed(Request $request, string $need, ApkukNeedService $needs): RedirectResponse
    {
        $request->validate(['cancel_reason' => ['required', 'string', 'min:5', 'max:1000']]);
        $needs->cancel($request->user(), $this->need($need), (string) $request->input('cancel_reason'));

        return redirect()->route('admin.internal-data.index', ['tab' => 'apkuk'])->with('status', 'Kebutuhan dibatalkan dan tercatat di Audit Log.');
    }

    public function needWorkOrderForm(string $need, ShiftService $shifts): View
    {
        $model = $this->need($need)->load('penyulang');

        return view('admin.internal-data.need-work-order', [
            'need' => $model,
            'poskoOptions' => Posko::query()->where('is_active', true)->orderBy('nama_posko')->pluck('nama_posko', 'id')->all(),
            'teamOptions' => FieldTeam::query()->where('role', WorkOrder::TEAM_POSKO)->where('is_active', true)->orderBy('name')->get(['id', 'name', 'posko_id']),
            'shiftCodes' => $shifts->codes(),
            'today' => $shifts->today(),
            'mapping' => SectionPoskoMap::load()->resolve(PenyulangName::canonical($model->penyulang?->kode_penyulang), $model->section_name),
        ]);
    }

    public function storeNeedWorkOrder(Request $request, string $need, ApkukNeedService $needs): RedirectResponse
    {
        $data = $request->validate([
            'posko_id' => ['required', 'uuid'],
            'field_team_id' => ['nullable', 'uuid'],
            'work_date' => ['required', 'date_format:Y-m-d'],
            'shift_code' => ['required', 'string', 'size:1'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $wo = $needs->createManualWorkOrder($this->need($need), $request->user(), $data);

        return redirect()->route('admin.work-orders.show', $wo)->with('flash', "WO {$wo->code} diterbitkan dari kebutuhan APKUK internal (tanpa baris SPS).");
    }

    /** C6 — relasi aset: hanya kecocokan persis; tanpa tautan spekulatif. */
    public function asset(Request $request): View
    {
        $noTiang = mb_strtoupper(trim((string) $request->query('no_tiang', '')));
        $keypointId = ctype_digit((string) $request->query('keypoint_id')) ? (int) $request->query('keypoint_id') : null;
        $idPohon = trim((string) $request->query('id_pohon', ''));
        $relations = [];

        if ($noTiang !== '') {
            $relations['WO APKUK (tiang)'] = DB::table('work_order_apkuk_targets as t')->join('work_orders as w', 'w.id', '=', 't.work_order_id')
                ->whereRaw('upper(trim(t.no_tiang)) = ?', [$noTiang])->select('w.id', 'w.code', 'w.status', 'w.work_date')->orderByDesc('w.work_date')->limit(50)->get()
                ->map(fn ($r) => ['label' => $r->code, 'detail' => $r->status.' · '.$r->work_date, 'url' => route('admin.work-orders.show', $r->id)])->all();
            $relations['Temuan INSPEKSI (tiang APKUK)'] = InspectionFinding::query()->whereRaw('upper(trim(apkuk_no_tiang)) = ?', [$noTiang])->with('inspection:id,code')->limit(50)->get()
                ->map(fn ($f) => ['label' => $f->inspection?->code.' · '.$f->finding_code, 'detail' => $f->validation_status, 'url' => route('admin.inspeksi.show', $f->inspection_id)])->all();
            if (IncidentReportSchema::ready()) {
                $relations['Laporan gangguan internal'] = IncidentReport::query()->whereRaw('upper(trim(no_tiang)) = ?', [$noTiang])->limit(50)->get()
                    ->map(fn ($r) => ['label' => $r->code, 'detail' => $r->validationLabel().' · '.IncidentReport::wib($r->occurred_at), 'url' => route('admin.incidents.show', $r)])->all();
            }
            $relations['Riwayat gangguan SPS (legacy)'] = DB::table('gangguans')->whereRaw('upper(trim(no_tiang)) = ?', [$noTiang])->orderByDesc('tanggal_kejadian')->limit(50)->get(['id_gangguan', 'tanggal_kejadian', 'penyebab'])
                ->map(fn ($g) => ['label' => $g->id_gangguan, 'detail' => $g->tanggal_kejadian.' · '.($g->penyebab ?? 'penyebab tidak tercatat'), 'url' => null])->all();
            if (Schema::hasTable('p0_items')) {
                $relations['P0'] = DB::table('p0_items')->whereRaw('upper(trim(asset_label)) = ?', [$noTiang])->limit(50)->get(['code', 'origin'])
                    ->map(fn ($p) => ['label' => $p->code, 'detail' => $p->origin, 'url' => null])->all();
            }
        }
        if ($noTiang !== '' && InternalAssetSchema::ready()) {
            $relations['Aset internal TL (kode sama)'] = NetworkAsset::query()->where('asset_code', $noTiang)->get()
                ->map(fn ($a) => ['label' => $a->asset_type.' '.$a->asset_code, 'detail' => $a->origin.($a->is_active ? '' : ' · nonaktif'), 'url' => route('admin.internal-data.edit', ['aset', $a->id])])->all();
            $internalIds = NetworkAsset::query()->where('asset_code', $noTiang)->pluck('id')->map(fn ($id) => (string) $id)->all();
            $relations['WO pada aset internal (HARSUS)'] = $internalIds === [] ? [] : DB::table('work_order_location_targets as t')->join('work_orders as w', 'w.id', '=', 't.work_order_id')
                ->where('t.target_type', WorkOrderLocationTarget::TYPE_ASET_INTERNAL)->whereIn('t.source_ref', $internalIds)
                ->select('w.id', 'w.code', 'w.status', 'w.work_type', 'w.work_date')->orderByDesc('w.work_date')->limit(50)->get()
                ->map(fn ($r) => ['label' => $r->code, 'detail' => $r->work_type.' · '.$r->status.' · '.$r->work_date, 'url' => route('admin.work-orders.show', $r->id)])->all();
            $relations['Kebutuhan APKUK internal'] = ApkukInternalNeed::query()->where('no_tiang', $noTiang)->with(['followUpWorkOrder:id,code,status', 'followUpWorkOrder.apkukTarget'])->get()
                ->map(fn ($n) => ['label' => $n->no_tiang.' · '.$n->quantity.' bh', 'detail' => $n->realization()['label'].($n->followUpWorkOrder ? ' · '.$n->followUpWorkOrder->code : ''), 'url' => $n->followUpWorkOrder ? route('admin.work-orders.show', $n->followUpWorkOrder) : route('admin.internal-data.index', ['tab' => 'apkuk'])])->all();
        }
        if ($keypointId !== null) {
            $relations['Temuan INSPEKSI (keypoint)'] = InspectionFinding::query()->where('keypoint_id', $keypointId)->with('inspection:id,code')->limit(50)->get()
                ->map(fn ($f) => ['label' => $f->inspection?->code.' · '.$f->finding_code, 'detail' => $f->validation_status, 'url' => route('admin.inspeksi.show', $f->inspection_id)])->all();
            if (IncidentReportSchema::ready()) {
                $relations['Laporan gangguan (keypoint)'] = IncidentReport::query()->where('keypoint_id', $keypointId)->limit(50)->get()
                    ->map(fn ($r) => ['label' => $r->code, 'detail' => $r->validationLabel(), 'url' => route('admin.incidents.show', $r)])->all();
            }
        }
        if ($idPohon !== '') {
            $relations['WO ROW (pohon)'] = DB::table('work_order_location_targets as t')->join('work_orders as w', 'w.id', '=', 't.work_order_id')
                ->where('t.target_key', 'POHON:'.$idPohon)->select('w.id', 'w.code', 'w.status', 'w.work_type')->limit(50)->get()
                ->map(fn ($r) => ['label' => $r->code, 'detail' => $r->work_type.' · '.$r->status, 'url' => route('admin.work-orders.show', $r->id)])->all();
            if (InspectionRowSchema::ready()) {
                $relations['Observasi vegetasi'] = VegetationObservation::query()->where('id_pohon', $idPohon)->with(['finding', 'report'])->orderByDesc('observed_at')->limit(50)->get()
                    ->map(fn ($o) => ['label' => $o->sourceLabel(), 'detail' => IncidentReport::wib($o->observed_at).' · '.$o->validationLabel(), 'url' => route('admin.vegetation-observations.index', ['id_pohon' => $idPohon])])->all();
            }
            $relations['Data SPS vegetasi (mentah)'] = DB::table('vegetasi_source_rows')->where('id_pohon_raw', $idPohon)->limit(5)->get(['id', 'penyulang_raw'])
                ->map(fn ($v) => ['label' => 'Baris SPS #'.$v->id, 'detail' => (string) $v->penyulang_raw, 'url' => null])->all();
        }

        return view('admin.internal-data.asset', compact('noTiang', 'keypointId', 'idPohon', 'relations'));
    }

    /**
     * C8 — ekspor sesuai filter tanggal (WIB) dan hak akses Admin. Format: csv (default), xlsx
     * (tanpa dependensi, ekstensi zip PHP), print (HTML siap cetak/Simpan sebagai PDF di browser).
     */
    public function export(Request $request, string $dataset): StreamedResponse|RedirectResponse|BinaryFileResponse|View
    {
        abort_unless(array_key_exists($dataset, self::EXPORTS), 404);
        $today = CarbonImmutable::now(ShiftService::TIMEZONE);
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query('from')) ? (string) $request->query('from') : $today->subDays(30)->toDateString();
        $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query('to')) ? (string) $request->query('to') : $today->toDateString();
        $team = preg_match('/^[0-9a-f-]{36}$/i', (string) $request->query('field_team_id')) ? (string) $request->query('field_team_id') : null;
        $format = in_array($request->query('format'), ['xlsx', 'print'], true) ? (string) $request->query('format') : 'csv';
        if ($dataset === 'incidents' && $format === 'csv') {
            return redirect()->route('admin.incidents.export', ['from' => $from, 'to' => $to]);
        }
        $rows = fn () => $this->exportRows($dataset, $from, $to, $team);
        $name = "{$dataset}-{$from}-{$to}";

        if ($format === 'xlsx') {
            if (! XlsxWriter::available()) {
                return back()->withErrors(['format' => 'Ekspor Excel membutuhkan ekstensi PHP zip di server. Gunakan CSV.']);
            }

            return response()->download(XlsxWriter::write($rows(), self::EXPORTS[$dataset]), $name.'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend();
        }
        if ($format === 'print') {
            $all = iterator_to_array($rows(), false);

            return view('admin.internal-data.print', [
                'title' => self::EXPORTS[$dataset],
                'from' => $from,
                'to' => $to,
                'header' => array_shift($all) ?? [],
                'rows' => array_slice($all, 0, self::PRINT_LIMIT),
                'truncated' => max(0, count($all) - self::PRINT_LIMIT),
                'printedAt' => $today->format('d/m/Y H:i').' WIB',
            ]);
        }

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            foreach ($rows() as $row) {
                fputcsv($out, array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'".$v : $v, $row));
            }
            fclose($out);
        }, $name.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return \Generator<int, array<int, mixed>> baris pertama = header */
    private function exportRows(string $dataset, string $from, string $to, ?string $team): \Generator
    {
        [$fromUtc, $toUtc] = [CarbonImmutable::parse($from, ShiftService::TIMEZONE)->startOfDay()->utc(), CarbonImmutable::parse($to, ShiftService::TIMEZONE)->endOfDay()->utc()];
        switch ($dataset) {
            case 'work-orders':
            case 'team-history':
                yield ['kode', 'tim', 'jenis_tim', 'jenis_kerja', 'sumber', 'status', 'tanggal_kerja', 'selesai_wib', 'posko', 'penyulang', 'jumlah_laporan', 'laporan_terakhir_wib'];
                foreach (WorkOrder::query()->whereBetween('work_date', [$from, $to])
                    ->when($team, fn ($q) => $q->where('field_team_id', $team))
                    ->when($dataset === 'team-history', fn ($q) => $q->whereNotNull('field_team_id'))
                    ->with(['fieldTeam:id,code', 'posko:id,nama_posko', 'penyulang:id,nama_penyulang'])->withCount('reports')->withMax('reports', 'created_at')
                    ->orderBy($dataset === 'team-history' ? 'field_team_id' : 'work_date')->orderBy('code')->lazy(500) as $w) {
                    yield [$w->code, $w->fieldTeam?->code, $w->team_type, $w->work_type, $w->source, $w->status?->value ?? $w->status, $w->work_date?->toDateString(),
                        IncidentReport::wib($w->completed_at), $w->posko?->nama_posko, $w->penyulang?->nama_penyulang, $w->reports_count,
                        $w->reports_max_created_at ? IncidentReport::wib(CarbonImmutable::parse($w->reports_max_created_at)) : null];
                }
                break;
            case 'inspection-findings':
                yield ['kunjungan', 'kode_temuan', 'uraian', 'tim_tujuan', 'tiang_apkuk', 'kebutuhan', 'status_validasi', 'waktu_temuan_wib', 'wo_tindak_lanjut'];
                foreach (InspectionFinding::query()->whereBetween('occurred_at', [$fromUtc, $toUtc])->with(['inspection:id,code', 'followUpWorkOrder:id,code'])->orderBy('occurred_at')->orderBy('id')->lazy(500) as $f) {
                    yield [$f->inspection?->code, $f->finding_code, $f->description, $f->suggested_team_type, $f->apkuk_no_tiang, $f->apkuk_target_quantity, $f->validation_status, IncidentReport::wib($f->occurred_at), $f->followUpWorkOrder?->code];
                }
                break;
            case 'incidents':
                yield ['kode', 'status_validasi', 'status_pemulihan', 'waktu_kejadian_wib', 'waktu_pulih_wib', 'durasi_menit', 'posko', 'penyulang', 'section', 'no_tiang', 'penyebab', 'no_apkt', 'tautan_sps'];
                if (IncidentReportSchema::ready()) {
                    foreach (IncidentReport::query()->whereBetween('occurred_at', [$fromUtc, $toUtc])->with(['posko:id,nama_posko', 'penyulang:id,nama_penyulang'])->orderBy('occurred_at')->orderBy('id')->lazy(500) as $r) {
                        yield [$r->code, $r->validation_status, $r->recovery_status, IncidentReport::wib($r->occurred_at), IncidentReport::wib($r->recovered_at), $r->durationMinutes(), $r->posko?->nama_posko, $r->penyulang?->nama_penyulang, $r->section_name, $r->no_tiang, $r->cause_code, $r->apkt_number, $r->linked_gangguan_id];
                    }
                }
                break;
            case 'assets':
                yield ['jenis', 'kode/id', 'nama/label', 'status', 'dikelola_internal/asal', 'relasi'];
                foreach (Posko::query()->orderBy('kode_posko')->get() as $p) {
                    yield ['POSKO', $p->kode_posko, $p->nama_posko, $p->is_active ? 'AKTIF' : 'NONAKTIF', $this->flag($p), null];
                }
                foreach (Penyulang::query()->with('poskos:id,kode_posko')->orderBy('kode_penyulang')->get() as $p) {
                    yield ['PENYULANG', $p->kode_penyulang, $p->nama_penyulang, $p->is_active ? 'AKTIF' : 'NONAKTIF', $this->flag($p), $p->poskos->pluck('kode_posko')->implode(' ')];
                }
                if (DataIndependenceSchema::ready()) {
                    foreach (VegetationTree::query()->with('penyulang:id,kode_penyulang')->orderBy('id_pohon')->get() as $t) {
                        yield ['POHON', $t->id_pohon, $t->label, $t->is_active ? 'AKTIF' : 'NONAKTIF', $t->origin, $t->penyulang?->kode_penyulang];
                    }
                }
                if (InternalAssetSchema::ready()) {
                    foreach (NetworkAsset::query()->with('penyulang:id,kode_penyulang')->orderBy('asset_type')->orderBy('asset_code')->get() as $a) {
                        yield [$a->asset_type, $a->asset_code, $a->name, $a->is_active ? 'AKTIF' : 'NONAKTIF', $a->origin.($a->source_table ? ' '.$a->source_table.'#'.$a->source_ref : ''), $a->penyulang?->kode_penyulang];
                    }
                }
                break;
            case 'apkuk-needs':
                yield ['penyulang', 'no_tiang', 'jumlah', 'alasan', 'referensi', 'status', 'wo', 'realisasi', 'terpasang', 'sisa', 'menggantikan_sps', 'dicatat_wib'];
                if (InternalAssetSchema::ready()) {
                    foreach (ApkukInternalNeed::query()->whereBetween('created_at', [$fromUtc, $toUtc])->with(['penyulang:id,kode_penyulang', 'followUpWorkOrder:id,code,status', 'followUpWorkOrder.apkukTarget'])->orderBy('created_at')->get() as $n) {
                        $real = $n->realization();
                        yield [$n->penyulang?->kode_penyulang, $n->no_tiang, $n->quantity, $n->reason, $n->reference, $n->status, $n->followUpWorkOrder?->code, $real['state'], $real['installed'], $real['remaining'], collect($n->superseded_legacy ?? [])->pluck('source_id')->implode(' '), IncidentReport::wib($n->created_at)];
                    }
                }
                break;
            case 'vegetation':
                yield ['id_pohon', 'sumber', 'waktu_wib', 'tindakan', 'kondisi', 'jarak_mentah', 'satuan', 'status_keabsahan'];
                if (InspectionRowSchema::ready()) {
                    foreach (VegetationObservation::query()->whereBetween('observed_at', [$fromUtc, $toUtc])->with(['finding', 'report'])->orderBy('observed_at')->orderBy('id')->lazy(500) as $o) {
                        yield [$o->id_pohon, $o->source, IncidentReport::wib($o->observed_at), $o->action_type, $o->condition_note, $o->distance_raw, $o->distance_unit, $o->validationState()];
                    }
                }
                break;
        }
    }

    // ------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function aliasData(): array
    {
        return ReadOnlySnapshot::run(DB::connection(), function (): array {
            $simulated = ApkukDataQuality::simulatedMap();
            $rows = (new ApkukDataQuality)->classify(app(ApkukCandidateService::class)->evaluate(), SectionPoskoMap::load(), $simulated);
            $shift = app(ShiftService::class)->instanceAt(now());

            return [
                'simulation' => app(SectionMappingSimulation::class)->run($rows, $simulated, $shift['operational_date'], $shift['code']),
                'decisions' => DataIndependenceSchema::ready() ? SectionAliasDecision::query()->with('decidedBy:id,name')->orderByDesc('created_at')->limit(100)->get() : collect(),
                'latest' => SectionAliasDecisionService::latest(),
            ];
        });
    }

    /** C7 — kualitas data internal; berjalan tanpa scheduler SPS. @return array<string, mixed> */
    private function quality(): array
    {
        $count = fn (string $table, ?callable $where = null) => Schema::hasTable($table) ? ($where ? $where(DB::table($table)) : DB::table($table)->count()) : null;

        return [
            'sps_scheduler_enabled' => (bool) config('sps_sync.scheduler_enabled', false),
            'legacy' => [
                'Riwayat gangguan SPS' => $count('gangguans'),
                'Baris APKUK SPS' => $count('apkuks'),
                'Baris vegetasi SPS (mentah)' => $count('vegetasi_source_rows'),
            ],
            'internal' => [
                'Laporan gangguan internal' => $count('incident_reports'),
                'Temuan INSPEKSI' => $count('inspection_findings'),
                'Observasi vegetasi' => $count('vegetation_observations'),
                'Identitas pohon internal' => $count('vegetation_trees'),
                'Aset jaringan internal' => $count('network_assets'),
                'Kebutuhan APKUK internal terbuka' => $count('apkuk_internal_needs', fn ($q) => $q->where('status', 'TERBUKA')->count()),
            ],
            'unvalidated' => [
                'Gangguan internal menunggu/perlu koreksi' => $count('incident_reports', fn ($q) => $q->whereIn('validation_status', ['MENUNGGU', 'PERLU_KOREKSI'])->count()),
                'Temuan INSPEKSI menunggu/perlu koreksi' => $count('inspection_findings', fn ($q) => $q->whereIn('validation_status', [InspectionFinding::VALIDATION_MENUNGGU, InspectionFinding::VALIDATION_PERLU_KOREKSI])->count()),
            ],
            'incomplete' => [
                'Penyulang aktif tanpa relasi POSKO' => Penyulang::query()->where('is_active', true)->doesntHave('poskos')->count(),
                'POSKO aktif tanpa tim POSKO aktif' => Posko::query()->where('is_active', true)->whereNotIn('id', DB::table('field_teams')->where('role', 'POSKO')->where('is_active', true)->whereNotNull('posko_id')->select('posko_id'))->count(),
                'Gangguan internal tanpa tiang, keypoint, maupun koordinat' => $count('incident_reports', fn ($q) => $q->whereNull('no_tiang')->whereNull('keypoint_id')->whereNull('latitude')->count()),
                'Temuan INSPEKSI tanpa keypoint maupun koordinat' => $count('inspection_findings', fn ($q) => $q->whereNull('keypoint_id')->whereNull('latitude')->count()),
                'Identitas pohon tanpa penyulang atau koordinat' => $count('vegetation_trees', fn ($q) => $q->where(fn ($w) => $w->whereNull('penyulang_id')->orWhereNull('latitude'))->count()),
                'Aset jaringan internal tanpa koordinat' => $count('network_assets', fn ($q) => $q->where('is_active', true)->whereNull('latitude')->count()),
            ],
            'conflict' => [
                'Nomor APKT dipakai >1 laporan internal' => $count('incident_reports', fn ($q) => $q->whereNotNull('apkt_number')->groupBy('apkt_number')->havingRaw('count(*) > 1')->select('apkt_number')->get()->count()),
                'Laporan internal dengan APKT = riwayat SPS (belum ditautkan)' => $count('incident_reports', fn ($q) => $q->whereNull('linked_gangguan_id')->whereIn('apkt_number', DB::table('gangguans')->select('id_gangguan'))->count()),
            ],
            'unlinked' => [
                'Observasi vegetasi dengan ID POHON tanpa identitas internal maupun baris SPS' => Schema::hasTable('vegetation_observations') && Schema::hasTable('vegetation_trees')
                    ? DB::table('vegetation_observations')->whereNotIn('id_pohon', DB::table('vegetation_trees')->select('id_pohon'))->whereNotIn('id_pohon', DB::table('vegetasi_source_rows')->whereNotNull('id_pohon_raw')->select('id_pohon_raw'))->count()
                    : null,
            ],
            'mapping_pending' => collect((array) config('section_aliases.aliases', []))->where('status', 'USULAN')->count(),
        ];
    }

    /** @return array<string, mixed> */
    private function needData(): array
    {
        if (! InternalAssetSchema::ready()) {
            return ['assetReady' => false, 'rows' => null, 'pool' => null, 'penyulangOptions' => []];
        }

        return [
            'assetReady' => true,
            'rows' => ApkukInternalNeed::query()->with(['penyulang:id,nama_penyulang,kode_penyulang', 'followUpWorkOrder:id,code,status', 'followUpWorkOrder.apkukTarget'])->orderByDesc('created_at')->paginate(50)->withQueryString(),
            'pool' => ReadOnlySnapshot::run(DB::connection(), fn () => app(ApkukNeedPool::class)->evaluate()),
            'penyulangOptions' => Penyulang::query()->where('is_active', true)->orderBy('kode_penyulang')->pluck('nama_penyulang', 'id')->all(),
        ];
    }

    private function need(string $id): ApkukInternalNeed
    {
        abort_unless(InternalAssetSchema::ready() && preg_match('/^[0-9a-f-]{36}$/i', $id), 404);

        return ApkukInternalNeed::query()->findOrFail($id);
    }

    private function flag(Model $model): string
    {
        return Schema::hasColumn($model->getTable(), 'managed_internally') && $model->getAttribute('managed_internally') ? 'YA' : 'TIDAK (asal sinkronisasi)';
    }

    private function find(string $type, string $id): Model
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id), 404);

        return match ($type) {
            'posko' => Posko::query()->findOrFail($id),
            'penyulang' => Penyulang::query()->findOrFail($id),
            'pohon' => DataIndependenceSchema::ready() ? VegetationTree::query()->findOrFail($id) : abort(404),
            'aset' => InternalAssetSchema::ready() ? NetworkAsset::query()->findOrFail($id) : abort(404),
            default => abort(404),
        };
    }
}
