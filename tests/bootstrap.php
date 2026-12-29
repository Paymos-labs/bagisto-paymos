<?php

declare(strict_types=1);

$vendorAutoload = dirname(__DIR__) . '/vendor/autoload.php';
if (is_file($vendorAutoload)) {
    require_once $vendorAutoload;
}

spl_autoload_register(static function (string $class): void {
    $prefixes = [
        'Paymos\\Bagisto\\Tests\\' => __DIR__ . '/',
        'Paymos\\Bagisto\\'        => dirname(__DIR__) . '/src/',
    ];

    foreach ($prefixes as $prefix => $baseDir) {
        if (!str_starts_with($class, $prefix)) {
            continue;
        }
        $relative = substr($class, strlen($prefix));
        $file = $baseDir . str_replace('\\', '/', $relative) . '.php';
        if (is_file($file)) {
            require_once $file;

            return;
        }
    }
});

require_once __DIR__ . '/Stubs/BagistoStubs.php';
\Paymos\Bagisto\Tests\Stubs\BagistoTestRegistry::reset();
