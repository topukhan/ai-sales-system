<?php
namespace App\Http\Controllers\Auth;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
class PasswordResetController extends Controller {
 public function create() { return view('auth.forgot-password'); }
 public function store(Request $r) {
  $data = $r->validate(['email'=>'required|email|max:255']);
  $email = Str::lower(trim($data['email']));
  // Broker stores only a hashed token with expiry (config/auth.php) and
  // mails the plain token via notification (log driver until SMTP is set).
  // Response is identical whether or not the account exists: no enumeration.
  Password::sendResetLink(['email'=>$email]);
  Hash::make($email); // keep timing close on the no-account path
  $message = 'If an account exists for that email, a password reset link has been sent.';
  if ($r->expectsJson()) return response()->json(['message'=>$message]);
  return back()->with('status',$message);
 }
 public function edit(Request $r, string $token) {
  return view('auth.reset-password',['props'=>['token'=>$token,'email'=>$r->query('email','')]]);
 }
 public function update(Request $r) {
  $data = $r->validate([
   'token'=>'required|string','email'=>'required|email|max:255',
   'password'=>'required|string|min:8|confirmed']);
  $status = Password::reset(
   ['email'=>Str::lower(trim($data['email'])),'password'=>$data['password'],
    'password_confirmation'=>$r->input('password_confirmation'),'token'=>$data['token']],
   function ($user, $password) {
    $user->forceFill(['password'=>$password,'remember_token'=>Str::random(60)])->save();
    // Invalidate every existing session: a reset must evict whoever held
    // the old password, not just change it.
    DB::table('sessions')->where('user_id',$user->id)->delete();
   });
  if ($status !== Password::PASSWORD_RESET) {
   // Same message for invalid, expired or unknown-email tokens.
   throw ValidationException::withMessages(
    ['email'=>'This password reset link is invalid or has expired. Request a new one.']);
  }
  $message = 'Password reset. Sign in with your new password.';
  if ($r->expectsJson()) return response()->json(['message'=>$message,'redirect'=>'/login']);
  return redirect('/login')->with('status',$message);
 }
}
