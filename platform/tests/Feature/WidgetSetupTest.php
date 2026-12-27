<?php
namespace Tests\Feature;
use App\Models\Merchant;
use App\Models\Product;
use App\Models\User;
use App\Models\Widget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class WidgetSetupTest extends TestCase {
 use RefreshDatabase;
 private function merchantUser(): array {
  $u = User::factory()->create(); $m = Merchant::factory()->create();
  $m->users()->attach($u->id,['role'=>'owner']); return [$u,$m];
 }
 public function test_widget_crud_is_tenant_scoped(): void {
  [$a,$ma] = $this->merchantUser(); [$b,$mb] = $this->merchantUser();
  $w = $this->actingAsMerchant($a, $a->merchants()->firstOrFail())->postJson('/widgets',['name'=>'Main shop','allowed_origins'=>['HTTPS://Shop.Example:443/']])
   ->assertCreated()->assertJsonPath('name','Main shop')
   ->assertJsonPath('allowed_origins.0','https://shop.example')
   ->assertJsonPath('is_active',true)->json();
  $this->actingAsMerchant($b, $b->merchants()->firstOrFail())->getJson('/widgets')->assertOk()->assertJsonCount(0);
  $this->actingAsMerchant($b, $b->merchants()->firstOrFail())->patchJson("/widgets/{$w['id']}",['name'=>'Hijack'])->assertNotFound();
  $this->actingAsMerchant($b, $b->merchants()->firstOrFail())->deleteJson("/widgets/{$w['id']}")->assertNotFound();
  $this->assertDatabaseHas('widgets',['id'=>$w['id'],'name'=>'Main shop']);
  $this->actingAsMerchant($a, $a->merchants()->firstOrFail())->patchJson("/widgets/{$w['id']}",['is_active'=>false])
   ->assertOk()->assertJsonPath('is_active',false);
  // Disabled widget: public bootstrap denied even from allowed origin.
  $this->withHeader('Origin','https://shop.example')
   ->getJson("/api/widget/{$w['public_id']}/bootstrap")->assertForbidden();
  $this->actingAsMerchant($a, $a->merchants()->firstOrFail())->deleteJson("/widgets/{$w['id']}")->assertNoContent();
  $this->assertDatabaseMissing('widgets',['id'=>$w['id']]);
 }
 public function test_widget_origin_validation_and_no_secret_in_payload(): void {
  [$a] = $this->merchantUser();
  $this->actingAsMerchant($a, $a->merchants()->firstOrFail())->postJson('/widgets',['allowed_origins'=>['https://shop.example/path']])->assertUnprocessable();
  $this->actingAsMerchant($a, $a->merchants()->firstOrFail())->postJson('/widgets',['allowed_origins'=>[]])->assertUnprocessable();
  $w = $this->actingAsMerchant($a, $a->merchants()->firstOrFail())->postJson('/widgets',['allowed_origins'=>['https://shop.example']])->assertCreated()->json();
  $snippet = '<script src="https://test.example/widget.js" data-public-id="'.$w['public_id'].'" async></script>';
  $this->assertStringContainsString($w['public_id'],$snippet);
  foreach (['secret','token','password','api_key'] as $bad)
   $this->assertStringNotContainsStringIgnoringCase($bad, json_encode($w).$snippet);
 }
 public function test_product_edit_is_tenant_scoped(): void {
  [$a,$ma] = $this->merchantUser(); [$b] = $this->merchantUser();
  $p = new Product(['name'=>'Jacket','price'=>'100.00']); $p->tenant_id=$ma->id; $p->save();
  $this->actingAsMerchant($b, $b->merchants()->firstOrFail())->putJson("/products/{$p->id}",['name'=>'X','price'=>1])->assertForbidden();
  $this->actingAsMerchant($a, $a->merchants()->firstOrFail())->putJson("/products/{$p->id}",['name'=>'Winter Jacket','price'=>1500])
   ->assertOk()->assertJsonPath('name','Winter Jacket');
  $this->actingAsMerchant($a, $a->merchants()->firstOrFail())->putJson("/products/{$p->id}",['name'=>'','price'=>-5])->assertUnprocessable();
 }
}
