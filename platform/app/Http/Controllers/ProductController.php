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
   'description'=>'sometimes|nullable|string|max:2000',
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
  if (array_key_exists('description',$data)) {
   $data['description'] = trim((string) $data['description']) ?: null;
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
 // Downloadable template: merchants should never have to guess the format.
 // The same columns are accepted by import(); only name and price are required.
 public function importTemplate() {
  $this->authorize('create',Product::class);
  $csv = "name,price,description,availability,stock_count\n"
   ."Tallow Moisturizer,750,Moisturizing balm for dry skin,in_stock,\n"
   ."Magnesium Oil Spray,560,Spray for muscle relaxation,low_stock,3\n"
   ."Winter Jacket,1500,Warm winter jacket,out_of_stock,0\n";
  return response($csv,200,[
   'Content-Type'=>'text/csv; charset=UTF-8',
   'Content-Disposition'=>'attachment; filename="product-import-template.csv"',
  ]);
 }
 // CSV import: required header columns name,price; optional description,
 // availability,stock_count (any order, old name,price files still work).
 // Valid rows import, every bad row is reported by line number with its
 // values for the downloadable error report; duplicates (existing catalog
 // or same file, case-insensitive name) are rejected, never merged.
 // stock_count, when filled, is count-based availability and wins over the
 // availability column; blank optional columns use safe defaults.
 public function import(Request $r) {
  $this->authorize('create',Product::class);
  $r->validate(['file'=>'required|file|max:512|mimes:csv,txt']);
  $merchant = $r->user()->currentMerchant();
  $handle = fopen($r->file('file')->getRealPath(),'r');
  $header = fgetcsv($handle);
  $header = array_map(fn ($h) => strtolower(trim((string) $h,"\xEF\xBB\xBF \t\r\n")), $header ?: []);
  $allowed = ['name','price','description','availability','stock_count'];
  if (array_diff(['name','price'],$header) !== []
   || array_diff($header,$allowed) !== []
   || count($header) !== count(array_unique($header))) {
   fclose($handle);
   return response()->json(['message'=>
    'CSV header must include name,price. Optional columns: description,availability,stock_count. Download the template and use its first row.'],422);
  }
  $existing = Product::forMerchant($merchant)->pluck('name')
   ->map(fn ($n) => mb_strtolower(trim($n)))->flip();
  $seen = []; $rows = []; $errors = []; $line = 1;
  $fail = function (string $message, array $values) use (&$errors,&$line) {
   $errors[] = ['row'=>$line,'message'=>$message,'values'=>$values];
  };
  while (($row = fgetcsv($handle)) !== false) {
   $line++;
   if ($line > 501) { $fail('Import limit is 500 rows; remaining rows skipped.',[]); break; }
   if ($row === [null] || trim(implode('',$row)) === '') continue;
   if (count($row) > count($header)) {
    $fail('Too many columns. Use the template columns: '.implode(',',$header).'.',
     array_combine($header,array_slice($row,0,count($header))));
    continue;
   }
   $values = array_combine($header,array_pad(array_map(
    fn ($v) => trim((string) $v),$row),count($header),''));
   $name = $values['name']; $price = $values['price'];
   $description = $values['description'] ?? '';
   $availability = strtolower(str_replace([' ','-'],'_',trim($values['availability'] ?? '')));
   $stock = trim($values['stock_count'] ?? '');
   if ($name === '' || mb_strlen($name) > 255) { $fail('Name is required (max 255 characters).',$values); continue; }
   if (!is_numeric($price) || $price < 0 || $price > 100000000) { $fail('Price must be a number between 0 and 100000000.',$values); continue; }
   if (mb_strlen($description) > 2000) { $fail('Description is too long (max 2000 characters).',$values); continue; }
   if ($availability !== '' && !in_array($availability,Product::AVAILABILITY_STATUSES,true)) {
    $fail('Availability must be in_stock, low_stock, or out_of_stock (or leave it blank).',$values); continue;
   }
   if ($stock !== '' && (!preg_match('/^\d+$/',$stock) || (int) $stock > 1000000)) {
    $fail('Stock count must be a whole number from 0 to 1000000 (or leave it blank).',$values); continue;
   }
   $key = mb_strtolower($name);
   if (isset($seen[$key])) { $fail('Duplicate name in file: '.$name,$values); continue; }
   if ($existing->has($key)) { $fail('Already in catalog: '.$name,$values); continue; }
   $seen[$key] = true;
   $product = ['name'=>$name,'price'=>number_format((float) $price,2,'.',''),
    'description'=>$description ?: null,'availability_updated_at'=>now()];
   if ($stock !== '') {
    $product += ['availability_source'=>'count','stock_count'=>(int) $stock,
     'availability_status'=>Product::deriveStatus((int) $stock)];
   } else {
    $product += ['availability_source'=>'status','stock_count'=>null,
     'availability_status'=>$availability ?: 'in_stock'];
   }
   $rows[] = $product;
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
