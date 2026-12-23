<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Sale extends Model
{
    protected $fillable = ['reference', 'customer_name', 'total_amount', 'payment_method', 'status', 'sold_at'];

    protected $casts = ['sold_at' => 'datetime', 'total_amount' => 'decimal:2'];

    public function items()
    {
        return $this->hasMany(SaleItem::class);
    }
}
