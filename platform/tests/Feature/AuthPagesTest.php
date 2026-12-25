<?php
namespace Tests\Feature;
use Tests\TestCase;
class AuthPagesTest extends TestCase {
 public function test_login_and_register_pages_render(): void {
  $this->get('/login')->assertOk()->assertSee('data-page="login"', false);
  $this->get('/register')->assertOk()->assertSee('data-page="register"', false);
 }
}
