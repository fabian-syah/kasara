<?php

namespace App\Http\Controllers;

use App\Services\TvDashboard\TvDashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TvDashboardController extends Controller
{
    public function __construct(
        private readonly TvDashboardService $service
    ) {
    }

    private function touchDeviceHeartbeat(Request $request): void
    {
        /** @var \App\Models\TvDevice|null $device */
        $device = $request->attributes->get('tv_device');
        if (!$device) {
            return;
        }
        $now = now()->utc();
        if (!$device->last_seen_at || $device->last_seen_at->utc()->lt($now->copy()->subSeconds(15))) {
            $wasOnline = $device->isOnline();
            $device->update([
                'online_since' => $wasOnline ? ($device->online_since ?? $now) : $now,
                'last_seen_at' => $now,
            ]);
        }
    }

    /**
     * GET /api/tv/dashboard?date=YYYY-MM-DD&period=today|current_month|previous_month
     * Returns main TV dashboard data using sales_omset (strictly reporting_date).
     */
    public function index(Request $request): JsonResponse
    {
        $this->touchDeviceHeartbeat($request);
        $period = (string) $request->query('period', 'today');
        if (!in_array($period, ['today', 'current_month', 'previous_month'], true)) {
            return response()->json(['message' => 'Parameter period harus today, current_month, atau previous_month.'], 422);
        }

        if ($period !== 'today') {
            return response()->json($this->service->getDashboardForMonthPeriod($period));
        }

        $date = $request->query('date');
        if ($date !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $date)) {
            return response()->json(['message' => 'Format date harus YYYY-MM-DD.'], 422);
        }

        return response()->json($this->service->getDailyDashboard($date ?: null));
    }

    /**
     * GET /api/tv/menu/{menu}?period=current|previous
     * Menus: monthly_omset, best_product, angkat_barang, branch_summary
     */
    public function menu(Request $request, string $menu): JsonResponse
    {
        $this->touchDeviceHeartbeat($request);
        $allowed = ['monthly_omset', 'best_product', 'angkat_barang', 'branch_summary'];
        if (!in_array($menu, $allowed, true)) {
            return response()->json(['message' => 'Menu TV tidak dikenal.'], 404);
        }

        $period = $request->query('period', 'current') === 'previous' ? 'previous' : 'current';

        return response()->json($this->service->getMonthlyMenu($menu, $period));
    }
}
