<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Store;
use Carbon\Carbon;
use Illuminate\Support\Collection;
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

        $refundAgg = DB::table('order_refunds')
            ->where('tenant_id', $tenantId)
            ->where('status', 'completed')
            ->whereBetween('created_at', [$startDate, $endDate])
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->selectRaw('COUNT(*) as refund_count, COALESCE(SUM(total_refund_amount), 0) as total_refund_amount')
            ->first();

        $refundCount = (int) ($refundAgg->refund_count ?? 0);
        $totalRefundAmount = (float) ($refundAgg->total_refund_amount ?? 0);
        $netSales -= $totalRefundAmount;
        $totalCogs -= $this->getRestockedCost($tenantId, $storeId, $startDate, $endDate);
        $averageOrderValue = $totalOrdersCount > 0 ? round($netSales / $totalOrdersCount, 2) : 0;
        $grossProfit = $netSales - $totalCogs;
        $profitMargin = $netSales > 0 ? round(($grossProfit / $netSales) * 100, 1) : 0;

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
            $prevRefundAmount = (float) DB::table('order_refunds')
                ->where('tenant_id', $tenantId)
                ->where('status', 'completed')
                ->whereBetween('created_at', [$prevStartDate, $prevEndDate])
                ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
                ->sum('total_refund_amount');
            $prevNetSales -= $prevRefundAmount;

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
            $prevCogs -= $this->getRestockedCost($tenantId, $storeId, $prevStartDate, $prevEndDate);
            $prevGrossProfit = $prevNetSales - $prevCogs;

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

        $dailyRefunds = DB::table('order_refunds')
            ->where('tenant_id', $tenantId)
            ->where('status', 'completed')
            ->whereBetween('created_at', [$startDate, $endDate])
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->selectRaw('DATE(created_at) as day, COALESCE(SUM(total_refund_amount), 0) as refunds')
            ->groupByRaw('DATE(created_at)')
            ->get()
            ->keyBy('day');
        $dailyReturnedCogs = $this->restockedCostByDay($tenantId, $storeId, $startDate, $endDate);

        $grouped = [];
        $cursor = $startDate->copy()->startOfDay();
        $endDay = $endDate->copy()->startOfDay();

        while ($cursor->lte($endDay)) {
            $key = $cursor->format('Y-m-d');
            $sales = (float) ($dailyOrders[$key]->sales ?? 0) - (float) ($dailyRefunds[$key]->refunds ?? 0);
            $cogs = (float) ($dailyCogs[$key]->cogs ?? 0) - (float) ($dailyReturnedCogs[$key]->cogs ?? 0);

            $grouped[] = [
                'date' => $key,
                'label' => $cursor->translatedFormat('d M'),
                'sales' => $sales,
                'cogs' => $cogs,
                'profit' => $sales - $cogs,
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
            ->get();

        $refundItems = DB::table('order_refund_items')
            ->join('order_refunds', 'order_refund_items.order_refund_id', '=', 'order_refunds.id')
            ->join('order_items', 'order_refund_items.order_item_id', '=', 'order_items.id')
            ->where('order_refunds.tenant_id', $tenantId)
            ->where('order_refunds.status', 'completed')
            ->whereBetween('order_refunds.created_at', [$startDate, $endDate])
            ->when($storeId, fn ($q) => $q->where('order_refunds.store_id', $storeId))
            ->selectRaw('order_refund_items.product_id, SUM(order_refund_items.quantity) as refunded_qty, SUM(order_refund_items.refund_amount) as refund_amount, SUM(CASE WHEN order_refund_items.restock THEN order_refund_items.quantity * order_items.unit_cost ELSE 0 END) as returned_cogs')
            ->groupBy('order_refund_items.product_id')
            ->get()
            ->keyBy('product_id');

        return $items->map(function ($item) use ($refundItems) {
            $refund = $refundItems[$item->product_id] ?? null;
            $quantitySold = max(0, (float) $item->total_qty - (float) ($refund->refunded_qty ?? 0));
            $revenue = max(0, (float) $item->total_revenue - (float) ($refund->refund_amount ?? 0));
            $cost = max(0, (float) $item->total_cost - (float) ($refund->returned_cogs ?? 0));
            $profit = $revenue - $cost;

            return [
                'product_id' => $item->product_id,
                'name' => $item->product_name,
                'sku' => $item->product_sku,
                'quantity_sold' => $quantitySold,
                'revenue' => $revenue,
                'profit' => $profit,
                'margin' => $revenue > 0 ? round(($profit / $revenue) * 100, 1) : 0,
            ];
        })
            ->filter(fn ($item) => $item['quantity_sold'] > 0)
            ->sortByDesc('quantity_sold')
            ->take($limit)
            ->values()
            ->map(fn ($item, $index) => ['rank' => $index + 1] + $item)
            ->toArray();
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

        $refundsByStore = DB::table('order_refunds')
            ->where('tenant_id', $tenantId)
            ->where('status', 'completed')
            ->whereBetween('created_at', [$startDate, $endDate])
            ->selectRaw('store_id, COALESCE(SUM(total_refund_amount), 0) as total_refunds')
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

        $returnedCogsByStore = DB::table('order_refund_items')
            ->join('order_refunds', 'order_refund_items.order_refund_id', '=', 'order_refunds.id')
            ->join('order_items', 'order_refund_items.order_item_id', '=', 'order_items.id')
            ->where('order_refunds.tenant_id', $tenantId)
            ->where('order_refunds.status', 'completed')
            ->where('order_refund_items.restock', true)
            ->whereBetween('order_refunds.created_at', [$startDate, $endDate])
            ->selectRaw('order_refunds.store_id, COALESCE(SUM(order_refund_items.quantity * order_items.unit_cost), 0) as returned_cogs')
            ->groupBy('order_refunds.store_id')
            ->get()
            ->keyBy('store_id');

        $results = [];

        foreach ($stores as $store) {
            $totalSales = (float) ($salesByStore[$store->id]->total_sales ?? 0)
                - (float) ($refundsByStore[$store->id]->total_refunds ?? 0);
            $ordersCount = (int) ($salesByStore[$store->id]->orders_count ?? 0);
            $cogs = (float) ($cogsByStore[$store->id]->total_cogs ?? 0)
                - (float) ($returnedCogsByStore[$store->id]->returned_cogs ?? 0);

            $results[] = [
                'store_id' => $store->id,
                'name' => $store->name,
                'code' => $store->code,
                'sales' => $totalSales,
                'orders_count' => $ordersCount,
                'profit' => $totalSales - $cogs,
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

        $hourlyRefunds = DB::table('order_refunds')
            ->where('tenant_id', $tenantId)
            ->where('status', 'completed')
            ->whereBetween('created_at', [$startDate, $endDate])
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->selectRaw('CAST(EXTRACT(HOUR FROM created_at) AS INTEGER) as hour, COALESCE(SUM(total_refund_amount), 0) as refunds')
            ->groupByRaw('CAST(EXTRACT(HOUR FROM created_at) AS INTEGER)')
            ->get()
            ->keyBy('hour');

        $hours = [];
        for ($h = 0; $h < 24; $h++) {
            $hours[] = [
                'hour' => $h,
                'label' => sprintf('%02d:00', $h),
                'sales' => (float) ($hourlyRows[$h]->sales ?? 0) - (float) ($hourlyRefunds[$h]->refunds ?? 0),
                'orders' => (int) ($hourlyRows[$h]->orders ?? 0),
            ];
        }

        return $hours;
    }

    /**
     * Write sales report rows directly to the response stream.
     *
     * @param  resource  $output
     */
    public function writeSalesReportCsv(
        mixed $output,
        string $tenantId,
        ?string $storeId,
        Carbon $startDate,
        Carbon $endDate
    ): void {
        $query = Order::where('tenant_id', $tenantId)
            ->whereBetween('created_at', [$startDate, $endDate])
            ->with(['store:id,name,code', 'cashier:id,name', 'customer:id,name,phone'])
            ->withSum(['refunds' => fn ($query) => $query->where('status', 'completed')], 'total_refund_amount')
            ->orderByDesc('created_at');

        if ($storeId) {
            $query->where('store_id', $storeId);
        }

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
            'Total Refund (Rp)',
            'Net Setelah Refund (Rp)',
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
                number_format((float) ($order->refunds_sum_total_refund_amount ?? 0), 2, '.', ''),
                number_format((float) $order->total_amount - (float) ($order->refunds_sum_total_refund_amount ?? 0), 2, '.', ''),
                ucfirst($order->status),
            ]);
        }

    }

    private function getRestockedCost(
        string $tenantId,
        ?string $storeId,
        Carbon $startDate,
        Carbon $endDate
    ): float {
        return (float) (DB::table('order_refund_items')
            ->join('order_refunds', 'order_refund_items.order_refund_id', '=', 'order_refunds.id')
            ->join('order_items', 'order_refund_items.order_item_id', '=', 'order_items.id')
            ->where('order_refunds.tenant_id', $tenantId)
            ->where('order_refunds.status', 'completed')
            ->where('order_refund_items.restock', true)
            ->whereBetween('order_refunds.created_at', [$startDate, $endDate])
            ->when($storeId, fn ($q) => $q->where('order_refunds.store_id', $storeId))
            ->selectRaw('COALESCE(SUM(order_refund_items.quantity * order_items.unit_cost), 0) as returned_cogs')
            ->value('returned_cogs') ?? 0);
    }

    private function restockedCostByDay(
        string $tenantId,
        ?string $storeId,
        Carbon $startDate,
        Carbon $endDate
    ): Collection {
        return DB::table('order_refund_items')
            ->join('order_refunds', 'order_refund_items.order_refund_id', '=', 'order_refunds.id')
            ->join('order_items', 'order_refund_items.order_item_id', '=', 'order_items.id')
            ->where('order_refunds.tenant_id', $tenantId)
            ->where('order_refunds.status', 'completed')
            ->where('order_refund_items.restock', true)
            ->whereBetween('order_refunds.created_at', [$startDate, $endDate])
            ->when($storeId, fn ($q) => $q->where('order_refunds.store_id', $storeId))
            ->selectRaw('DATE(order_refunds.created_at) as day, COALESCE(SUM(order_refund_items.quantity * order_items.unit_cost), 0) as cogs')
            ->groupByRaw('DATE(order_refunds.created_at)')
            ->get()
            ->keyBy('day');
    }
}
