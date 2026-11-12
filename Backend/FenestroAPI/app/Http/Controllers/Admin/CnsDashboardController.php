<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\CnsDashboard;
use Illuminate\Http\JsonResponse;

/** CNS Dashboard: red / orange counts and lists from Production Readiness, Receivables, Action Hub and Inventory (read-only). */
class CnsDashboardController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => CnsDashboard::build()]);
    }
}
