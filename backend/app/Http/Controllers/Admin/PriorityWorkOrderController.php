<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Ml\Priority\PriorityWorkOrderDashboardService;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class PriorityWorkOrderController extends Controller
{
    public function index(Request $request, PriorityWorkOrderDashboardService $dashboard): View
    {
        abort_unless((bool) config('ml.web_admin.priority_preview', false), 404);
        abort_unless($request->user()?->canAccessAdmin(), 403);

        return view('admin.priority-work-orders.index', $dashboard->page($request));
    }
}
