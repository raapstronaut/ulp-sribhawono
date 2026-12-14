<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\WorkOrder;
use App\Models\WorkOrderReport;
use App\Services\Work\WorkOrderManagementService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * WP-04: aksi TL Teknik (Admin Web) pada detail WO — ganti target sebelum dikerjakan, buka kembali
 * WO selesai, dan koreksi laporan sebagai versi baru. Seluruh aturan ada di WorkOrderManagementService.
 */
class WorkOrderManagementController extends Controller
{
    public function replaceTarget(Request $request, WorkOrder $workOrder, WorkOrderManagementService $service): RedirectResponse
    {
        $data = $request->validate([
            'apkuk_id' => ['nullable', 'integer', 'min:1'],
            'keypoint_id' => ['nullable', 'integer', 'min:1'],
            'vegetation_id' => ['nullable', 'integer', 'min:1'],
            'vegetation_id_pohon' => ['nullable', 'string', 'max:64'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        $wo = $service->replaceTarget($workOrder, $request->user(), $data, $data['reason']);

        return redirect()->route('admin.work-orders.show', $wo)->with('flash', "Target WO {$wo->code} diganti (revisi target {$wo->currentTargetRevision()}). WO dipindah ke urutan prioritas terakhir; kuota rutin tidak bertambah.");
    }

    public function reopen(Request $request, WorkOrder $workOrder, WorkOrderManagementService $service): RedirectResponse
    {
        $data = $request->validate([
            'work_date' => ['required', 'date_format:Y-m-d'],
            'shift_code' => ['nullable', 'string', 'size:1'],
            'due_date' => ['nullable', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        $wo = $service->reopen($workOrder, $request->user(), $data, $data['reason']);

        return redirect()->route('admin.work-orders.show', $wo)->with('flash', "WO {$wo->code} dibuka kembali (siklus kerja {$wo->currentWorkCycle()}) di luar kuota generator. Riwayat penyelesaian sebelumnya tetap tersimpan.");
    }

    public function correctReport(Request $request, WorkOrder $workOrder, WorkOrderReport $report, WorkOrderManagementService $service): RedirectResponse
    {
        abort_unless($report->work_order_id === $workOrder->getKey(), 404);
        $data = $request->validate([
            'installed_quantity' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        $version = $service->correctReport($workOrder, $report, $request->user(), $data, $data['reason']);

        return redirect()->route('admin.work-orders.show', $workOrder)->with('flash', "Laporan dikoreksi sebagai versi {$version->report_revision}. Versi sebelumnya dan fotonya tetap tersimpan.");
    }
}
