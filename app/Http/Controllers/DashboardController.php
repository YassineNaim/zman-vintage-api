<?php

namespace App\Http\Controllers;

use App\Models\{Product, Sale, StockMovement};
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function index()
    {
        $now = now();
        $start = $now->copy()->subMonths(5)->startOfMonth();
        $sales = DB::table('sales')->selectRaw("DATE_FORMAT(sold_at, '%Y-%m') as period, SUM(total_amount) as total")
            ->where('status', 'CONFIRMED')->where('sold_at', '>=', $start)->groupBy('period')->pluck('total', 'period');
        $purchases = DB::table('purchases')->selectRaw("DATE_FORMAT(purchased_at, '%Y-%m') as period, SUM(total_amount) as total")
            ->where('status', 'CONFIRMED')->where('purchased_at', '>=', $start)->groupBy('period')->pluck('total', 'period');
        $months = [];
        for ($date = $start->copy(); $date <= $now->copy()->startOfMonth(); $date->addMonth()) {
            $period = $date->format('Y-m');
            $months[] = ['month' => $date->locale('fr')->isoFormat('MMM'), 'revenue' => (float) ($sales[$period] ?? 0), 'purchase' => (float) ($purchases[$period] ?? 0)];
        }
        $grossProfit = (float) DB::table('sale_items')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->join('product_variants', 'product_variants.id', '=', 'sale_items.product_variant_id')
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->where('sales.status', 'CONFIRMED')
            ->selectRaw('COALESCE(SUM((sale_items.unit_price - COALESCE(sale_items.cost_price, products.purchase_price)) * sale_items.quantity), 0) AS gross_profit')
            ->value('gross_profit');

        return [
            'products_count' => Product::count(),
            'stock_quantity' => DB::table('product_variants')
                ->join('products', 'products.id', '=', 'product_variants.product_id')
                ->whereNull('products.deleted_at')
                ->sum('product_variants.quantity'),
            'stock_value' => (float) DB::table('products')
                ->leftJoin('product_variants', 'products.id', '=', 'product_variants.product_id')
                ->whereNull('products.deleted_at')
                ->sum(DB::raw('products.purchase_price * COALESCE(product_variants.quantity, 0)')),
            'low_stock' => Product::whereHas('variants', fn ($q) => $q->whereColumn('quantity', '<=', 'products.minimum_stock'))->count(),
            'out_of_stock' => Product::whereDoesntHave('variants', fn ($q) => $q->where('quantity', '>', 0))->count(),
            'monthly_sales' => $months,
            'movements' => StockMovement::with('product')->latest()->limit(8)->get(),
            'sales_total' => (float) Sale::where('status', 'CONFIRMED')->sum('total_amount'),
            'gross_profit' => $grossProfit,
            'sales_count' => Sale::where('status', 'CONFIRMED')->count(),
            'month_revenue' => (float) Sale::where('status', 'CONFIRMED')->whereBetween('sold_at', [$now->copy()->startOfMonth(), $now])->sum('total_amount'),
            'month_sales_count' => Sale::where('status', 'CONFIRMED')->whereBetween('sold_at', [$now->copy()->startOfMonth(), $now])->count(),
            'average_sale' => (float) Sale::where('status', 'CONFIRMED')->whereBetween('sold_at', [$now->copy()->startOfMonth(), $now])->avg('total_amount'),
            'recent_sales' => Sale::where('status', 'CONFIRMED')->latest('sold_at')->limit(5)->get(['id', 'reference', 'customer_name', 'total_amount', 'sold_at']),
            'best_sellers' => DB::table('sale_items')
                ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                ->join('product_variants', 'product_variants.id', '=', 'sale_items.product_variant_id')
                ->join('products', 'products.id', '=', 'product_variants.product_id')
                ->leftJoin('brands', 'brands.id', '=', 'products.brand_id')
                ->where('sales.status', 'CONFIRMED')
                ->select('products.id', 'products.name', 'brands.name as brand_name', DB::raw('SUM(sale_items.quantity) as units_sold'))
                ->groupBy('products.id', 'products.name', 'brands.name')
                ->orderByDesc('units_sold')->limit(5)->get()->map(fn ($product) => [
                    'id' => $product->id,
                    'name' => $product->name,
                    'brand' => $product->brand_name ? ['name' => $product->brand_name] : null,
                    'units_sold' => (int) $product->units_sold,
                ]),
        ];
    }
}
