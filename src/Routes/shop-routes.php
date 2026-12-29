<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Paymos\Bagisto\Http\Controllers\PaymosController;

Route::group(['middleware' => ['web']], static function (): void {
    Route::get('/paymos/redirect', [PaymosController::class, 'redirect'])
        ->name('paymos.redirect');

    Route::get('/paymos/success', [PaymosController::class, 'success'])
        ->name('paymos.success');

    Route::get('/paymos/cancel', [PaymosController::class, 'cancel'])
        ->name('paymos.cancel');
});

// Signed webhook endpoint (CSRF-exempt across Laravel 10/11/12/13; authenticated via HMAC-SHA256 X-Webhook-Signature).
Route::post('/paymos/webhook', [PaymosController::class, 'webhook'])
    ->name('paymos.webhook')
    ->withoutMiddleware([
        'App\\Http\\Middleware\\VerifyCsrfToken',
        'Illuminate\\Foundation\\Http\\Middleware\\VerifyCsrfToken',
        'Illuminate\\Foundation\\Http\\Middleware\\ValidateCsrfToken',
        'Illuminate\\Foundation\\Http\\Middleware\\PreventRequestForgery',
    ]);
