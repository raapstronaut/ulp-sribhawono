<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\VegetationObservation;
use App\Models\VegetationTree;
use App\Services\Audit\AuditLogger;
use App\Services\ShiftService;
use App\Services\Vegetation\VegetationObservationService;
use App\Support\DataIndependenceSchema;
use App\Support\InspectionRowSchema;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Riwayat observasi vegetasi internal per ID POHON (WP-05), baca saja. Data SPS mentah ditampilkan
 * terpisah sebagai referensi legacy tanpa tafsir satuan/risiko.
 */
final class VegetationObservationController extends Controller
{
    public function index(Request $request): View
    {
        $idPohon = trim((string) $request->query('id_pohon', ''));
        $ready = InspectionRowSchema::ready();
        $observations = $ready
            ? VegetationObservation::query()
                ->when($idPohon !== '', fn ($q) => $q->where('id_pohon', $idPohon))
                ->with(['workOrder:id,code,status,work_type', 'finding:id,finding_code,validation_status,inspection_id', 'fieldTeam:id,code', 'recordedBy:id,name', 'report:id,verification_status,superseded_at,superseded_by_report_id'])
                ->orderByDesc('observed_at')->orderByDesc('created_at')
                ->paginate(30)->withQueryString()
            : null;
        $legacy = $idPohon !== ''
            ? DB::table('vegetasi_source_rows')->where('id_pohon_raw', $idPohon)->orderBy('id')->limit(5)->get()
            : collect();

        $knownTree = $idPohon !== '' && self::treeKnown($idPohon);

        return view('admin.vegetasi.observations', compact('idPohon', 'ready', 'observations', 'legacy', 'knownTree'));
    }

    /**
     * Observasi kondisi oleh TL Teknik (append-only). Hanya untuk ID POHON yang dikenal (identitas
     * internal TL atau staging SPS). Nilai jarak disimpan mentah + satuan; tidak ada ambang jarak aman,
     * DT8, atau klasifikasi risiko. Tidak membuat WO.
     */
    public function store(Request $request, VegetationObservationService $service, AuditLogger $audit): RedirectResponse
    {
        VegetationObservationService::assertAvailable();
        $data = $request->validate([
            'id_pohon' => ['required', 'string', 'max:'.VegetationObservationService::ID_POHON_MAX_LENGTH],
            'observed_at' => ['required', 'date_format:Y-m-d\TH:i'],
            'condition_note' => ['required', 'string', 'min:5', 'max:2000'],
            'distance_value' => ['nullable', 'string', 'max:32'],
            'distance_unit' => ['nullable', 'string', 'max:4'],
        ]);
        $fields = VegetationObservationService::normalize($data, 'observation');
        $idPohon = (string) $fields['id_pohon'];
        if (! self::treeKnown($idPohon)) {
            throw ValidationException::withMessages(['id_pohon' => 'ID POHON tidak dikenal. Catat identitas pohon di Data Internal terlebih dahulu.']);
        }
        $observedAt = CarbonImmutable::createFromFormat('Y-m-d\TH:i', $data['observed_at'], ShiftService::TIMEZONE);
        if ($observedAt->isAfter(CarbonImmutable::now()->addMinutes(5))) {
            throw ValidationException::withMessages(['observed_at' => 'Waktu observasi tidak boleh di masa depan.']);
        }
        $observation = DB::transaction(function () use ($service, $audit, $fields, $observedAt, $request): VegetationObservation {
            $o = $service->record($fields, ['source' => VegetationObservation::SOURCE_TL, 'recorded_by_user_id' => $request->user()->getKey()], $observedAt->utc());
            $audit->record('vegetation_observation', $o->getKey(), 'Pohon '.$o->id_pohon, AuditLog::ACTION_CREATED, null,
                $o->only(['id_pohon', 'source', 'condition_note', 'distance_raw', 'distance_unit']), $request->user(), 'Observasi kondisi oleh TL Teknik');

            return $o;
        });

        return redirect()->route('admin.vegetation-observations.index', ['id_pohon' => $observation->id_pohon])
            ->with('flash', 'Observasi kondisi pohon '.$observation->id_pohon.' tercatat (append-only).');
    }

    private static function treeKnown(string $idPohon): bool
    {
        return (DataIndependenceSchema::ready() && VegetationTree::query()->where('id_pohon', $idPohon)->where('is_active', true)->exists())
            || DB::table('vegetasi_source_rows')->where(DB::raw('trim(id_pohon_raw)'), $idPohon)->exists();
    }
}
