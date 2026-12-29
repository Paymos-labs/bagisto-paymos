<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Paymos\Bagisto\Http\Controllers\PaymosController;

$paymosAdminPrefix = 'admin';
if (function_exists('config')) {
    try {
        $configured = \config('app.admin_url', 'admin');
        if (is_string($configured) && trim($configured, '/') !== '') {
            $paymosAdminPrefix = trim($configured, '/');
        }
    } catch (\Throwable $e) {
        $paymosAdminPrefix = 'admin';
    }
}

// Protected admin Connect Paymos & Refunds endpoints (web + CSRF + Bagisto admin middleware).
Route::group(['middleware' => ['web', 'admin']], static function () use ($paymosAdminPrefix): void {
    Route::get('/' . $paymosAdminPrefix . '/paymos/connect', [PaymosController::class, 'connectStatus'])
        ->name('paymos.admin.connect.status');

    Route::post('/' . $paymosAdminPrefix . '/paymos/connect/start', [PaymosController::class, 'connectStart'])
        ->name('paymos.admin.connect.start');

    Route::post('/' . $paymosAdminPrefix . '/paymos/connect/poll', [PaymosController::class, 'connectPoll'])
        ->name('paymos.admin.connect.poll');

    Route::post('/' . $paymosAdminPrefix . '/paymos/connect/disconnect', [PaymosController::class, 'connectDisconnect'])
        ->name('paymos.admin.connect.disconnect');

    Route::get('/' . $paymosAdminPrefix . '/paymos/refunds/{orderId}', [PaymosController::class, 'refundPanel'])
        ->name('paymos.admin.refunds.panel');

    Route::post('/' . $paymosAdminPrefix . '/paymos/refunds/submit', [PaymosController::class, 'refundSubmit'])
        ->name('paymos.admin.refunds.submit');

    Route::post('/' . $paymosAdminPrefix . '/paymos/refunds/check', [PaymosController::class, 'refundCheck'])
        ->name('paymos.admin.refunds.check');
});
