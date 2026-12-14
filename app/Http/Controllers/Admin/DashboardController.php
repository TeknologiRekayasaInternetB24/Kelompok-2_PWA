<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Support\CacheKeys;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(): View
    {
        $nowJakarta = now('Asia/Jakarta');
        $todayWib = $nowJakarta->toDateString();

        $cachedSummary = Cache::get(CacheKeys::ADMIN_DASHBOARD_SUMMARY);
        if (is_array($cachedSummary) && ($cachedSummary['date'] ?? null) !== $todayWib) {
            Cache::forget(CacheKeys::ADMIN_DASHBOARD_SUMMARY);
        }

        /** @var array{date: string, ordersTodayCount: int, revenueToday: int, revenueMonth: int} $summary */
        $summary = Cache::remember(
            CacheKeys::ADMIN_DASHBOARD_SUMMARY,
            CacheKeys::TTL_ADMIN_DASHBOARD_SUMMARY,
            static function () use ($nowJakarta, $todayWib): array {
                $todayStartUtc = $nowJakarta->copy()->startOfDay()->utc();
                $todayEndUtc = $nowJakarta->copy()->endOfDay()->utc();
                $monthStartUtc = $nowJakarta->copy()->startOfMonth()->utc();
                $monthEndUtc = $nowJakarta->copy()->endOfMonth()->utc();

                $ordersTodayCount = Order::whereBetween('created_at', [$todayStartUtc, $todayEndUtc])->count();

                // Pendapatan = pesanan lunas menurut waktu lunas, sama dengan laporan.
                $revenueToday = (int) Order::where('payment_status', Order::PAYMENT_PAID)
                    ->whereRaw('COALESCE(paid_at, created_at) BETWEEN ? AND ?', [$todayStartUtc, $todayEndUtc])
                    ->sum('total_amount');

                $revenueMonth = (int) Order::where('payment_status', Order::PAYMENT_PAID)
                    ->whereRaw('COALESCE(paid_at, created_at) BETWEEN ? AND ?', [$monthStartUtc, $monthEndUtc])
                    ->sum('total_amount');

                return [
                    'date' => $todayWib,
                    'ordersTodayCount' => $ordersTodayCount,
                    'revenueToday' => $revenueToday,
                    'revenueMonth' => $revenueMonth,
                ];
            },
        );

        $rawCounts = Order::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $statusCounts = collect(Order::statusLabels())->map(fn (string $label, string $key): array => [
            'key' => $key,
            'label' => $label,
            'count' => (int) ($rawCounts[$key] ?? 0),
        ]);

        $latestOrders = Order::with('user')
            ->withCount('items')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        return view('admin.dashboard', [
            'ordersTodayCount' => $summary['ordersTodayCount'],
            'revenueToday' => $summary['revenueToday'],
            'revenueMonth' => $summary['revenueMonth'],
            'statusCounts' => $statusCounts,
            'latestOrders' => $latestOrders,
        ]);
    }
}
