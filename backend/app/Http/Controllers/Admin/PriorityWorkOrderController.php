<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Ml\Priority\PriorityWorkOrderDashboardService;
use App\Services\Vegetation\ReadOnlySnapshot;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class PriorityWorkOrderController extends Controller
{
    public function index(Request $request, PriorityWorkOrderDashboardService $dashboard): View
    {
        abort_unless((bool) config('ml.web_admin.priority_preview', false), 404);
        abort_unless($request->user()?->canAccessAdmin(), 403);

        // Enforced read-only: PostgreSQL READ ONLY transaction (any write fails), always rolled back.
        $data = ReadOnlySnapshot::run(DB::connection(), fn () => $dashboard->page($request));

        return view('admin.priority-work-orders.index', $data);
    }
}
