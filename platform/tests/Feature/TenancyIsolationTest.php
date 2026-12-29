<?php
namespace Tests\Feature;
use App\Models\Merchant;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class TenancyIsolationTest extends TestCase {
 use RefreshDatabase;
 private function merchantUser(string $role='owner'): array {
  $m = Merchant::factory()->create(); $u = User::factory()->create();
  $m->users()->attach($u->id,['role'=>$role]); return [$m,$u];
 }
 public function test_registration_creates_user_merchant_and_owner_membership(): void {
  $this->post('/register',['name'=>'Topu','email'=>'topu@example.com','password'=>'password123','password_confirmation'=>'password123','merchant_name'=>'Topu Shop'])->assertRedirect('/');
  $u = User::where('email','topu@example.com')->first();
  $this->assertNotNull($u); $this->assertSame('owner',$u->merchants()->first()->pivot->role);
  $this->assertSame('Topu Shop',$u->merchants()->first()->name); $this->assertAuthenticatedAs($u);
 }
 public function test_login_and_logout(): void {
  [$m,$u] = $this->merchantUser();
  $this->post('/login',['email'=>$u->email,'password'=>'password'])->assertRedirect('/');
  $this->assertAuthenticatedAs($u);
  $this->post('/logout')->assertRedirect('/login'); $this->assertGuest();
 }
 public function test_unauthenticated_denied(): void {
  $p = Product::factory()->create();
  $this->getJson('/products')->assertUnauthorized();
  $this->getJson('/products/'.$p->id)->assertUnauthorized();
  $this->postJson('/products',['name'=>'X','price'=>1])->assertUnauthorized();
 }
 public function test_cross_tenant_read_update_delete_denied(): void {
  [$a,$ua] = $this->merchantUser(); [$b,$ub] = $this->merchantUser();
  $pb = Product::factory()->create(['tenant_id'=>$b->id]);
  $this->actingAs($ua)->withSession(['current_merchant_id'=>$a->id]);
  $this->getJson('/products/'.$pb->id)->assertForbidden();
  $this->putJson('/products/'.$pb->id,['name'=>'Hacked','price'=>1])->assertForbidden();
  $this->deleteJson('/products/'.$pb->id)->assertForbidden();
  $this->assertDatabaseHas('products',['id'=>$pb->id,'name'=>$pb->name]);
 }
 public function test_index_only_own_and_tenant_id_tampering_ignored(): void {
  [$a,$ua] = $this->merchantUser(); [$b,$ub] = $this->merchantUser();
  Product::factory()->create(['tenant_id'=>$b->id,'name'=>'B product']);
  $this->actingAs($ua)->withSession(['current_merchant_id'=>$a->id]);
  $this->postJson('/products',['name'=>'A product','price'=>99,'tenant_id'=>$b->id])->assertCreated()->assertJsonPath('tenant_id',$a->id);
  $this->getJson('/products')->assertOk()->assertJsonCount(1)->assertJsonPath('0.name','A product');
 }
 public function test_session_merchant_tampering_and_missing_session_fail_closed(): void {
  [$a,$ua] = $this->merchantUser(); [$b,$ub] = $this->merchantUser();
  Product::factory()->create(['tenant_id'=>$a->id,'name'=>'A product']);
  Product::factory()->create(['tenant_id'=>$b->id,'name'=>'B product']);
  $this->actingAs($ua)->withSession(['current_merchant_id'=>$b->id]);
  $this->getJson('/products')->assertForbidden();
  $this->actingAs($ua)->withSession([]);
  $this->getJson('/products')->assertForbidden();
 }
 public function test_own_product_crud_and_validation(): void {
  [$a,$ua] = $this->merchantUser();
  $this->actingAs($ua)->withSession(['current_merchant_id'=>$a->id]);
  $id = $this->postJson('/products',['name'=>'Jacket','price'=>1500])->assertCreated()->json('id');
  $this->putJson('/products/'.$id,['name'=>'Jacket v2','price'=>1600,'tenant_id'=>999])->assertOk()->assertJsonPath('tenant_id',$a->id);
  $this->postJson('/products',['name'=>'','price'=>-1])->assertUnprocessable();
  $this->deleteJson('/products/'.$id)->assertNoContent();
  $this->assertDatabaseMissing('products',['id'=>$id]);
 }
}
