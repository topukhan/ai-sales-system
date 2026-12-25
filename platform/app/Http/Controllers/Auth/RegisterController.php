<?php
namespace App\Http\Controllers\Auth;
use App\Http\Controllers\Controller;
use App\Models\Merchant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
class RegisterController extends Controller {
 public function create() { return view('auth.register'); }
 public function store(Request $r) {
  // No unique:users rule: its error reveals whether an email is registered.
  $data = $r->validate(['name'=>'required|string|max:255','email'=>'required|email|max:255','password'=>'required|string|min:8|confirmed','merchant_name'=>'required|string|max:255']);
  $email = Str::lower(trim($data['email']));
  if (User::where('email',$email)->exists()) {
   Hash::make($data['password']); // keep timing close to the create path
   return $this->generic($r);
  }
  try {
   $user = DB::transaction(function () use ($data,$email) {
    $user = User::create(['name'=>$data['name'],'email'=>$email,'password'=>$data['password']]);
    $merchant = Merchant::create(['name'=>$data['merchant_name']]);
    $merchant->users()->attach($user->id,['role'=>'owner']);
    return $user;
   });
  } catch (QueryException $e) {
   // Lost a registration race on the unique email index: same generic reply.
   return $this->generic($r);
  }
  Auth::login($user); $r->session()->regenerate();
  $r->session()->put('current_merchant_id',$user->merchants()->first()->id);
  return redirect('/');
 }
 private function generic(Request $r) {
  $message = 'We could not complete registration with those details. If you already have an account, sign in instead.';
  if ($r->expectsJson()) return response()->json(['message'=>$message,'redirect'=>'/login']);
  return redirect('/login')->with('status',$message);
 }
}
