<?php

use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\SaleController;
use App\Http\Controllers\StockMovementController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login']);
Route::get('/setup-status', [AuthController::class, 'setupStatus']);
Route::post('/setup', [AuthController::class, 'setup']);

// Admin API is intentionally public at the owner's request.
Route::group([], function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/dashboard', [DashboardController::class, 'index']);
    Route::get('/analytics', [AnalyticsController::class, 'index']);
    Route::get('/expenses', [ExpenseController::class, 'index']);
    Route::post('/expenses', [ExpenseController::class, 'store']);
    Route::get('/products', [ProductController::class, 'index']);
    Route::get('/products/{product}', [ProductController::class, 'show']);
    Route::get('/stock/movements', [StockMovementController::class, 'index']);
    Route::get('/sales', [SaleController::class, 'index']);
    Route::get('/brands', fn () => DB::table('brands')->orderBy('name')->get(['id', 'name']));
    Route::get('/sizes', fn () => DB::table('sizes')->orderBy('name')->get(['id', 'name']));
    Route::get('/colors', fn () => DB::table('colors')->orderBy('name')->get(['id', 'name', 'hex']));
    Route::get('/categories', fn () => DB::table('categories')->leftJoin('products', 'products.category_id', '=', 'categories.id')->select('categories.id', 'categories.name', DB::raw('COUNT(products.id) as product_count'))->groupBy('categories.id', 'categories.name')->orderBy('categories.name')->get());
    Route::get('/suppliers', fn () => DB::table('suppliers')->orderBy('name')->get(['id', 'name', 'phone', 'email', 'address']));
    Route::get('/purchases', fn () => DB::table('purchases')->orderByDesc('purchased_at')->orderByDesc('id')->limit(50)->get(['id', 'reference', 'supplier_id', 'total_amount', 'status', 'purchased_at']));
    Route::get('/customers', fn () => DB::table('sales')->whereNotNull('customer_name')->select('customer_name', DB::raw('COUNT(*) as sale_count'))->groupBy('customer_name')->orderByDesc('sale_count')->get()->map(fn ($customer, $index) => ['id' => $index + 1, 'customer_name' => $customer->customer_name, 'sale_count' => $customer->sale_count]));
    Route::post('/products', [ProductController::class, 'store']);
    Route::put('/products/{product}', [ProductController::class, 'update']);
    Route::post('/products/{product}', [ProductController::class, 'update']);
    Route::delete('/products/{product}', [ProductController::class, 'destroy']);
    Route::post('/products/{product}/sell', [ProductController::class, 'sell']);
    Route::post('/stock/movements', [StockMovementController::class, 'store']);
});
