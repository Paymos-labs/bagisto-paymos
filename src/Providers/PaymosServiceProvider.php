<?php

declare(strict_types=1);

namespace Paymos\Bagisto\Providers;

require_once dirname(__DIR__) . '/Internal/Autoloader.php';

use Illuminate\Support\ServiceProvider;
use Paymos\Bagisto\Http\Controllers\PaymosController;
use Paymos\Bagisto\Internal\Autoloader;
use Paymos\Bagisto\Internal\Config;
use Paymos\Bagisto\Internal\ConnectHandler;
use Paymos\Bagisto\Internal\DbDriverInterface;
use Paymos\Bagisto\Internal\PdoDbDriver;
use Paymos\Http\CurlTransport;
use Paymos\Http\TransportInterface;

/**
 * Bagisto 2.x / Laravel service provider for paymos/bagisto-paymos.
 */
final class PaymosServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Autoloader::register();

        $this->mergeConfigFrom(
            dirname(__DIR__) . '/Config/paymentmethods.php',
            'payment_methods'
        );

        $this->mergeConfigFrom(
            dirname(__DIR__) . '/Config/system.php',
            'core'
        );

        if (isset($this->app) && is_object($this->app) && method_exists($this->app, 'bindIf')) {
            $this->app->bindIf(TransportInterface::class, static fn (): TransportInterface => new CurlTransport());
            $this->app->bindIf(DbDriverInterface::class, static fn (): DbDriverInterface => PdoDbDriver::fromLaravel());
        }
    }

    public function boot(): void
    {
        Autoloader::register();

        $this->loadRoutesFrom(dirname(__DIR__) . '/Routes/shop-routes.php');
        $this->loadRoutesFrom(dirname(__DIR__) . '/Routes/admin-routes.php');
        $this->loadMigrationsFrom(dirname(__DIR__) . '/Database/Migrations');

        $this->registerScheduledReconciliation();
    }

    public static function resolveConnectBaseUrl(): string
    {
        if (function_exists('config')) {
            try {
                $configured = \config('paymos.connect_base_url', ConnectHandler::CONNECT_BASE_URL);
                if (is_string($configured) && trim($configured) !== '') {
                    return rtrim(trim($configured), '/');
                }
            } catch (\Throwable $e) {
                // Fall back to canonical production Connect origin.
            }
        }

        return ConnectHandler::CONNECT_BASE_URL;
    }

    private function registerScheduledReconciliation(): void
    {
        $task = function (): void {
            try {
                $controller = (isset($this->app) && is_object($this->app) && method_exists($this->app, 'make'))
                    ? $this->app->make(PaymosController::class)
                    : new PaymosController();
                if ($controller instanceof PaymosController) {
                    $controller->runScheduledReconciliation(false);
                }
            } catch (\Throwable $e) {
                if (class_exists(\Illuminate\Support\Facades\Log::class) && method_exists(\Illuminate\Support\Facades\Log::class, 'warning')) {
                    \Illuminate\Support\Facades\Log::warning(
                        'Paymos scheduled reconciliation failed: ' . Config::redactSecrets($e->getMessage())
                    );
                }
            }
        };

        $configureEvent = static function (mixed $event): void {
            if (!is_object($event)) {
                return;
            }
            if (method_exists($event, 'everyTenMinutes')) {
                $event->everyTenMinutes();
            }
            if (method_exists($event, 'name')) {
                $event->name('paymos-bagisto-reconcile');
            }
            if (method_exists($event, 'withoutOverlapping')) {
                $event->withoutOverlapping();
            }
        };

        if (
            isset($this->app)
            && is_object($this->app)
            && method_exists($this->app, 'booted')
            && method_exists($this->app, 'make')
            && class_exists(\Illuminate\Console\Scheduling\Schedule::class)
        ) {
            $app = $this->app;
            $app->booted(static function () use ($app, $task, $configureEvent): void {
                if (method_exists($app, 'runningInConsole') && !$app->runningInConsole()) {
                    return;
                }
                $schedule = $app->make(\Illuminate\Console\Scheduling\Schedule::class);
                if (is_object($schedule) && method_exists($schedule, 'call')) {
                    $configureEvent($schedule->call($task));
                }
            });
            return;
        }

        if (
            class_exists(\Illuminate\Support\Facades\Schedule::class)
            && method_exists(\Illuminate\Support\Facades\Schedule::class, 'call')
        ) {
            $configureEvent(\Illuminate\Support\Facades\Schedule::call($task));
        }
    }
}
