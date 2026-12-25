<?php
namespace App\Http\Controllers;
use App\Models\AuditLog;
use App\Models\Product;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
class ProductController extends Controller {
 public function index(Request $r) {
  $this->authorize('viewAny',Product::class);
  $data = $r->validate(['q'=>'nullable|string|max:100']);
  $q = Product::forMerchant($r->user()->currentMerchant())->latest();
  if (!empty($data['q'])) {
   $term = '%'.addcslashes(trim($data['q']),'%_\\').'%';
   $q->where('name','like',$term);
  }
  return $q->limit(500)->get();
 }
 private function validatedProduct(Request $r, ?Product $existing = null): array {
  $data = $r->validate([
   'name'=>'required|string|max:255',
   'price'=>'required|numeric|min:0|max:100000000',
   'availability_status'=>['sometimes',Rule::in(Product::AVAILABILITY_STATUSES)],
   'availability_source'=>['sometimes',Rule::in(Product::AVAILABILITY_SOURCES)],
   'stock_count'=>'sometimes|nullable|integer|min:0|max:1000000',
   'is_active'=>'sometimes|boolean',
  ]);
  // Normalized availability (AVAILABILITY.md): count source derives status
  // from stock_count and ignores any sent status; status source never
  // carries a count. Switching source without a count is rejected, not guessed.
  $source = $data['availability_source'] ?? $existing?->availability_source ?? 'status';
  $touched = array_intersect_key($data,array_flip(
   ['availability_status','availability_source','stock_count','is_active']));
  if ($source === 'count') {
   $count = array_key_exists('stock_count',$data) ? $data['stock_count'] : $existing?->stock_count;
   if ($count === null) throw ValidationException::withMessages(
    ['stock_count'=>'Stock count is required for count-based availability.']);
   $data['stock_count'] = (int) $count;
   $data['availability_status'] = Product::deriveStatus((int) $count);
  } else {
   $data['stock_count'] = null;
   $data['availability_status'] = $data['availability_status']
    ?? $existing?->availability_status ?? 'in_stock';
  }
  $data['availability_source'] = $source;
  if ($existing === null || $touched !== []) $data['availability_updated_at'] = now();
  return $data;
 }
 public function store(Request $r) {
  $this->authorize('create',Product::class);
  $p = new Product($this->validatedProduct($r));
  $p->tenant_id = $r->user()->currentMerchant()->id; $p->save();
  return response()->json($p,201);
 }
 public function show(Product $product) { $this->authorize('view',$product); return $product; }
 public function update(Request $r, Product $product) {
  $this->authorize('update',$product);
  $product->update($this->validatedProduct($r,$product));
  return $product;
 }
 public function destroy(Product $product) {
  $this->authorize('delete',$product);
  try { $product->delete(); }
  catch (QueryException) {
   return response()->json(['message'=>'This product has orders and cannot be deleted.'],409);
  }
  return response()->noContent();
 }
 // CSV import: header "name,price". Valid rows import, every bad row is
 // reported by line number; duplicates (existing catalog or same file,
 // case-insensitive name) are rejected, never silently merged/overwritten.
 public function import(Request $r) {
  $this->authorize('create',Product::class);
  $r->validate(['file'=>'required|file|max:512|mimes:csv,txt']);
  $merchant = $r->user()->currentMerchant();
  $handle = fopen($r->file('file')->getRealPath(),'r');
  $header = fgetcsv($handle);
  $header = array_map(fn ($h) => strtolower(trim((string) $h)), $header ?: []);
  if ($header !== ['name','price']) {
   fclose($handle);
   return response()->json(['message'=>'CSV must start with header: name,price'],422);
  }
  $existing = Product::forMerchant($merchant)->pluck('name')
   ->map(fn ($n) => mb_strtolower(trim($n)))->flip();
  $seen = []; $rows = []; $errors = []; $line = 1;
  while (($row = fgetcsv($handle)) !== false) {
   $line++;
   if ($line > 501) { $errors[] = ['row'=>$line,'message'=>'Import limit is 500 rows; remaining rows skipped.']; break; }
   if ($row === [null] || trim(implode('',$row)) === '') continue;
   if (count($row) !== 2) { $errors[] = ['row'=>$line,'message'=>'Expected exactly 2 columns: name,price']; continue; }
   [$name,$price] = [trim($row[0]),trim($row[1])];
   if ($name === '' || mb_strlen($name) > 255) { $errors[] = ['row'=>$line,'message'=>'Name is required (max 255 characters).']; continue; }
   if (!is_numeric($price) || $price < 0 || $price > 100000000) { $errors[] = ['row'=>$line,'message'=>'Price must be a number between 0 and 100000000.']; continue; }
   $key = mb_strtolower($name);
   if (isset($seen[$key])) { $errors[] = ['row'=>$line,'message'=>'Duplicate name in file: '.$name]; continue; }
   if ($existing->has($key)) { $errors[] = ['row'=>$line,'message'=>'Already in catalog: '.$name]; continue; }
   $seen[$key] = true; $rows[] = ['name'=>$name,'price'=>number_format((float) $price,2,'.','')];
  }
  fclose($handle);
  DB::transaction(function () use ($rows,$merchant) {
   foreach ($rows as $row) {
    $p = new Product($row); $p->tenant_id = $merchant->id; $p->save();
   }
  });
  AuditLog::record($merchant->id,'catalog.imported',null,
   ['user_id'=>$r->user()->id,'imported'=>count($rows),'rejected'=>count($errors)]);
  return response()->json(['imported'=>count($rows),'errors'=>$errors]);
 }
}
