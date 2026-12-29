<?php
namespace Tests\Feature;
use App\Models\Conversation;
use App\Models\Merchant;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Models\Widget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;
class CatalogTest extends TestCase {
 use RefreshDatabase;
 private function merchantUser(): array {
  $u = User::factory()->create(); $m = Merchant::factory()->create();
  $m->users()->attach($u->id,['role'=>'owner']); return [$u,$m];
 }
 private function product(Merchant $m,string $name,string $price='100.00'): Product {
  $p = new Product(['name'=>$name,'price'=>$price]); $p->tenant_id=$m->id; $p->save(); return $p;
 }
 private function csv(string $content): UploadedFile {
  return UploadedFile::fake()->createWithContent('catalog.csv',$content);
 }
 public function test_search_is_tenant_scoped(): void {
  [$a,$ma] = $this->merchantUser(); [$b,$mb] = $this->merchantUser();
  $this->product($ma,'Winter Jacket'); $this->product($ma,'Summer Shirt');
  $this->product($mb,'Winter Jacket B');
  $this->actingAsMerchant($a, $a->merchants()->firstOrFail())->getJson('/products?q=winter')->assertOk()
   ->assertJsonCount(1)->assertJsonPath('0.name','Winter Jacket');
  $this->actingAsMerchant($a, $a->merchants()->firstOrFail())->getJson('/products?q=%25')->assertOk()->assertJsonCount(0);
  $this->actingAsMerchant($b, $b->merchants()->firstOrFail())->getJson('/products?q=winter')->assertOk()->assertJsonCount(1);
 }
 public function test_csv_import_reports_every_bad_row(): void {
  [$a,$ma] = $this->merchantUser(); [$b,$mb] = $this->merchantUser();
  $this->product($ma,'Existing');
  $csv = "name,price\nNew Jacket,1500\n,100\nBad Price,abc\nnew jacket,2000\nExisting,500\nOther Shop Item,700\n";
  $res = $this->actingAsMerchant($a, $a->merchants()->firstOrFail())->postJson('/products/import',['file'=>$this->csv($csv)])
   ->assertOk()->assertJsonPath('imported',2)->json();
  $this->assertCount(4,$res['errors']);
  $this->assertSame([3,4,5,6],array_column($res['errors'],'row'));
  $this->assertDatabaseHas('products',['tenant_id'=>$ma->id,'name'=>'New Jacket','price'=>'1500.00']);
  $this->assertDatabaseMissing('products',['tenant_id'=>$mb->id,'name'=>'New Jacket']);
  // Same name in another tenant's catalog does not block this tenant.
  $this->actingAsMerchant($b, $b->merchants()->firstOrFail())->postJson('/products/import',['file'=>$this->csv("name,price\nNew Jacket,900\n")])
   ->assertOk()->assertJsonPath('imported',1);
 }
 public function test_csv_import_rejects_bad_header_and_non_csv(): void {
  [$a] = $this->merchantUser();
  $this->actingAsMerchant($a, $a->merchants()->firstOrFail())->postJson('/products/import',['file'=>$this->csv("title,cost\nX,1\n")])
   ->assertUnprocessable();
  $this->actingAsMerchant($a, $a->merchants()->firstOrFail())->postJson('/products/import',
   ['file'=>UploadedFile::fake()->create('x.exe',10,'application/octet-stream')])
   ->assertUnprocessable();
  $this->assertDatabaseCount('products',0);
 }
 public function test_import_template_download_has_sample_rows(): void {
  [$a] = $this->merchantUser();
  $this->get('/products/import-template')->assertRedirect('/login');
  $res = $this->actingAsMerchant($a, $a->merchants()->firstOrFail())->get('/products/import-template')->assertOk()
   ->assertHeader('Content-Type','text/csv; charset=UTF-8')
   ->assertHeader('Content-Disposition','attachment; filename="product-import-template.csv"');
  $lines = array_values(array_filter(explode("\n",trim($res->getContent()))));
  $this->assertSame('name,price,description,availability,stock_count',$lines[0]);
  $this->assertGreaterThanOrEqual(4,count($lines));
  $this->assertStringContainsString('Tallow Moisturizer,750',$lines[1]);
 }
 public function test_csv_import_optional_columns_and_error_values(): void {
  [$a,$ma] = $this->merchantUser();
  $csv = "name,price,description,availability,stock_count\n"
   ."Soap,120,Gentle soap,in stock,\n"
   ."Oil,560,Relaxing oil,low_stock,8\n"
   ."Jacket,1500,Warm jacket,in_stock,0\n"
   ."Bad Availability,100,,available,\n"
   ."Bad Stock,100,,,two\n"
   ."Plain,200\n";
  $res = $this->actingAsMerchant($a, $a->merchants()->firstOrFail())->postJson('/products/import',['file'=>$this->csv($csv)])
   ->assertOk()->assertJsonPath('imported',4)->json();
  $this->assertSame([5,6],array_column($res['errors'],'row'));
  $this->assertSame('Bad Availability',$res['errors'][0]['values']['name']);
  $this->assertStringContainsString('in_stock, low_stock, or out_of_stock',
   $res['errors'][0]['message']);
  $this->assertDatabaseHas('products',['tenant_id'=>$ma->id,'name'=>'Soap',
   'description'=>'Gentle soap','availability_source'=>'status',
   'availability_status'=>'in_stock','stock_count'=>null]);
  $this->assertDatabaseHas('products',['tenant_id'=>$ma->id,'name'=>'Oil',
   'description'=>'Relaxing oil','availability_source'=>'count',
   'availability_status'=>'in_stock','stock_count'=>8]);
  $this->assertDatabaseHas('products',['tenant_id'=>$ma->id,'name'=>'Jacket',
   'availability_source'=>'count','availability_status'=>'out_of_stock','stock_count'=>0]);
  $this->assertDatabaseHas('products',['tenant_id'=>$ma->id,'name'=>'Plain',
   'description'=>null,'availability_status'=>'in_stock']);
 }
 public function test_delete_policy_and_ordered_product_conflict(): void {
  [$a,$ma] = $this->merchantUser(); [$b] = $this->merchantUser();
  $p = $this->product($ma,'Ordered Jacket');
  $this->actingAsMerchant($b, $b->merchants()->firstOrFail())->deleteJson("/products/{$p->id}")->assertForbidden();
  $w = new Widget(['allowed_origins'=>['https://shop.example']]);
  $w->tenant_id=$ma->id; $w->public_id='wtest123'; $w->save();
  $c = new Conversation(['status'=>'open','visitor_token_hash'=>hash('sha256','t')]);
  $c->tenant_id=$ma->id; $c->widget_id=$w->id; $c->save();
  $o = Order::create(['tenant_id'=>$ma->id,'conversation_id'=>$c->id,'status'=>'pending',
   'idempotency_key'=>'k1','total'=>'100.00']);
  OrderItem::create(['tenant_id'=>$ma->id,'order_id'=>$o->id,'product_id'=>$p->id,
   'name'=>'Ordered Jacket','unit_price'=>'100.00','quantity'=>1,'line_total'=>'100.00']);
  $this->actingAsMerchant($a, $a->merchants()->firstOrFail())->deleteJson("/products/{$p->id}")->assertStatus(409);
  $this->assertDatabaseHas('products',['id'=>$p->id]);
  $free = $this->product($ma,'Free Item');
  $this->actingAsMerchant($a, $a->merchants()->firstOrFail())->deleteJson("/products/{$free->id}")->assertNoContent();
 }
}
