<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\PaymongoWebhookController;
use App\Http\Controllers\MobileAdminController;
use App\Http\Controllers\DesktopAuthController;
use App\Http\Controllers\ClientMessageController;

Route::post('/webhooks/paymongo', PaymongoWebhookController::class)->middleware('throttle:60,1')->name('webhooks.paymongo');

Route::get('/login', [LoginController::class, 'show'])->name('login');
Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:login')->name('login.submit');
Route::post('/logout', [LoginController::class, 'logout'])->middleware('auth')->name('logout');

Route::get('/desktop-auth/session', [DesktopAuthController::class, 'session']);
Route::post('/desktop-auth/login', [DesktopAuthController::class, 'login'])->middleware('throttle:login');
Route::post('/desktop-auth/logout', [DesktopAuthController::class, 'logout']);

Route::get('/admin-mobile/session', [MobileAdminController::class, 'session']);
Route::post('/admin-mobile/login', [MobileAdminController::class, 'login'])->middleware('throttle:login');
Route::middleware('auth')->prefix('admin-mobile')->group(function () {
    Route::get('/chats', [ClientMessageController::class, 'adminIndex']);
    Route::post('/chats/auth', [ClientMessageController::class, 'adminAuth'])->middleware('throttle:30,1');
    Route::get('/chats/{client}', [ClientMessageController::class, 'adminThread']);
    Route::post('/chats/{client}', [ClientMessageController::class, 'adminStore'])->middleware('throttle:30,1');
    Route::get('/payments', [MobileAdminController::class, 'index']);
    Route::get('/payments/{submission}/proof', [MobileAdminController::class, 'proof']);
    Route::post('/payments/{submission}/decision', [MobileAdminController::class, 'decide']);
    Route::post('/devices', [MobileAdminController::class, 'registerDevice']);
    Route::delete('/devices', [MobileAdminController::class, 'removeDevice']);
});

Route::middleware('auth')->group(function () {
    Route::view('/terms', 'legal.terms')->name('terms');
    Route::view('/privacy', 'legal.privacy-sandbox')->name('privacy');
    Route::view('/{any?}', 'app')->where('any', '.*');
});
