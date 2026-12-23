<?php

namespace App\Http\Controllers;

use App\Models\{Product, Sale, SaleItem};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use App\Services\StockService;

class ProductController extends Controller
{
    public function index(Request $request)
    {
        $query = Product::with(['variants', 'brand', 'category', 'images']);

        if ($request->filled('search')) {
            $search = $request->string('search');
            $query->where(function ($builder) use ($search) {
                $builder->where('name', 'like', "%{$search}%")
                    ->orWhere('sku', 'like', "%{$search}%");
            });
        }

        return $query->latest()->paginate(20);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'purchase_price' => ['required', 'numeric', 'min:0'],
            'selling_price' => ['required', 'numeric', 'min:0'],
            'minimum_stock' => ['nullable', 'integer', 'min:0'],
            'brand_id' => ['nullable', 'exists:brands,id'],
            'category_id' => ['nullable', 'exists:categories,id'],
            'description' => ['nullable', 'string'],
            'image' => ['nullable', 'image', 'max:5120'],
            'images' => ['nullable', 'array'],
            'images.*' => ['image', 'max:5120'],
            'variants' => ['nullable', 'array'],
            'variants.*.sku' => ['required', 'string', 'max:120', 'distinct'],
            'variants.*.size_id' => ['nullable', 'exists:sizes,id'],
            'variants.*.color_id' => ['nullable', 'exists:colors,id'],
            'variants.*.quantity' => ['nullable', 'integer', 'min:1'],
        ]);

        if ($request->hasFile('image')) {
            $data['image_path'] = $request->file('image')->store('products', 'public');
        }

        $data['sku'] = 'AT-' . strtoupper(Str::random(7));
        $variants = $data['variants'] ?? [];
        $images = $request->file('images', []);
        unset($data['variants'], $data['image'], $data['images']);

        $product = DB::transaction(function () use ($data, $variants, $images) {
            $product = Product::create($data);
            foreach ($variants as $variant) {
                $product->variants()->create($variant);
            }
            foreach ($images as $index => $image) {
                $product->images()->create([
                    'path' => $image->store('products', 'public'),
                    'sort_order' => $index,
                ]);
            }
            return $product;
        });

        return response()->json($product->load(['variants', 'brand', 'category', 'images']), 201);
    }

    public function show(Product $product)
    {
        return $product->load(['variants', 'brand', 'category', 'images']);
    }

    public function update(Request $request, Product $product)
    {
        // Some local PHP setups do not populate PUT JSON in Request::all().
        $payload = $request->all();
        if (!$payload && $request->getContent()) {
            $payload = json_decode($request->getContent(), true) ?: [];
        }

        $data = validator($payload, [
            'name' => ['required', 'string', 'max:120'],
            'purchase_price' => ['required', 'numeric', 'min:0'],
            'selling_price' => ['required', 'numeric', 'min:0'],
            'minimum_stock' => ['nullable', 'integer', 'min:0'],
            'brand_id' => ['nullable', 'exists:brands,id'],
            'category_id' => ['nullable', 'exists:categories,id'],
            'description' => ['nullable', 'string'],
            'images' => ['nullable', 'array'],
            'images.*' => ['image', 'max:5120'],
            'variants' => ['nullable', 'array'],
            'variants.*.id' => ['nullable', 'integer', 'exists:product_variants,id'],
            'variants.*.sku' => ['required', 'string', 'max:120', 'distinct'],
            'variants.*.size_id' => ['nullable', 'exists:sizes,id'],
            'variants.*.color_id' => ['nullable', 'exists:colors,id'],
            'variants.*.quantity' => ['nullable', 'integer', 'min:0'],
        ])->validate();

        $variants = $data['variants'] ?? null;
        $images = $request->file('images', []);
        unset($data['variants'], $data['images']);

        DB::transaction(function () use ($product, $data, $variants, $images) {
            $product->update($data);

            if ($variants !== null) {
                $keptIds = [];
                foreach ($variants as $variant) {
                    $variantId = $variant['id'] ?? null;
                    unset($variant['id']);

                    if ($variantId) {
                        $existing = $product->variants()->whereKey($variantId)->firstOrFail();
                        $existing->update($variant);
                        $keptIds[] = $existing->id;
                    } else {
                        $created = $product->variants()->create($variant);
                        $keptIds[] = $created->id;
                    }
                }

                $product->variants()->whereNotIn('id', $keptIds)->delete();
            }

            if (count($images)) {
                $nextSortOrder = ((int) $product->images()->max('sort_order')) + 1;
                foreach ($images as $index => $image) {
                    $product->images()->create([
                        'path' => $image->store('products', 'public'),
                        'sort_order' => $nextSortOrder + $index,
                    ]);
                }
            }
        });

        return $product->fresh()->load(['variants', 'brand', 'category', 'images']);
    }

    public function destroy(Product $product)
    {
        $product->delete();

        return response()->noContent();
    }

    public function sell(Request $request, Product $product, StockService $stocks)
    {
        $data = $request->validate([
            'product_variant_id' => ['required', 'integer'],
            'quantity' => ['required', 'integer', 'min:1'],
            'payment_method' => ['required', 'in:CASH,TRANSFER,COD'],
            'customer_name' => ['nullable', 'string', 'max:120'],
        ]);

        $variant = $product->variants()->findOrFail($data['product_variant_id']);
        $unitPrice = (float) $product->selling_price;

        $result = DB::transaction(function () use ($product, $variant, $data, $stocks, $unitPrice) {
            $movement = $stocks->move($variant, 'OUT', $data['quantity'], 'Vente', $data['customer_name'] ?? null);
            $sale = Sale::create([
                'reference' => 'VNT-' . strtoupper(Str::random(8)),
                'customer_name' => $data['customer_name'] ?? null,
                'total_amount' => $unitPrice * $data['quantity'],
                'payment_method' => $data['payment_method'],
                'status' => 'CONFIRMED',
                'sold_at' => now(),
            ]);
            $sale->items()->create([
                'product_variant_id' => $variant->id,
                'quantity' => $data['quantity'],
                'unit_price' => $unitPrice,
                'cost_price' => (float) $product->purchase_price,
                'total' => $unitPrice * $data['quantity'],
            ]);

            return compact('sale', 'movement');
        });

        return response()->json($result, 201);
    }
}
