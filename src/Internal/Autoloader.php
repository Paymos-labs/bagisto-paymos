<?php

declare(strict_types=1);

namespace Paymos\Bagisto\Internal;

final class Autoloader
{
    private const PACKAGE_PREFIX = 'Paymos\\Bagisto\\';
    private const SDK_PREFIX = 'Paymos\\';

    private static bool $registered = false;

    public static function register(): void
    {
        if (self::$registered) {
            return;
        }

        self::$registered = true;

        // Prepend so a vendored Paymos PHP SDK inside the package takes precedence over
        // any older paymos/php-sdk version installed in the host application's root vendor/.
        spl_autoload_register(static function (string $class): void {
            if (strncmp($class, self::PACKAGE_PREFIX, strlen(self::PACKAGE_PREFIX)) === 0) {
                $relative = substr($class, strlen(self::PACKAGE_PREFIX));
                $path = dirname(__DIR__) . '/' . str_replace('\\', '/', $relative) . '.php';
                if (is_file($path)) {
                    require_once $path;
                }
                return;
            }

            if (strncmp($class, self::SDK_PREFIX, strlen(self::SDK_PREFIX)) !== 0) {
                return;
            }

            $relative = str_replace('\\', '/', substr($class, strlen(self::SDK_PREFIX))) . '.php';
            $packageRoot = dirname(__DIR__, 2);

            // 1. Vendored SDK inside plugin package (vendor/paymos/php-sdk/src/)
            $vendored = $packageRoot . '/vendor/paymos/php-sdk/src/' . $relative;
            if (is_file($vendored)) {
                require_once $vendored;
                return;
            }

            // 2. Explicit PAYMOS_SDK_SRC override used by CI and isolated tests
            $envSdkSrc = getenv('PAYMOS_SDK_SRC');
            if (is_string($envSdkSrc) && trim($envSdkSrc) !== '') {
                $envBase = rtrim(trim($envSdkSrc), '/\\');
                foreach ([$envBase . '/' . $relative, $envBase . '/src/' . $relative] as $envPath) {
                    if (is_file($envPath)) {
                        require_once $envPath;
                        return;
                    }
                }
            }

            // 3. Composer host vendor/paymos/php-sdk/src/ (when installed in vendor/paymos/bagisto-paymos or Laravel app)
            if (basename(dirname($packageRoot, 2)) === 'vendor') {
                $composerSibling = dirname($packageRoot) . '/php-sdk/src/' . $relative;
                if (is_file($composerSibling)) {
                    require_once $composerSibling;
                    return;
                }
            }
            if (function_exists('base_path')) {
                try {
                    $appVendor = rtrim((string) \base_path('vendor/paymos/php-sdk/src'), '/\\') . '/' . $relative;
                    if (is_file($appVendor)) {
                        require_once $appVendor;
                        return;
                    }
                } catch (\Throwable $e) {
                    // Ignore outside a booted Laravel/Bagisto application.
                }
            }

            // 4. Monorepo fallback (../../php-sdk/src/ relative to src/, i.e. plugins/php-sdk/src/)
            $monorepo = dirname($packageRoot) . '/php-sdk/src/' . $relative;
            if (is_file($monorepo)) {
                require_once $monorepo;
            }
        }, true, true);
    }
}
