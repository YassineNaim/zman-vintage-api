<?php

namespace App\Http\Controllers;

use App\Models\{StockMovement, ProductVariant};
use App\Services\StockService;
use Illuminate\Http\Request;

class StockMovementController extends Controller
{
    public function index()
    {
        return StockMovement::with(['product', 'variant'])->latest()->paginate(30);
    }
    public function store(Request $r, StockService $stocks)
    {
        $data = $r->validate([
            'product_variant_id' => 'required|exists:product_variants,id',
            'type' => 'required|in:IN,OUT,ADJUSTMENT',
            'quantity' => ['required', 'integer', $r->input('type') === 'ADJUSTMENT' ? 'min:0' : 'min:1'],
            'reason' => 'required|string|max:255',
            'notes' => 'nullable|string|max:2000',
        ]);
        $variant = ProductVariant::findOrFail($data['product_variant_id']);
        $movement = $data['type'] === 'ADJUSTMENT'
            ? $stocks->adjust($variant, $data['quantity'], $data['reason'], $data['notes'] ?? null)
            : $stocks->move($variant, $data['type'], $data['quantity'], $data['reason'], $data['notes'] ?? null);
        return response()->json($movement, 201);
    }
}
