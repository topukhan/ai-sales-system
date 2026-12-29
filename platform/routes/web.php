<?php
// Shared by v1 and v2. bootstrap/app.php adds routes/legacy.php or routes/merchant.php.
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordResetController;
use Illuminate\Support\Facades\Route;
Route::view('/privacy','legal.privacy')->name('legal.privacy');
Route::view('/terms','legal.terms')->name('legal.terms');
Route::view('/data-deletion','legal.data-deletion')->name('legal.data-deletion');
Route::middleware('guest')->group(function () {
 Route::get('/login',[LoginController::class,'create'])->name('login');
 Route::post('/login',[LoginController::class,'store'])->middleware('throttle:auth-login');
 Route::get('/forgot-password',[PasswordResetController::class,'create'])->name('password.request');
 Route::post('/forgot-password',[PasswordResetController::class,'store'])->middleware('throttle:auth-forgot')->name('password.email');
 Route::get('/reset-password/{token}',[PasswordResetController::class,'edit'])->name('password.reset');
 Route::post('/reset-password',[PasswordResetController::class,'update'])->middleware('throttle:auth-reset')->name('password.update');
});
Route::middleware('auth')->post('/logout',[LoginController::class,'destroy']);
