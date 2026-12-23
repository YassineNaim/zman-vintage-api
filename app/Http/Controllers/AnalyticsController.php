<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AnalyticsController extends Controller
{
    public function index(Request $request)
    {
        $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        $to = $request->filled('to')
            ? Carbon::parse($request->input('to'))->endOfDay()
            : now()->endOfDay();
        $from = $request->filled('from')
            ? Carbon::parse($request->input('from'))->startOfDay()
            : $to->copy()->subDays(29)->startOfDay();

        if ($from->greaterThan($to)) {
            abort(422, 'La date de début doit être antérieure à la date de fin.');
        }

        $days = (int) $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1;
        $previousTo = $from->copy()->subSecond();
        $previousFrom = $previousTo->copy()->subDays($days - 1)->startOfDay();

        $current = $this->summary($from, $to);
        $previous = $this->summary($previousFrom, $previousTo);

        return [
            'period' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'previous_from' => $previousFrom->toDateString(),
                'previous_to' => $previousTo->toDateString(),
                'days' => $days,
            ],
            'kpis' => [
                'revenue' => $current['revenue'],
                'orders' => $current['orders'],
                'units_sold' => $current['units_sold'],
                'average_order_value' => $current['average_order_value'],
                'purchase_costs' => $current['purchase_costs'],
                'gross_profit' => $current['gross_profit'],
                'gross_profit_complete' => $current['gross_profit_complete'],
                'gross_profit_missing_units' => $current['gross_profit_missing_units'],
                'expenses' => $current['expenses'],
                'net_profit' => $current['net_profit'],
                'net_profit_available' => $current['net_profit_available'],
                'net_profit_reason' => $current['net_profit_available'] ? 'Charges enregistrées dans ZMAN VINTAGE.' : 'Le coût historique est incomplet pour cette période.',
                'profit_margin' => $current['gross_profit'] === null || $current['revenue'] <= 0
                    ? null
                    : round(($current['gross_profit'] / $current['revenue']) * 100, 2),
            ],
            'comparison' => $this->comparison($current, $previous),
            'trends' => $this->trends($from, $to),
            'revenue_by_category' => $this->groupedRevenue($from, $to, 'categories.id', 'categories.name', 'catégorie'),
            'revenue_by_brand' => $this->groupedRevenue($from, $to, 'brands.id', 'brands.name', 'marque'),
            'revenue_by_product' => $this->groupedRevenue($from, $to, 'products.id', 'products.name', 'produit'),
            'revenue_by_payment_method' => $this->paymentMethods($from, $to),
            'sales_by_size' => $this->groupedUnits($from, $to, 'sizes.id', 'sizes.name'),
            'profitability_by_product' => $this->profitabilityByProduct($from, $to),
            'inventory' => $this->inventory($from, $to),
            'data_quality' => [
                'gross_profit' => $current['gross_profit_complete']
                    ? 'complete'
                    : ($current['gross_profit'] === null ? 'unavailable' : 'partial'),
                'gross_profit_note' => 'Les ventes historiques créées avant l’enregistrement du coût d’achat ne peuvent pas être recalculées.',
                'net_profit' => $current['net_profit_available'] ? 'available_with_recorded_expenses' : 'unavailable',
                'net_profit_note' => 'Le bénéfice net déduit uniquement les charges enregistrées; les coûts non saisis sont exclus.',
                'condition_analytics' => 'unavailable',
                'returns_analytics' => 'unavailable',
            ],
        ];
    }

    private function salesQuery(Carbon $from, Carbon $to)
    {
        return DB::table('sales')
            ->where('sales.status', 'CONFIRMED')
            ->whereNotNull('sales.sold_at')
            ->whereBetween('sales.sold_at', [$from, $to]);
    }

    private function summary(Carbon $from, Carbon $to): array
    {
        $sales = $this->salesQuery($from, $to);
        $revenue = (float) (clone $sales)->sum('total_amount');
        $orders = (int) (clone $sales)->count();
        $units = (int) DB::table('sale_items')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('sales.status', 'CONFIRMED')
            ->whereNotNull('sales.sold_at')
            ->whereBetween('sales.sold_at', [$from, $to])
            ->sum('sale_items.quantity');

        $profit = DB::table('sale_items')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('sales.status', 'CONFIRMED')
            ->whereNotNull('sales.sold_at')
            ->whereBetween('sales.sold_at', [$from, $to])
            ->selectRaw('SUM(CASE WHEN sale_items.cost_price IS NOT NULL THEN (sale_items.unit_price - sale_items.cost_price) * sale_items.quantity ELSE 0 END) AS gross_profit')
            ->selectRaw('SUM(CASE WHEN sale_items.cost_price IS NULL THEN sale_items.quantity ELSE 0 END) AS missing_units')
            ->first();
        $grossProfit = $profit && (int) $profit->missing_units === 0 && $units > 0
            ? (float) $profit->gross_profit
            : (($profit && (float) $profit->gross_profit !== 0.0) ? (float) $profit->gross_profit : null);

        $purchaseCosts = (float) DB::table('purchases')
            ->where('status', 'CONFIRMED')
            ->whereNotNull('purchased_at')
            ->whereBetween('purchased_at', [$from->toDateString(), $to->toDateString()])
            ->sum('total_amount');
        $expenses = (float) DB::table('expenses')
            ->whereBetween('expense_date', [$from->toDateString(), $to->toDateString()])
            ->sum('amount');
        $netProfit = $grossProfit !== null && $units > 0 && (int) ($profit->missing_units ?? 0) === 0
            ? round($grossProfit - $expenses, 2)
            : null;

        return [
            'revenue' => round($revenue, 2),
            'orders' => $orders,
            'units_sold' => $units,
            'average_order_value' => $orders ? round($revenue / $orders, 2) : 0,
            'purchase_costs' => round($purchaseCosts, 2),
            'gross_profit' => $grossProfit === null ? null : round($grossProfit, 2),
            'gross_profit_complete' => $units > 0 && (int) ($profit->missing_units ?? 0) === 0,
            'gross_profit_missing_units' => (int) ($profit->missing_units ?? 0),
            'expenses' => round($expenses, 2),
            'net_profit' => $netProfit,
            'net_profit_available' => $netProfit !== null,
        ];
    }

    private function comparison(array $current, array $previous): array
    {
        $metrics = ['revenue', 'orders', 'units_sold', 'average_order_value'];
        $result = [];
        foreach ($metrics as $metric) {
            $value = (float) $current[$metric];
            $old = (float) $previous[$metric];
            $result[$metric] = [
                'current' => $value,
                'previous' => $old,
                'change_percent' => $old == 0 ? ($value == 0 ? 0 : null) : round((($value - $old) / $old) * 100, 2),
            ];
        }
        return $result;
    }

    private function trends(Carbon $from, Carbon $to): array
    {
        $dailyRows = $this->salesQuery($from, $to)
            ->selectRaw('DATE(sold_at) AS bucket, SUM(total_amount) AS revenue, COUNT(*) AS orders')
            ->groupBy('bucket')->orderBy('bucket')->get();
        $daily = collect(CarbonPeriod::create($from->copy()->startOfDay(), '1 day', $to->copy()->startOfDay()))
            ->map(function ($date) use ($dailyRows) {
                $row = $dailyRows->firstWhere('bucket', $date->toDateString());
                return ['date' => $date->toDateString(), 'label' => $date->format('d M'), 'revenue' => (float) ($row->revenue ?? 0), 'orders' => (int) ($row->orders ?? 0)];
            })->values();

        $weeklyRows = $this->salesQuery($from, $to)
            ->selectRaw("YEARWEEK(sold_at, 3) AS bucket, MIN(DATE(sold_at)) AS week_start, SUM(total_amount) AS revenue, COUNT(*) AS orders")
            ->groupBy('bucket')->orderBy('week_start')->get();
        $monthlyRows = $this->salesQuery($from, $to)
            ->selectRaw("DATE_FORMAT(sold_at, '%Y-%m') AS bucket, SUM(total_amount) AS revenue, COUNT(*) AS orders")
            ->groupBy('bucket')->orderBy('bucket')->get();
        $yearlyRows = $this->salesQuery($from, $to)
            ->selectRaw("YEAR(sold_at) AS bucket, SUM(total_amount) AS revenue, COUNT(*) AS orders")
            ->groupBy('bucket')->orderBy('bucket')->get();
        $purchaseRows = DB::table('purchases')->where('status', 'CONFIRMED')->whereNotNull('purchased_at')
            ->whereBetween('purchased_at', [$from->toDateString(), $to->toDateString()])
            ->selectRaw("DATE_FORMAT(purchased_at, '%Y-%m') AS bucket, SUM(total_amount) AS costs")
            ->groupBy('bucket')->pluck('costs', 'bucket');
        $expenseRows = DB::table('expenses')->whereBetween('expense_date', [$from->toDateString(), $to->toDateString()])
            ->selectRaw("DATE_FORMAT(expense_date, '%Y-%m') AS bucket, SUM(amount) AS expenses")
            ->groupBy('bucket')->pluck('expenses', 'bucket');

        $monthlyBuckets = collect($monthlyRows->pluck('bucket'))->merge($purchaseRows->keys())->merge($expenseRows->keys())->unique()->sort()->values();
        $monthly = $monthlyBuckets->map(function ($period) use ($monthlyRows, $purchaseRows, $expenseRows) { $row = $monthlyRows->firstWhere('bucket', $period); return ['period' => $period, 'label' => Carbon::createFromFormat('Y-m', $period)->locale('fr')->isoFormat('MMM YY'), 'revenue' => (float) ($row->revenue ?? 0), 'purchase_costs' => (float) ($purchaseRows[$period] ?? 0), 'expenses' => (float) ($expenseRows[$period] ?? 0), 'orders' => (int) ($row->orders ?? 0)]; })->values();
        return [
            'daily' => $daily,
            'weekly' => $weeklyRows->map(fn ($row) => ['period' => (string) $row->bucket, 'label' => Carbon::parse($row->week_start)->format('d M'), 'revenue' => (float) $row->revenue, 'orders' => (int) $row->orders])->values(),
            'monthly' => $monthly,
            'yearly' => $yearlyRows->map(fn ($row) => ['period' => (string) $row->bucket, 'label' => (string) $row->bucket, 'revenue' => (float) $row->revenue, 'orders' => (int) $row->orders])->values(),
        ];
    }

    private function groupedRevenue(Carbon $from, Carbon $to, string $idColumn, string $nameColumn, string $type)
    {
        $query = DB::table('sale_items')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->join('product_variants', 'product_variants.id', '=', 'sale_items.product_variant_id')
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->leftJoin('categories', 'categories.id', '=', 'products.category_id')
            ->leftJoin('brands', 'brands.id', '=', 'products.brand_id')
            ->where('sales.status', 'CONFIRMED')->whereBetween('sales.sold_at', [$from, $to])
            ->selectRaw("{$idColumn} AS id, COALESCE({$nameColumn}, 'Sans {$type}') AS name, SUM(sale_items.total) AS revenue, SUM(sale_items.quantity) AS units")
            ->groupBy($idColumn, $nameColumn)->orderByDesc('revenue')->limit(10)->get();

        return $query->map(fn ($row) => ['id' => $row->id, 'name' => $row->name, 'revenue' => round((float) $row->revenue, 2), 'units' => (int) $row->units])->values();
    }

    private function groupedUnits(Carbon $from, Carbon $to, string $idColumn, string $nameColumn)
    {
        return DB::table('sale_items')->join('sales', 'sales.id', '=', 'sale_items.sale_id')->join('product_variants', 'product_variants.id', '=', 'sale_items.product_variant_id')->leftJoin('sizes', 'sizes.id', '=', 'product_variants.size_id')
            ->where('sales.status', 'CONFIRMED')->whereBetween('sales.sold_at', [$from, $to])->selectRaw("{$idColumn} AS id, COALESCE({$nameColumn}, 'Sans taille') AS name, SUM(sale_items.quantity) AS units")
            ->groupBy($idColumn, $nameColumn)->orderByDesc('units')->get()->map(fn ($row) => ['id' => $row->id, 'name' => $row->name, 'units' => (int) $row->units])->values();
    }

    private function paymentMethods(Carbon $from, Carbon $to)
    {
        return $this->salesQuery($from, $to)->selectRaw('payment_method AS name, SUM(total_amount) AS revenue, COUNT(*) AS orders')->groupBy('payment_method')->orderByDesc('revenue')->get()->map(fn ($row) => ['name' => $row->name, 'revenue' => round((float) $row->revenue, 2), 'orders' => (int) $row->orders])->values();
    }

    private function profitabilityByProduct(Carbon $from, Carbon $to)
    {
        return DB::table('sale_items')->join('sales', 'sales.id', '=', 'sale_items.sale_id')->join('product_variants', 'product_variants.id', '=', 'sale_items.product_variant_id')->join('products', 'products.id', '=', 'product_variants.product_id')
            ->where('sales.status', 'CONFIRMED')->whereBetween('sales.sold_at', [$from, $to])->whereNotNull('sale_items.cost_price')
            ->selectRaw('products.id, products.name, SUM(sale_items.total) AS revenue, SUM((sale_items.unit_price - sale_items.cost_price) * sale_items.quantity) AS gross_profit')
            ->groupBy('products.id', 'products.name')->orderByDesc('gross_profit')->limit(10)->get()->map(fn ($row) => ['id' => $row->id, 'name' => $row->name, 'revenue' => round((float) $row->revenue, 2), 'gross_profit' => round((float) $row->gross_profit, 2)])->values();
    }

    private function inventory(Carbon $from, Carbon $to): array
    {
        $products = DB::table('products')->leftJoin('product_variants', 'products.id', '=', 'product_variants.product_id')->leftJoin('brands', 'brands.id', '=', 'products.brand_id')
            ->whereNull('products.deleted_at')->selectRaw('products.id, products.name, brands.name AS brand, products.purchase_price, products.minimum_stock, COALESCE(SUM(product_variants.quantity), 0) AS stock, products.purchase_price * COALESCE(SUM(product_variants.quantity), 0) AS stock_value')
            ->groupBy('products.id', 'products.name', 'brands.name', 'products.purchase_price', 'products.minimum_stock')->get();
        $serialized = $products->map(fn ($row) => ['id' => $row->id, 'name' => $row->name, 'brand' => $row->brand, 'stock' => (int) $row->stock, 'minimum_stock' => (int) $row->minimum_stock, 'stock_value' => round((float) $row->stock_value, 2)])->values();
        $soldProductIds = DB::table('sale_items')->join('sales', 'sales.id', '=', 'sale_items.sale_id')->join('product_variants', 'product_variants.id', '=', 'sale_items.product_variant_id')->where('sales.status', 'CONFIRMED')->distinct()->pluck('product_variants.product_id');
        $unsold = $products->filter(fn ($row) => (int) $row->stock > 0 && !$soldProductIds->contains($row->id))->sum('stock_value');
        $periodSoldProductIds = DB::table('sale_items')->join('sales', 'sales.id', '=', 'sale_items.sale_id')->join('product_variants', 'product_variants.id', '=', 'sale_items.product_variant_id')->where('sales.status', 'CONFIRMED')->whereBetween('sales.sold_at', [$from, $to])->distinct()->pluck('product_variants.product_id');
        $slowMovingValue = $products->filter(fn ($row) => (int) $row->stock > 0 && !$periodSoldProductIds->contains($row->id))->sum('stock_value');
        return [
            'stock_quantity' => (int) $products->sum('stock'),
            'stock_value' => round((float) $products->sum('stock_value'), 2),
            'unsold_inventory_value' => round((float) $unsold, 2),
            'slow_moving_value' => round((float) $slowMovingValue, 2),
            'turnover' => null,
            'turnover_reason' => 'Le volume d’achat historique détaillé et les périodes de stock ne sont pas encore enregistrés.',
            'top_stock' => $serialized->sortByDesc('stock')->take(10)->values(),
            'low_stock' => $serialized->filter(fn ($row) => $row['stock'] <= $row['minimum_stock'])->sortBy('stock')->take(10)->values(),
            'products_without_sales' => $serialized->filter(fn ($row) => $row['stock'] > 0 && !$soldProductIds->contains($row['id']))->sortByDesc('stock_value')->take(10)->values(),
            'slow_moving' => $serialized->filter(fn ($row) => $row['stock'] > 0 && !$periodSoldProductIds->contains($row['id']))->sortByDesc('stock_value')->take(10)->values(),
        ];
    }
}
