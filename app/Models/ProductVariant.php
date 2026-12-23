<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class ProductVariant extends Model { protected $fillable=['product_id','size_id','color_id','sku','quantity']; protected $casts=['quantity'=>'integer']; public function product(){return $this->belongsTo(Product::class)->withTrashed();} }
