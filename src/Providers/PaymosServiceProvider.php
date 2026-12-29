<?php

declare(strict_types=1);

namespace Paymos\Bagisto\Providers;

use Illuminate\Support\ServiceProvider;
use Paymos\Bagisto\Webhook\FileStateStore;
use Paymos\Bagisto\Webhook\StateStoreInterface;

/**
 * Bagisto 2.x / Laravel service provider for paymos/bagisto-paymos.
 */
final class PaymosServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(
            dirname(__DIR__) . '/Config/paymentmethods.php',
            'payment_methods'
        );

        $this->mergeConfigFrom(
            dirname(__DIR__) . '/Config/system.php',
            'core'
        );

        if (isset($this->app) && is_object($this->app) && method_exists($this->app, 'singletonIf')) {
            $this->app->singletonIf(StateStoreInterface::class, static function (): StateStoreInterface {
                $base = function_exists('storage_path')
                    ? storage_path('app/paymos/state.json')
                    : rtrim(sys_get_temp_dir(), '/\\') . '/paymos-bagisto/state.json';

                return new FileStateStore($base);
            });
        }
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(dirname(__DIR__) . '/Routes/shop-routes.php');
        $this->loadMigrationsFrom(dirname(__DIR__) . '/Database/Migrations');
    }
}
