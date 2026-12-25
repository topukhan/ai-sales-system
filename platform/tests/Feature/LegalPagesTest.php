<?php
namespace Tests\Feature;
use Tests\TestCase;
class LegalPagesTest extends TestCase {
 public function test_legal_pages_are_public_and_linked(): void {
  $this->get('/privacy')->assertOk()
   ->assertSee('Privacy Policy')
   ->assertSee('Facebook Messenger')
   ->assertSee(route('legal.data-deletion'));
  $this->get('/terms')->assertOk()
   ->assertSee('Terms of Service')
   ->assertSee('Meta Platform Terms')
   ->assertSee(route('legal.privacy'));
  $this->get('/data-deletion')->assertOk()
   ->assertSee('Data Deletion Instructions')
   ->assertSee('Disconnect a Facebook Page')
   ->assertSee('Never send a Facebook password');
 }
}
