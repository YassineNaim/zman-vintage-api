<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SaleItem extends Model
{
    protected $fillable = ['sale_id', 'product_variant_id', 'quantity', 'unit_price', 'cost_price', 'total'];

    protected $casts = ['quantity' => 'integer', 'unit_price' => 'decimal:2', 'cost_price' => 'decimal:2', 'total' => 'decimal:2'];

    public function sale()
    {
        return $this->belongsTo(Sale::class);
    }

    public function variant()
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }
}
