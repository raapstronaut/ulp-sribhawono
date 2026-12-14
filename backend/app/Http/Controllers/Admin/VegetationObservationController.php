<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\VegetationObservation;
use App\Support\InspectionRowSchema;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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

        return view('admin.vegetasi.observations', compact('idPohon', 'ready', 'observations', 'legacy'));
    }
}
