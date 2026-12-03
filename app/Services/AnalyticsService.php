<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\OrderRefund;
use App\Models\Store;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class AnalyticsService
{
    /**
     * Resolve date range and preceding period for comparative analysis.
     *
     * @return array{start: Carbon, end: Carbon, prev_start: Carbon, prev_end: Carbon, period: string}
     */
    public function resolveDateRange(?string $period = '7_days', ?string $customStart = null, ?string $customEnd = null): array
    {
        $now = now();

        switch ($period) {
            case 'today':
                $start = $now->copy()->startOfDay();
                $end = $now->copy()->endOfDay();
                $prevStart = $start->copy()->subDay();
                $prevEnd = $end->copy()->subDay();
                break;

            case 'yesterday':
                $start = $now->copy()->subDay()->startOfDay();
                $end = $now->copy()->subDay()->endOfDay();
                $prevStart = $start->copy()->subDay();
                $prevEnd = $end->copy()->subDay();
                break;

            case 'this_month':
                $start = $now->copy()->startOfMonth();
                $end = $now->copy()->endOfDay();
                $prevStart = $now->copy()->subMonth()->startOfMonth();
                $prevEnd = $now->copy()->subMonth()->endOfMonth();
                break;

            case '30_days':
                $start = $now->copy()->subDays(29)->startOfDay();
                $end = $now->copy()->endOfDay();
                $prevStart = $start->copy()->subDays(30);
                $prevEnd = $start->copy()->subSecond();
                break;

            case 'custom':
                if ($customStart && $customEnd) {
                    $start = Carbon::parse($customStart)->startOfDay();
                    $end = Carbon::parse($customEnd)->endOfDay();
                    $daysDiff = max(1, $start->diffInDays($end) + 1);
                    $prevStart = $start->copy()->subDays($daysDiff);
                    $prevEnd = $start->copy()->subSecond();
                } else {
                    $start = $now->copy()->subDays(6)->startOfDay();
                    $end = $now->copy()->endOfDay();
                    $prevStart = $start->copy()->subDays(7);
                    $prevEnd = $start->copy()->subSecond();
                }
                break;

            case '7_days':
            default:
                $period = '7_days';
                $start = $now->copy()->subDays(6)->startOfDay();
                $end = $now->copy()->endOfDay();
                $prevStart = $start->copy()->subDays(7);
                $prevEnd = $start->copy()->subSecond();
                break;
        }

        return [
            'start' => $start,
            'end' => $end,
            'prev_start' => $prevStart,
            'prev_end' => $prevEnd,
            'period' => $period,
        ];
    }

    /**
     * Compute Executive Sales KPIs with growth rates.
     */
    public function getSummaryKpis(
        string $tenantId,
        ?string $storeId,
        Carbon $startDate,
        Carbon $endDate,
        ?Carbon $prevStartDate = null,
        ?Carbon $prevEndDate = null
    ): array {
        $currentAgg = DB::table('orders')
            ->where('tenant_id', $tenantId)
            ->whereBetween('created_at', [$startDate, $endDate])
            ->whereNotIn('status', ['cancelled', 'pending_payment', 'expired'])
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->selectRaw('COUNT(*) as total_orders, COALESCE(SUM(subtotal), 0) as gross_sales, COALESCE(SUM(discount_amount), 0) as total_discounts, COALESCE(SUM(total_amount), 0) as net_sales')
            ->first();

        $totalOrdersCount = (int) ($currentAgg->total_orders ?? 0);
        $grossSales = (float) ($currentAgg->gross_sales ?? 0);
        $totalDiscounts = (float) ($currentAgg->total_discounts ?? 0);
        $netSales = (float) ($currentAgg->net_sales ?? 0);
        $averageOrderValue = $totalOrdersCount > 0 ? round($netSales / $totalOrdersCount, 2) : 0;

        $totalCogs = 0.0;
        if ($totalOrdersCount > 0) {
            $totalCogs = (float) (DB::table('order_items')
                ->join('orders', 'order_items.order_id', '=', 'orders.id')
                ->where('orders.tenant_id', $tenantId)
                ->whereBetween('orders.created_at', [$startDate, $endDate])
                ->whereNotIn('orders.status', ['cancelled', 'pending_payment', 'expired'])
                ->when($storeId, fn ($q) => $q->where('orders.store_id', $storeId))
                ->selectRaw('COALESCE(SUM(order_items.quantity * order_items.unit_cost), 0) as total_cogs')
                ->value('total_cogs') ?? 0);
        }

        $grossProfit = max(0, $netSales - $totalCogs);
        $profitMargin = $netSales > 0 ? round(($grossProfit / $netSales) * 100, 1) : 0;

        $refundAgg = DB::table('order_refunds')
            ->where('tenant_id', $tenantId)
            ->whereBetween('created_at', [$startDate, $endDate])
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->selectRaw('COUNT(*) as refund_count, COALESCE(SUM(total_refund_amount), 0) as total_refund_amount')
            ->first();

        $refundCount = (int) ($refundAgg->refund_count ?? 0);
        $totalRefundAmount = (float) ($refundAgg->total_refund_amount ?? 0);

        $growth = [
            'net_sales' => 0,
            'orders' => 0,
            'profit' => 0,
        ];

        if ($prevStartDate && $prevEndDate) {
            $prevAgg = DB::table('orders')
                ->where('tenant_id', $tenantId)
                ->whereBetween('created_at', [$prevStartDate, $prevEndDate])
                ->whereNotIn('status', ['cancelled', 'pending_payment', 'expired'])
                ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
                ->selectRaw('COUNT(*) as total_orders, COALESCE(SUM(total_amount), 0) as net_sales')
                ->first();

            $prevNetSales = (float) ($prevAgg->net_sales ?? 0);
            $prevOrdersCount = (int) ($prevAgg->total_orders ?? 0);

            $prevCogs = 0.0;
            if ($prevOrdersCount > 0) {
                $prevCogs = (float) (DB::table('order_items')
                    ->join('orders', 'order_items.order_id', '=', 'orders.id')
                    ->where('orders.tenant_id', $tenantId)
                    ->whereBetween('orders.created_at', [$prevStartDate, $prevEndDate])
                    ->whereNotIn('orders.status', ['cancelled', 'pending_payment', 'expired'])
                    ->when($storeId, fn ($q) => $q->where('orders.store_id', $storeId))
                    ->selectRaw('COALESCE(SUM(order_items.quantity * order_items.unit_cost), 0) as total_cogs')
                    ->value('total_cogs') ?? 0);
            }
            $prevGrossProfit = max(0, $prevNetSales - $prevCogs);

            if ($prevNetSales > 0) {
                $growth['net_sales'] = round((($netSales - $prevNetSales) / $prevNetSales) * 100, 1);
            }
            if ($prevOrdersCount > 0) {
                $growth['orders'] = round((($totalOrdersCount - $prevOrdersCount) / $prevOrdersCount) * 100, 1);
            }
            if ($prevGrossProfit > 0) {
                $growth['profit'] = round((($grossProfit - $prevGrossProfit) / $prevGrossProfit) * 100, 1);
            }
        }

        return [
            'net_sales' => $netSales,
            'gross_sales' => $grossSales,
            'total_discounts' => $totalDiscounts,
            'total_cogs' => $totalCogs,
            'gross_profit' => $grossProfit,
            'profit_margin' => $profitMargin,
            'total_orders' => $totalOrdersCount,
            'aov' => $averageOrderValue,
            'refund_count' => $refundCount,
            'total_refund_amount' => $totalRefundAmount,
            'growth' => $growth,
        ];
    }

    /**
     * Get continuous time-series sales trend.
     */
    public function getSalesTrend(
        string $tenantId,
        ?string $storeId,
        Carbon $startDate,
        Carbon $endDate
    ): array {
        $dailyOrders = DB::table('orders')
            ->where('tenant_id', $tenantId)
            ->whereBetween('created_at', [$startDate, $endDate])
            ->whereNotIn('status', ['cancelled', 'pending_payment', 'expired'])
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->selectRaw('DATE(created_at) as day, COALESCE(SUM(total_amount), 0) as sales, COUNT(*) as orders')
            ->groupByRaw('DATE(created_at)')
            ->get()
            ->keyBy('day');

        $dailyCogs = DB::table('order_items')
            ->join('orders', 'order_items.order_id', '=', 'orders.id')
            ->where('orders.tenant_id', $tenantId)
            ->whereBetween('orders.created_at', [$startDate, $endDate])
            ->whereNotIn('orders.status', ['cancelled', 'pending_payment', 'expired'])
            ->when($storeId, fn ($q) => $q->where('orders.store_id', $storeId))
            ->selectRaw('DATE(orders.created_at) as day, COALESCE(SUM(order_items.quantity * order_items.unit_cost), 0) as cogs')
            ->groupByRaw('DATE(orders.created_at)')
            ->get()
            ->keyBy('day');

        $grouped = [];
        $cursor = $startDate->copy()->startOfDay();
        $endDay = $endDate->copy()->startOfDay();

        while ($cursor->lte($endDay)) {
            $key = $cursor->format('Y-m-d');
            $sales = (float) ($dailyOrders[$key]->sales ?? 0);
            $cogs = (float) ($dailyCogs[$key]->cogs ?? 0);

            $grouped[] = [
                'date' => $key,
                'label' => $cursor->translatedFormat('d M'),
                'sales' => $sales,
                'cogs' => $cogs,
                'profit' => max(0, $sales - $cogs),
                'orders' => (int) ($dailyOrders[$key]->orders ?? 0),
            ];
            $cursor->addDay();
        }

        return $grouped;
    }

    /**
     * Get Top Selling Products by units sold and revenue.
     */
    public function getTopProducts(
        string $tenantId,
        ?string $storeId,
        Carbon $startDate,
        Carbon $endDate,
        int $limit = 5
    ): array {
        $items = DB::table('order_items')
            ->join('orders', 'order_items.order_id', '=', 'orders.id')
            ->where('orders.tenant_id', $tenantId)
            ->whereBetween('orders.created_at', [$startDate, $endDate])
            ->whereNotIn('orders.status', ['cancelled', 'pending_payment', 'expired'])
            ->when($storeId, fn ($q) => $q->where('orders.store_id', $storeId))
            ->select(
                'order_items.product_id',
                'order_items.product_name',
                'order_items.product_sku',
                DB::raw('SUM(order_items.quantity) as total_qty'),
                DB::raw('SUM(order_items.subtotal) as total_revenue'),
                DB::raw('SUM(order_items.quantity * order_items.unit_cost) as total_cost')
            )
            ->groupBy('order_items.product_id', 'order_items.product_name', 'order_items.product_sku')
            ->orderByDesc('total_qty')
            ->limit($limit)
            ->get();

        return $items->map(function ($item, $index) {
            $revenue = (float) $item->total_revenue;
            $cost = (float) $item->total_cost;
            $profit = max(0, $revenue - $cost);

            return [
                'rank' => $index + 1,
                'product_id' => $item->product_id,
                'name' => $item->product_name,
                'sku' => $item->product_sku,
                'quantity_sold' => (float) $item->total_qty,
                'revenue' => $revenue,
                'profit' => $profit,
                'margin' => $revenue > 0 ? round(($profit / $revenue) * 100, 1) : 0,
            ];
        })->toArray();
    }

    /**
     * Get Payment Method Distribution.
     */
    public function getPaymentMethodBreakdown(
        string $tenantId,
        ?string $storeId,
        Carbon $startDate,
        Carbon $endDate
    ): array {
        $payments = DB::table('order_payments')
            ->join('orders', 'order_payments.order_id', '=', 'orders.id')
            ->where('orders.tenant_id', $tenantId)
            ->whereBetween('orders.created_at', [$startDate, $endDate])
            ->whereNotIn('orders.status', ['cancelled', 'pending_payment', 'expired'])
            ->when($storeId, fn ($q) => $q->where('orders.store_id', $storeId))
            ->select(
                'order_payments.payment_method',
                DB::raw('SUM(order_payments.amount) as total_amount'),
                DB::raw('COUNT(order_payments.id) as count')
            )
            ->groupBy('order_payments.payment_method')
            ->orderByDesc('total_amount')
            ->get();

        if ($payments->isEmpty()) {
            return [];
        }

        $grandTotal = (float) $payments->sum('total_amount');

        $methodLabels = [
            'cash' => 'Tunai (Cash)',
            'qris' => 'QRIS Dinamis / Statis',
            'debit' => 'Kartu Debit EDC',
            'credit' => 'Kartu Kredit',
            'transfer' => 'Bank Transfer',
            'split' => 'Split Payment',
        ];

        return $payments->map(function ($p) use ($grandTotal, $methodLabels) {
            $amount = (float) $p->total_amount;
            $percentage = $grandTotal > 0 ? round(($amount / $grandTotal) * 100, 1) : 0;

            return [
                'method' => $p->payment_method,
                'label' => $methodLabels[$p->payment_method] ?? ucfirst($p->payment_method),
                'amount' => $amount,
                'count' => (int) $p->count,
                'percentage' => $percentage,
            ];
        })->toArray();
    }

    /**
     * Get Multi-Branch / Store Performance Comparison.
     */
    public function getStoreComparison(
        string $tenantId,
        Carbon $startDate,
        Carbon $endDate
    ): array {
        $stores = Store::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->get(['id', 'name', 'code']);

        if ($stores->isEmpty()) {
            return [];
        }

        $salesByStore = DB::table('orders')
            ->where('tenant_id', $tenantId)
            ->whereBetween('created_at', [$startDate, $endDate])
            ->whereNotIn('status', ['cancelled', 'pending_payment', 'expired'])
            ->selectRaw('store_id, COALESCE(SUM(total_amount), 0) as total_sales, COUNT(*) as orders_count')
            ->groupBy('store_id')
            ->get()
            ->keyBy('store_id');

        $cogsByStore = DB::table('order_items')
            ->join('orders', 'order_items.order_id', '=', 'orders.id')
            ->where('orders.tenant_id', $tenantId)
            ->whereBetween('orders.created_at', [$startDate, $endDate])
            ->whereNotIn('orders.status', ['cancelled', 'pending_payment', 'expired'])
            ->selectRaw('orders.store_id, COALESCE(SUM(order_items.quantity * order_items.unit_cost), 0) as total_cogs')
            ->groupBy('orders.store_id')
            ->get()
            ->keyBy('store_id');

        $results = [];

        foreach ($stores as $store) {
            $totalSales = (float) ($salesByStore[$store->id]->total_sales ?? 0);
            $ordersCount = (int) ($salesByStore[$store->id]->orders_count ?? 0);
            $cogs = (float) ($cogsByStore[$store->id]->total_cogs ?? 0);

            $results[] = [
                'store_id' => $store->id,
                'name' => $store->name,
                'code' => $store->code,
                'sales' => $totalSales,
                'orders_count' => $ordersCount,
                'profit' => max(0, $totalSales - $cogs),
            ];
        }

        usort($results, fn ($a, $b) => $b['sales'] <=> $a['sales']);

        return $results;
    }

    /**
     * Hourly Sales Traffic Analysis (Peak Hours).
     */
    public function getHourlyDistribution(
        string $tenantId,
        ?string $storeId,
        Carbon $startDate,
        Carbon $endDate
    ): array {
        $hourlyRows = DB::table('orders')
            ->where('tenant_id', $tenantId)
            ->whereBetween('created_at', [$startDate, $endDate])
            ->whereNotIn('status', ['cancelled', 'pending_payment', 'expired'])
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->selectRaw('CAST(EXTRACT(HOUR FROM created_at) AS INTEGER) as hour, COALESCE(SUM(total_amount), 0) as sales, COUNT(*) as orders')
            ->groupByRaw('CAST(EXTRACT(HOUR FROM created_at) AS INTEGER)')
            ->get()
            ->keyBy('hour');

        $hours = [];
        for ($h = 0; $h < 24; $h++) {
            $hours[] = [
                'hour' => $h,
                'label' => sprintf('%02d:00', $h),
                'sales' => (float) ($hourlyRows[$h]->sales ?? 0),
                'orders' => (int) ($hourlyRows[$h]->orders ?? 0),
            ];
        }

        return $hours;
    }

    /**
     * Generate CSV content for sales report export.
     */
    public function generateSalesReportCsv(
        string $tenantId,
        ?string $storeId,
        Carbon $startDate,
        Carbon $endDate
    ): string {
        $query = Order::where('tenant_id', $tenantId)
            ->whereBetween('created_at', [$startDate, $endDate])
            ->with(['store:id,name,code', 'cashier:id,name', 'customer:id,name,phone'])
            ->orderByDesc('created_at');

        if ($storeId) {
            $query->where('store_id', $storeId);
        }

        $output = fopen('php://temp', 'r+');

        fputcsv($output, [
            'Nomor Faktur',
            'Waktu Transaksi',
            'Cabang Toko',
            'Kasir',
            'Pelanggan',
            'Metode Pembayaran',
            'Subtotal (Rp)',
            'Diskon (Rp)',
            'PPN (Rp)',
            'Total Tagihan (Rp)',
            'Status',
        ]);

        foreach ($query->lazy(500) as $order) {
            fputcsv($output, [
                $order->order_number,
                $order->created_at->format('Y-m-d H:i:s'),
                $order->store ? "{$order->store->name} ({$order->store->code})" : '-',
                $order->cashier ? $order->cashier->name : '-',
                $order->customer ? $order->customer->name : 'Walk-in Customer',
                ucfirst($order->payment_method),
                number_format((float) $order->subtotal, 2, '.', ''),
                number_format((float) $order->discount_amount, 2, '.', ''),
                number_format((float) $order->tax_amount, 2, '.', ''),
                number_format((float) $order->total_amount, 2, '.', ''),
                ucfirst($order->status),
            ]);
        }

        rewind($output);
        $csvContent = stream_get_contents($output);
        fclose($output);

        return $csvContent ?: '';
    }
}
