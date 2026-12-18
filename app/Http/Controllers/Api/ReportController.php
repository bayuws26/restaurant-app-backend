<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportController extends Controller
{
    /**
     * Dashboard & Laporan Penjualan Lengkap (Khusus Manager)
     */
    public function dashboard(Request $request)
    {
        $request->validate([
            'period' => 'nullable|in:today,week,month,custom,all',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
        ]);

        $period = $request->input('period', 'month');
        [$startDate, $endDate] = $this->resolveDateRange($period, $request->start_date, $request->end_date);

        // 1. Ringkasan Pesanan berdasarkan rentang tanggal
        $paidOrdersQuery = Order::where('status', 'paid');
        $cancelledOrdersQuery = Order::where('status', 'cancelled');

        if ($startDate && $endDate) {
            $paidOrdersQuery->whereBetween('created_at', [$startDate, $endDate]);
            $cancelledOrdersQuery->whereBetween('created_at', [$startDate, $endDate]);
        }

        $totalRevenue = (float) $paidOrdersQuery->sum('total_amount');
        $totalPaidTransactions = $paidOrdersQuery->count();
        $totalCancelledTransactions = $cancelledOrdersQuery->count();

        // Pesanan yang sedang berjalan saat ini (real-time)
        $activeOrdersCount = Order::whereIn('status', ['ordered', 'prepared', 'already_paid'])->count();

        // 2. Rekap Metode Pembayaran (Cash vs Transfer) & Total Refund
        $paymentQuery = Payment::whereHas('order', function ($q) use ($startDate, $endDate) {
            $q->where('status', 'paid');
            if ($startDate && $endDate) {
                $q->whereBetween('created_at', [$startDate, $endDate]);
            }
        });

        $cashTotal = (float) (clone $paymentQuery)->where('payment_method', 'cash')->sum(DB::raw('amount_paid - change_amount - refunded_amount'));
        $transferTotal = (float) (clone $paymentQuery)->where('payment_method', 'transfer')->sum(DB::raw('amount_paid - refunded_amount'));
        $totalRefunded = (float) (clone $paymentQuery)->sum('refunded_amount');

        // 3. Menu Terlaris (Hanya item 'active' dari transaksi berstatus 'paid')
        $topMenusQuery = OrderItem::select(
                'menu_id',
                DB::raw('SUM(quantity) as total_qty'),
                DB::raw('SUM(subtotal) as total_sales')
            )
            ->where('status', 'active')
            ->whereHas('order', function ($q) use ($startDate, $endDate) {
                $q->where('status', 'paid');
                if ($startDate && $endDate) {
                    $q->whereBetween('created_at', [$startDate, $endDate]);
                }
            })
            ->with('menu:id,name,price,category_id', 'menu.category:id,name')
            ->groupBy('menu_id')
            ->orderByDesc('total_qty')
            ->take(5);

        $topMenus = $topMenusQuery->get();

        // 4. Tren Penjualan Harian dalam rentang terpilih
        $dailySalesQuery = Order::select(
                DB::raw('DATE(created_at) as date'),
                DB::raw('COUNT(id) as transactions'),
                DB::raw('SUM(total_amount) as revenue')
            )
            ->where('status', 'paid');

        if ($startDate && $endDate) {
            $dailySalesQuery->whereBetween('created_at', [$startDate, $endDate]);
        }

        $dailySales = $dailySalesQuery
            ->groupBy('date')
            ->orderBy('date', 'asc')
            ->take(14)
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => [
                'filter' => [
                    'period' => $period,
                    'start_date' => $startDate ? $startDate->toDateString() : null,
                    'end_date' => $endDate ? $endDate->toDateString() : null,
                ],
                'summary' => [
                    'total_revenue' => $totalRevenue,
                    'total_paid_transactions' => $totalPaidTransactions,
                    'active_orders_count' => $activeOrdersCount,
                    'total_cancelled_transactions' => $totalCancelledTransactions,
                    'cash_total' => $cashTotal,
                    'transfer_total' => $transferTotal,
                    'total_refunded' => $totalRefunded,
                ],
                'top_menus' => $topMenus,
                'daily_sales' => $dailySales,
            ],
        ]);
    }

    /**
     * Mengonversi filter periode menjadi pasangan Carbon start_date dan end_date
     */
    private function resolveDateRange(string $period, ?string $customStart, ?string $customEnd): array
    {
        return match ($period) {
            'today' => [now()->startOfDay(), now()->endOfDay()],
            'week' => [now()->startOfWeek(), now()->endOfWeek()],
            'month' => [now()->startOfMonth(), now()->endOfMonth()],
            'custom' => [
                $customStart ? Carbon::parse($customStart)->startOfDay() : now()->startOfMonth(),
                $customEnd ? Carbon::parse($customEnd)->endOfDay() : now()->endOfDay(),
            ],
            default => [null, null], // 'all'
        };
    }
}