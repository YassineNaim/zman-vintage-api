<?php

namespace App\Http\Controllers;

use App\Models\Sale;
use Illuminate\Http\Request;

class SaleController extends Controller
{
    public function index(Request $request)
    {
        return Sale::with(['items.variant.product.images'])
            ->latest('sold_at')
            ->paginate(30);
    }
}
