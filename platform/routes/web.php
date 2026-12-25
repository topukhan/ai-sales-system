<?php
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\PublicWidgetController;
use App\Http\Controllers\WidgetController;
use App\Http\Middleware\WidgetCors;
use Illuminate\Support\Facades\Route;
Route::middleware('guest')->group(function () {
 Route::get('/register',[RegisterController::class,'create'])->name('register');
 Route::post('/register',[RegisterController::class,'store'])->middleware('throttle:auth-register');
 Route::get('/login',[LoginController::class,'create'])->name('login');
 Route::post('/login',[LoginController::class,'store'])->middleware('throttle:auth-login');
});
Route::middleware('auth')->group(function () {
 Route::get('/',function () { return view('dashboard',['merchant'=>auth()->user()->currentMerchant()]); });
 Route::post('/logout',[LoginController::class,'destroy']);
 Route::resource('products',ProductController::class)->except(['create','edit']);
 Route::get('/widgets',[WidgetController::class,'index']);
 Route::post('/widgets',[WidgetController::class,'store']);
});
Route::middleware(WidgetCors::class)->prefix('api/widget/{publicId}')->group(function () {
 Route::get('/bootstrap',[PublicWidgetController::class,'bootstrap'])->middleware('throttle:widget-bootstrap');
 Route::post('/conversations',[PublicWidgetController::class,'start'])->middleware('throttle:widget-conversations');
 Route::post('/conversations/{conversation}/messages',[PublicWidgetController::class,'message'])->middleware('throttle:widget-messages');
 Route::options('/{any}',fn () => response('',204))->where('any','.*');
});
