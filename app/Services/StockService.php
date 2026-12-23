<?php
namespace App\Services;
use App\Models\{ProductVariant,StockMovement};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
class StockService {
 public function move(ProductVariant $variant,string $type,int $quantity,string $reason,?string $notes=null): StockMovement {
  return DB::transaction(function() use($variant,$type,$quantity,$reason,$notes){
   $variant=ProductVariant::lockForUpdate()->findOrFail($variant->id); $delta=$type==='IN'?$quantity:-$quantity;
   if($variant->quantity+$delta<0) throw ValidationException::withMessages(['quantity'=>'Stock insuffisant pour cette variante.']);
   $variant->increment('quantity',$delta);
   return StockMovement::create(['product_id'=>$variant->product_id,'product_variant_id'=>$variant->id,'type'=>$type,'quantity'=>$quantity,'reason'=>$reason,'notes'=>$notes,'created_by'=>auth()->id()]);
  });
 }

 public function adjust(ProductVariant $variant,int $targetQuantity,string $reason,?string $notes=null): StockMovement {
  return DB::transaction(function() use($variant,$targetQuantity,$reason,$notes){
   $variant=ProductVariant::lockForUpdate()->findOrFail($variant->id);
   $before=(int)$variant->quantity; $target=(int)$targetQuantity;
   $variant->update(['quantity'=>$target]);
   $detail='Avant: '.$before.'; Après: '.$target.'.'; if($notes) $detail.=' '.$notes;
   return StockMovement::create(['product_id'=>$variant->product_id,'product_variant_id'=>$variant->id,'type'=>'ADJUSTMENT','quantity'=>abs($target-$before),'reason'=>$reason,'notes'=>$detail,'created_by'=>auth()->id()]);
  });
 }
}
