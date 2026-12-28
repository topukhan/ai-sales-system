<?php
namespace App\Http\Controllers\Auth;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
class LoginController extends Controller {
 public function create() { return view('auth.login'); }
 public function store(Request $r) {
  $data = $r->validate(['email'=>'required|email','password'=>'required|string']);
  if (!Auth::attempt($data)) throw ValidationException::withMessages(['email'=>'Invalid credentials.']);
  $r->session()->regenerate();
  if (config('app.legacy_v1') && $m = $r->user()->merchants()->first()) {
   $r->session()->put('current_merchant_id',$m->id);
  }
  return redirect('/');
 }
 public function destroy(Request $r) { Auth::logout(); $r->session()->invalidate(); $r->session()->regenerateToken(); return redirect('/login'); }
}
