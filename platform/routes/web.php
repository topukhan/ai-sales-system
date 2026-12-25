<?php
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\PublicWidgetController;
use App\Http\Controllers\InboxController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\WidgetController;
use App\Http\Middleware\WidgetCors;
use Illuminate\Support\Facades\Route;
Route::middleware('guest')->group(function () {
 Route::get('/register',[RegisterController::class,'create'])->name('register');
 Route::post('/register',[RegisterController::class,'store'])->middleware('throttle:auth-register');
 Route::get('/login',[LoginController::class,'create'])->name('login');
 Route::post('/login',[LoginController::class,'store'])->middleware('throttle:auth-login');
 Route::get('/forgot-password',[PasswordResetController::class,'create'])->name('password.request');
 Route::post('/forgot-password',[PasswordResetController::class,'store'])->middleware('throttle:auth-forgot')->name('password.email');
 Route::get('/reset-password/{token}',[PasswordResetController::class,'edit'])->name('password.reset');
 Route::post('/reset-password',[PasswordResetController::class,'update'])->middleware('throttle:auth-reset')->name('password.update');
});
Route::middleware('auth')->group(function () {
 Route::get('/',function () { return view('dashboard',['merchant'=>auth()->user()->currentMerchant()]); });
 Route::post('/logout',[LoginController::class,'destroy']);
 Route::post('/products/import',[ProductController::class,'import']);
 Route::resource('products',ProductController::class)->except(['create','edit']);
 Route::get('/widgets',[WidgetController::class,'index']);
 Route::post('/widgets',[WidgetController::class,'store']);
 Route::patch('/widgets/{widget}',[WidgetController::class,'update']);
 Route::delete('/widgets/{widget}',[WidgetController::class,'destroy']);
 Route::get('/inbox/conversations',[InboxController::class,'index']);
 Route::get('/inbox/conversations/{conversation}',[InboxController::class,'show']);
 Route::post('/inbox/conversations/{conversation}/read',[InboxController::class,'read']);
 Route::post('/inbox/conversations/{conversation}/reply',[InboxController::class,'reply']);
 Route::patch('/inbox/conversations/{conversation}/status',[InboxController::class,'status']);
 Route::patch('/inbox/conversations/{conversation}/assign',[InboxController::class,'assign']);
 Route::get('/inbox/orders',[OrderController::class,'index']);
 Route::patch('/inbox/orders/{order}/status',[OrderController::class,'status']);
});
Route::middleware(WidgetCors::class)->prefix('api/widget/{publicId}')->group(function () {
 Route::get('/bootstrap',[PublicWidgetController::class,'bootstrap'])->middleware('throttle:widget-bootstrap');
 Route::post('/conversations',[PublicWidgetController::class,'start'])->middleware('throttle:widget-conversations');
 Route::get('/conversations/{conversation}/messages',[PublicWidgetController::class,'fetch'])->middleware('throttle:widget-fetch');
 Route::post('/conversations/{conversation}/messages',[PublicWidgetController::class,'message'])->middleware('throttle:widget-messages');
 Route::post('/conversations/{conversation}/orders',[PublicWidgetController::class,'proposeOrder'])->middleware('throttle:widget-messages');
 Route::post('/conversations/{conversation}/orders/{order}/confirm',[PublicWidgetController::class,'confirmOrder'])->middleware('throttle:widget-messages');
 Route::options('/{any}',fn () => response('',204))->where('any','.*');
});
