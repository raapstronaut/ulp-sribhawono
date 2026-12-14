<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\WorkOrder;
use App\Services\Inspection\InspectionCandidatePool;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;

/**
 * Kolam kandidat internal INSPEKSI (WP-05), baca saja: status setiap temuan dari validasi TL sampai
 * WO tindak lanjut selesai. Tidak membuat WO; penerbitan lewat generator (POSKO/ROW) atau manual.
 */
final class InspectionCandidatePoolController extends Controller
{
    public function index(Request $request, InspectionCandidatePool $pool): View
    {
        $team = in_array($request->query('team'), [WorkOrder::TEAM_POSKO, WorkOrder::TEAM_ROW, WorkOrder::TEAM_HARSUS], true)
            ? (string) $request->query('team') : null;
        $state = array_key_exists((string) $request->query('state'), InspectionCandidatePool::STATE_LABELS)
            ? (string) $request->query('state') : null;

        $items = $pool->all($team);
        $counts = InspectionCandidatePool::counts($items);
        $filtered = $state === null ? $items : $items->where('state', $state)->values();
        $page = max(1, (int) $request->query('page', 1));
        $paginator = new LengthAwarePaginator($filtered->forPage($page, 25)->values(), $filtered->count(), 25, $page, [
            'path' => $request->url(),
            'query' => $request->query(),
        ]);

        return view('admin.inspeksi.candidate-pool', [
            'items' => $paginator,
            'counts' => $counts,
            'team' => $team,
            'state' => $state,
        ]);
    }
}
