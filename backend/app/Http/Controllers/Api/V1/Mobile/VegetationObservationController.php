<?php

namespace App\Http\Controllers\Api\V1\Mobile;

use App\Http\Controllers\Controller;
use App\Models\VegetationObservation;
use App\Models\WorkOrder;
use App\Services\Inspection\InspectionService;
use App\Support\InspectionRowSchema;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * WP-05: riwayat observasi vegetasi internal per ID POHON untuk akun ROW dan INSPEKSI (baca saja).
 * Observasi baru hanya lewat laporan sah: laporan WO ROW dan temuan INSPEKSI.
 */
class VegetationObservationController extends Controller
{
    public function index(Request $request, string $idPohon): JsonResponse
    {
        abort_unless(in_array($request->user()->role, [WorkOrder::TEAM_ROW, InspectionService::TEAM_ROLE], true), 403, 'Hanya akun tim ROW atau INSPEKSI yang dapat melihat riwayat vegetasi.');
        $idPohon = trim($idPohon);
        abort_if($idPohon === '' || mb_strlen($idPohon) > 64, 404);

        $items = InspectionRowSchema::ready()
            ? VegetationObservation::query()->where('id_pohon', $idPohon)
                ->with(['workOrder:id,code', 'finding:id,finding_code,validation_status', 'report:id,verification_status,superseded_at,superseded_by_report_id'])
                ->orderByDesc('observed_at')->orderByDesc('created_at')->limit(50)->get()
            : collect();

        return response()->json([
            'data' => $items->map(fn (VegetationObservation $o) => [
                'id' => $o->getKey(),
                'id_pohon' => $o->id_pohon,
                'source' => $o->source,
                'observed_at' => $o->observed_at?->toIso8601String(),
                'action_type' => $o->action_type,
                'condition_note' => $o->condition_note,
                'distance_value' => $o->distance_value,
                'distance_unit' => $o->distance_unit,
                'work_order_code' => $o->workOrder?->code,
                'finding_code' => $o->finding?->finding_code,
                'finding_validation_status' => $o->finding?->validation_status,
                'validation_state' => $o->validationState(),
                'validation_label' => $o->validationLabel(),
            ])->all(),
            'meta' => [
                'server_time' => now()->toIso8601String(),
                'available' => InspectionRowSchema::ready(),
                'note' => 'Kondisi aktual tercatat, bukan penilaian risiko PLN.',
            ],
        ]);
    }
}
