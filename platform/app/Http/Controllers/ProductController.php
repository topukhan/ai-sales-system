<?php
namespace App\Http\Controllers;
use App\Models\Product;
use Illuminate\Http\Request;
class ProductController extends Controller {
 public function index(Request $r) {
  $this->authorize('viewAny',Product::class);
  return Product::forMerchant($r->user()->currentMerchant())->latest()->get();
 }
 public function store(Request $r) {
  $this->authorize('create',Product::class);
  $data = $r->validate(['name'=>'required|string|max:255','price'=>'required|numeric|min:0|max:100000000']);
  $p = new Product($data); $p->tenant_id = $r->user()->currentMerchant()->id; $p->save();
  return response()->json($p,201);
 }
 public function show(Product $product) { $this->authorize('view',$product); return $product; }
 public function update(Request $r, Product $product) {
  $this->authorize('update',$product);
  $product->update($r->validate(['name'=>'required|string|max:255','price'=>'required|numeric|min:0|max:100000000']));
  return $product;
 }
 public function destroy(Product $product) { $this->authorize('delete',$product); $product->delete(); return response()->noContent(); }
}
