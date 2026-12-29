<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Paymos\Bagisto\Http\Controllers\PaymosController;

Route::group(['middleware' => ['web']], static function (): void {
    Route::get('/paymos/redirect', [PaymosController::class, 'redirect'])
        ->name('paymos.redirect');

    Route::get('/paymos/cancel', [PaymosController::class, 'cancel'])
        ->name('paymos.cancel');

    Route::get('/paymos/return', [PaymosController::class, 'handleReturn'])
        ->name('paymos.return');
});

// Signed webhook endpoint: CSRF middleware is bypassed because authenticity is verified via
// constant-time HMAC-SHA256 X-Webhook-Signature + reverse-verification. All HTTP methods are
// routed so PaymosController::webhook() emits canonical RFC 9457 405 Method Not Allowed on non-POST.
Route::any('/paymos/webhook', [PaymosController::class, 'webhook'])
    ->name('paymos.webhook')
    ->withoutMiddleware([
        'App\\Http\\Middleware\\VerifyCsrfToken',
        'Illuminate\\Foundation\\Http\\Middleware\\VerifyCsrfToken',
        'Illuminate\\Foundation\\Http\\Middleware\\ValidateCsrfToken',
    ]);

Route::group(['middleware' => ['web', 'admin']], static function (): void {
    Route::post('/admin/paymos/orders/{orderId}/refund', [PaymosController::class, 'refund'])
        ->name('paymos.admin.refund');
});
