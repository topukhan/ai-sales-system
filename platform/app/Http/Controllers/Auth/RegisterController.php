<?php
namespace App\Http\Controllers\Auth;
use App\Http\Controllers\Controller;
use App\Models\Merchant;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
class RegisterController extends Controller {
 public function create() { return view('auth.register'); }
 public function store(Request $r) {
  $data = $r->validate(['name'=>'required|string|max:255','email'=>'required|email|unique:users,email','password'=>'required|string|min:8|confirmed','merchant_name'=>'required|string|max:255']);
  $user = DB::transaction(function () use ($data) {
   $user = User::create(['name'=>$data['name'],'email'=>$data['email'],'password'=>$data['password']]);
   $merchant = Merchant::create(['name'=>$data['merchant_name']]);
   $merchant->users()->attach($user->id,['role'=>'owner']);
   return $user;
  });
  Auth::login($user); $r->session()->regenerate();
  $r->session()->put('current_merchant_id',$user->merchants()->first()->id);
  return redirect('/');
 }
}
