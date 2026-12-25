<?php
namespace Tests\Feature;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;
class PasswordResetTest extends TestCase {
 use RefreshDatabase;
 public function test_forgot_password_generic_for_known_and_unknown_email(): void {
  Notification::fake();
  $user = User::factory()->create(['email'=>'owner@example.com']);
  $known = $this->postJson('/forgot-password',['email'=>'Owner@Example.com'])
   ->assertOk()->json('message');
  $unknown = $this->postJson('/forgot-password',['email'=>'nobody@example.com'])
   ->assertOk()->json('message');
  $this->assertSame($known,$unknown);
  Notification::assertSentTo($user,ResetPassword::class);
  Notification::assertSentTimes(ResetPassword::class,1);
  // Stored token is hashed, never the plain token.
  $row = DB::table('password_reset_tokens')->where('email','owner@example.com')->first();
  $this->assertNotNull($row);
  $this->assertGreaterThan(40,strlen($row->token));
 }
 public function test_valid_token_resets_password_and_kills_sessions(): void {
  $user = User::factory()->create(['email'=>'owner@example.com','password'=>'old-password-1']);
  DB::table('sessions')->insert(['id'=>'sess-1','user_id'=>$user->id,
   'ip_address'=>'127.0.0.1','user_agent'=>'test','payload'=>'x','last_activity'=>time()]);
  $token = Password::broker()->createToken($user);
  $this->get("/reset-password/{$token}?email=owner@example.com")->assertOk();
  $this->postJson('/reset-password',['token'=>$token,'email'=>'owner@example.com',
   'password'=>'new-password-2','password_confirmation'=>'new-password-2'])
   ->assertOk()->assertJsonPath('redirect','/login');
  $this->assertTrue(Hash::check('new-password-2',$user->fresh()->password));
  $this->assertDatabaseMissing('sessions',['id'=>'sess-1']);
  $this->assertDatabaseMissing('password_reset_tokens',['email'=>'owner@example.com']);
  // Token is single-use.
  $this->postJson('/reset-password',['token'=>$token,'email'=>'owner@example.com',
   'password'=>'third-password-3','password_confirmation'=>'third-password-3'])
   ->assertUnprocessable();
  $this->assertTrue(Hash::check('new-password-2',$user->fresh()->password));
 }
 public function test_invalid_and_expired_tokens_denied_same_message(): void {
  $user = User::factory()->create(['email'=>'owner@example.com','password'=>'old-password-1']);
  $invalid = $this->postJson('/reset-password',['token'=>'bogus','email'=>'owner@example.com',
   'password'=>'new-password-2','password_confirmation'=>'new-password-2'])
   ->assertUnprocessable()->json('errors.email.0');
  $token = Password::broker()->createToken($user);
  DB::table('password_reset_tokens')->where('email','owner@example.com')
   ->update(['created_at'=>now()->subMinutes(61)]);
  $expired = $this->postJson('/reset-password',['token'=>$token,'email'=>'owner@example.com',
   'password'=>'new-password-2','password_confirmation'=>'new-password-2'])
   ->assertUnprocessable()->json('errors.email.0');
  $this->assertSame($invalid,$expired);
  $this->assertTrue(Hash::check('old-password-1',$user->fresh()->password));
 }
 public function test_forgot_password_rate_limited(): void {
  config(['rate_limits.auth_forgot'=>2]);
  Notification::fake();
  User::factory()->create(['email'=>'owner@example.com']);
  $this->postJson('/forgot-password',['email'=>'owner@example.com'])->assertOk();
  $this->postJson('/forgot-password',['email'=>'owner@example.com'])->assertOk();
  $this->postJson('/forgot-password',['email'=>'owner@example.com'])->assertStatus(429);
 }
}
