<?php

declare(strict_types=1);

namespace Paymos\Bagisto\Tests\Stubs {
    /**
     * Minimal container stub supporting Laravel bindIf(), bound(), make(), getLocale().
     */
    final class FakeLaravelApp
    {
        /** @var array<string, callable|object> */
        public array $bindings = [];

        public string $locale = 'en';

        public function bindIf(string $abstract, callable|object $concrete): void
        {
            if (!array_key_exists($abstract, $this->bindings)) {
                $this->bindings[$abstract] = $concrete;
            }
        }

        public function bind(string $abstract, callable|object $concrete): void
        {
            $this->bindings[$abstract] = $concrete;
        }

        public function bound(string $abstract): bool
        {
            return array_key_exists($abstract, $this->bindings);
        }

        public function make(string $abstract): mixed
        {
            if (!array_key_exists($abstract, $this->bindings)) {
                throw new \RuntimeException('Unbound abstract: ' . $abstract);
            }
            $entry = $this->bindings[$abstract];

            return is_callable($entry) ? $entry($this) : $entry;
        }

        public function getLocale(): string
        {
            return $this->locale;
        }
    }

    /**
     * Central deterministic state registry for Bagisto 2.x / Laravel stubs in tests.
     */
    final class BagistoTestRegistry
    {
        /** @var array<string, mixed> Bagisto core() config values */
        public static array $config = [];

        /** @var array<string, mixed> Laravel config() values */
        public static array $laravelConfig = [];

        /** @var array<string, array<string, mixed>> */
        public static array $mergedConfigs = [];

        /** @var list<string> */
        public static array $loadedRouteFiles = [];

        /** @var list<string> */
        public static array $loadedMigrationPaths = [];

        /** @var list<array<string, mixed>> */
        public static array $routes = [];

        /** @var list<array<string, mixed>> */
        public static array $scheduledJobs = [];

        /** @var array<string, array<string, mixed>> */
        public static array $tables = [];

        /** @var array<string, list<array<string, mixed>>> */
        public static array $tableIndexes = [];

        /** @var list<string> */
        public static array $droppedTables = [];

        public static ?object $cart = null;
        public static bool $cartDeactivated = false;
        public static ?\Illuminate\Http\Request $currentRequest = null;
        public static ?FakeLaravelApp $app = null;
        public static ?string $csrfToken = null;
        public static bool $adminAuthenticated = false;

        /** @var array<string, string> */
        public static array $namedRoutes = [
            'paymos.redirect'              => 'https://store.example/paymos/redirect',
            'paymos.success'               => 'https://store.example/paymos/success',
            'paymos.cancel'                => 'https://store.example/paymos/cancel',
            'paymos.webhook'               => 'https://store.example/paymos/webhook',
            'shop.checkout.cart.index'     => 'https://store.example/checkout/cart',
            'shop.checkout.onepage.success'=> 'https://store.example/checkout/onepage/success',
        ];

        public static string $storagePath = '';

        public static function reset(): void
        {
            self::$config = [];
            self::$laravelConfig = [
                'app.key' => 'base64:' . base64_encode(str_repeat('K', 32)),
                'app.previous_keys' => [],
                'app.url' => 'https://store.example',
                'app.locale' => 'en',
                'app.admin_url' => 'admin',
            ];
            self::$mergedConfigs = [];
            self::$loadedRouteFiles = [];
            self::$loadedMigrationPaths = [];
            self::$routes = [];
            self::$scheduledJobs = [];
            self::$tables = [];
            self::$tableIndexes = [];
            self::$droppedTables = [];
            self::$cart = null;
            self::$cartDeactivated = false;
            self::$currentRequest = null;
            self::$app = new FakeLaravelApp();
            self::$csrfToken = null;
            self::$adminAuthenticated = false;
            self::$storagePath = rtrim(sys_get_temp_dir(), '/\\') . '/paymos-bagisto-tests';
        }
    }
}

namespace Illuminate\Support {
    if (!class_exists(ServiceProvider::class)) {
        abstract class ServiceProvider
        {
            public mixed $app;

            public function __construct(mixed $app = null)
            {
                $this->app = $app;
            }

            protected function mergeConfigFrom(string $path, string $key): void
            {
                $data = require $path;
                \Paymos\Bagisto\Tests\Stubs\BagistoTestRegistry::$mergedConfigs[$key] = is_array($data) ? $data : [];
            }

            protected function loadRoutesFrom(string $path): void
            {
                \Paymos\Bagisto\Tests\Stubs\BagistoTestRegistry::$loadedRouteFiles[] = $path;
                require $path;
            }

            protected function loadMigrationsFrom(string $path): void
            {
                \Paymos\Bagisto\Tests\Stubs\BagistoTestRegistry::$loadedMigrationPaths[] = $path;
            }
        }
    }
}

namespace Illuminate\Database\Migrations {
    if (!class_exists(Migration::class)) {
        abstract class Migration
        {
        }
    }
}

namespace Illuminate\Database\Schema {
    if (!class_exists(ColumnDefinition::class)) {
        final class ColumnDefinition
        {
            /** @var array<string, mixed> */
            public array $meta;

            /**
             * @param array<string, mixed> $meta
             */
            public function __construct(array $meta)
            {
                $this->meta = $meta;
            }

            public function primary(): self
            {
                $this->meta['primary'] = true;

                return $this;
            }

            public function index(?string $name = null): self
            {
                $this->meta['index'] = $name ?? true;

                return $this;
            }

            public function unique(?string $name = null): self
            {
                $this->meta['unique'] = $name ?? true;

                return $this;
            }

            public function nullable(): self
            {
                $this->meta['nullable'] = true;

                return $this;
            }

            public function default(mixed $value): self
            {
                $this->meta['default'] = $value;

                return $this;
            }
        }
    }

    if (!class_exists(Blueprint::class)) {
        final class Blueprint
        {
            public string $table;

            /** @var array<string, ColumnDefinition> */
            public array $columns = [];

            /** @var list<array<string, mixed>> */
            public array $indexes = [];

            public function __construct(string $table)
            {
                $this->table = $table;
            }

            public function id(string $column = 'id'): ColumnDefinition
            {
                return $this->add($column, ['type' => 'id', 'primary' => true]);
            }

            public function unsignedBigInteger(string $column): ColumnDefinition
            {
                return $this->add($column, ['type' => 'unsignedBigInteger']);
            }

            public function unsignedInteger(string $column): ColumnDefinition
            {
                return $this->add($column, ['type' => 'unsignedInteger']);
            }

            public function string(string $column, int $length = 255): ColumnDefinition
            {
                return $this->add($column, ['type' => 'string', 'length' => $length]);
            }

            public function text(string $column): ColumnDefinition
            {
                return $this->add($column, ['type' => 'text']);
            }

            public function longText(string $column): ColumnDefinition
            {
                return $this->add($column, ['type' => 'longText']);
            }

            public function boolean(string $column): ColumnDefinition
            {
                return $this->add($column, ['type' => 'boolean']);
            }

            public function json(string $column): ColumnDefinition
            {
                return $this->add($column, ['type' => 'json']);
            }

            public function timestamp(string $column): ColumnDefinition
            {
                return $this->add($column, ['type' => 'timestamp']);
            }

            public function timestamps(): void
            {
                $this->add('created_at', ['type' => 'timestamp', 'nullable' => true]);
                $this->add('updated_at', ['type' => 'timestamp', 'nullable' => true]);
            }

            /**
             * @param string|list<string> $columns
             */
            public function unique(string|array $columns, ?string $name = null): void
            {
                $this->indexes[] = ['type' => 'unique', 'columns' => (array) $columns, 'name' => $name];
            }

            /**
             * @param string|list<string> $columns
             */
            public function index(string|array $columns, ?string $name = null): void
            {
                $this->indexes[] = ['type' => 'index', 'columns' => (array) $columns, 'name' => $name];
            }

            /**
             * @param array<string, mixed> $meta
             */
            private function add(string $column, array $meta): ColumnDefinition
            {
                $def = new ColumnDefinition($meta);
                $this->columns[$column] = $def;

                return $def;
            }
        }
    }
}

namespace Illuminate\Support\Facades {
    use Illuminate\Database\Schema\Blueprint;
    use Paymos\Bagisto\Tests\Stubs\BagistoTestRegistry;

    if (!class_exists(Schema::class)) {
        final class Schema
        {
            public static function hasTable(string $table): bool
            {
                return array_key_exists($table, BagistoTestRegistry::$tables);
            }

            public static function create(string $table, callable $callback): void
            {
                $blueprint = new Blueprint($table);
                $callback($blueprint);
                $cols = [];
                foreach ($blueprint->columns as $name => $def) {
                    $cols[$name] = $def->meta;
                }
                BagistoTestRegistry::$tables[$table] = $cols;
                BagistoTestRegistry::$tableIndexes[$table] = $blueprint->indexes;
            }

            public static function dropIfExists(string $table): void
            {
                BagistoTestRegistry::$droppedTables[] = $table;
                unset(BagistoTestRegistry::$tables[$table], BagistoTestRegistry::$tableIndexes[$table]);
            }
        }
    }

    if (!class_exists(Schedule::class)) {
        final class Schedule
        {
            public static function call(callable $callback): object
            {
                $idx = count(BagistoTestRegistry::$scheduledJobs);
                BagistoTestRegistry::$scheduledJobs[$idx] = [
                    'callback' => $callback,
                    'frequency' => null,
                    'name' => null,
                    'without_overlapping' => false,
                ];

                return new class ($idx) {
                    private int $idx;

                    public function __construct(int $idx)
                    {
                        $this->idx = $idx;
                    }

                    public function everyTenMinutes(): self
                    {
                        BagistoTestRegistry::$scheduledJobs[$this->idx]['frequency'] = 'everyTenMinutes';

                        return $this;
                    }

                    public function name(string $name): self
                    {
                        BagistoTestRegistry::$scheduledJobs[$this->idx]['name'] = $name;

                        return $this;
                    }

                    public function withoutOverlapping(): self
                    {
                        BagistoTestRegistry::$scheduledJobs[$this->idx]['without_overlapping'] = true;

                        return $this;
                    }
                };
            }
        }
    }

    if (!class_exists(RouteRegistration::class)) {
        final class RouteRegistration
        {
            private int $index;

            public function __construct(int $index)
            {
                $this->index = $index;
            }

            public function name(string $name): self
            {
                BagistoTestRegistry::$routes[$this->index]['name'] = $name;

                return $this;
            }

            /**
             * @param string|list<string> $middleware
             */
            public function withoutMiddleware(string|array $middleware): self
            {
                BagistoTestRegistry::$routes[$this->index]['without_middleware'] = is_array($middleware)
                    ? $middleware
                    : [$middleware];

                return $this;
            }
        }
    }

    if (!class_exists(Route::class)) {
        final class Route
        {
            /** @var list<string> */
            private static array $currentMiddleware = [];

            /**
             * @param array<string, mixed> $attributes
             */
            public static function group(array $attributes, callable $callback): void
            {
                $prev = self::$currentMiddleware;
                $mw = $attributes['middleware'] ?? [];
                if (is_string($mw)) {
                    $mw = [$mw];
                }
                if (is_array($mw)) {
                    self::$currentMiddleware = array_values(array_merge(self::$currentMiddleware, $mw));
                }
                try {
                    $callback();
                } finally {
                    self::$currentMiddleware = $prev;
                }
            }

            public static function get(string $uri, mixed $action): RouteRegistration
            {
                return self::register(['GET', 'HEAD'], $uri, $action);
            }

            public static function post(string $uri, mixed $action): RouteRegistration
            {
                return self::register(['POST'], $uri, $action);
            }

            public static function any(string $uri, mixed $action): RouteRegistration
            {
                return self::register(['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'], $uri, $action);
            }

            /**
             * @param list<string> $methods
             */
            private static function register(array $methods, string $uri, mixed $action): RouteRegistration
            {
                $idx = count(BagistoTestRegistry::$routes);
                BagistoTestRegistry::$routes[$idx] = [
                    'methods'            => $methods,
                    'uri'                => $uri,
                    'action'             => $action,
                    'middleware'         => self::$currentMiddleware,
                    'without_middleware' => [],
                    'name'               => null,
                ];

                return new RouteRegistration($idx);
            }
        }
    }
}

namespace Illuminate\Http {
    if (!class_exists(HeaderBag::class)) {
        final class HeaderBag
        {
            /** @var array<string, list<string>> */
            private array $headers = [];

            /**
             * @param array<string, string|list<string>> $headers
             */
            public function __construct(array $headers = [])
            {
                foreach ($headers as $name => $value) {
                    $this->headers[$name] = is_array($value) ? array_values($value) : [(string) $value];
                }
            }

            /**
             * @return array<string, list<string>>
             */
            public function all(): array
            {
                return $this->headers;
            }

            public function get(string $key, ?string $default = null): ?string
            {
                $lower = strtolower($key);
                foreach ($this->headers as $name => $values) {
                    if (strtolower($name) === $lower) {
                        return $values[0] ?? $default;
                    }
                }

                return $default;
            }
        }
    }

    if (!class_exists(Request::class)) {
        class Request
        {
            public HeaderBag $headers;
            private string $method;
            private string $content;

            /** @var array<string, mixed> */
            private array $queryParams;

            /** @var array<string, mixed> */
            private array $inputParams;

            private ?object $authenticatedUser;

            /**
             * @param array<string, string|list<string>> $headers
             * @param array<string, mixed>               $query
             * @param array<string, mixed>               $input
             */
            public function __construct(
                string $method = 'GET',
                array $headers = [],
                string $content = '',
                array $query = [],
                array $input = [],
                ?object $user = null
            ) {
                $this->method = strtoupper($method);
                $this->headers = new HeaderBag($headers);
                $this->content = $content;
                $this->queryParams = $query;
                $this->inputParams = $input;
                $this->authenticatedUser = $user;
            }

            public function getMethod(): string
            {
                return $this->method;
            }

            public function getContent(): string
            {
                return $this->content;
            }

            public function query(string $key, mixed $default = null): mixed
            {
                return $this->queryParams[$key] ?? $default;
            }

            /**
             * @return array<string, mixed>
             */
            public function all(): array
            {
                $decoded = [];
                if ($this->content !== '') {
                    try {
                        $json = json_decode($this->content, true, 32, JSON_THROW_ON_ERROR);
                        if (is_array($json)) {
                            $decoded = $json;
                        }
                    } catch (\JsonException $e) {
                        // Ignore non-JSON body.
                    }
                }

                return array_merge($this->queryParams, $decoded, $this->inputParams);
            }

            public function input(string $key, mixed $default = null): mixed
            {
                if (array_key_exists($key, $this->inputParams)) {
                    return $this->inputParams[$key];
                }
                if ($this->content !== '') {
                    try {
                        $decoded = json_decode($this->content, true, 32, JSON_THROW_ON_ERROR);
                        if (is_array($decoded) && array_key_exists($key, $decoded)) {
                            return $decoded[$key];
                        }
                    } catch (\JsonException $e) {
                        // Ignore non-JSON body.
                    }
                }
                if (array_key_exists($key, $this->queryParams)) {
                    return $this->queryParams[$key];
                }

                return $default;
            }

            public function user(): ?object
            {
                return $this->authenticatedUser;
            }
        }
    }

    if (!class_exists(Response::class)) {
        class Response
        {
            public HeaderBag $headers;
            private string $content;
            private int $statusCode;

            /**
             * @param array<string, string|list<string>> $headers
             */
            public function __construct(string $content = '', int $status = 200, array $headers = [])
            {
                $this->content = $content;
                $this->statusCode = $status;
                $this->headers = new HeaderBag($headers);
            }

            public function getContent(): string
            {
                return $this->content;
            }

            public function getStatusCode(): int
            {
                return $this->statusCode;
            }
        }
    }

    if (!class_exists(RedirectResponse::class)) {
        final class RedirectResponse extends Response
        {
            private string $targetUrl;

            /**
             * @param array<string, string|list<string>> $headers
             */
            public function __construct(string $url, int $status = 302, array $headers = [])
            {
                $this->targetUrl = $url;
                $headers['Location'] = $url;
                parent::__construct('', $status, $headers);
            }

            public function getTargetUrl(): string
            {
                return $this->targetUrl;
            }
        }
    }
}

namespace Webkul\Payment\Payment {
    use Paymos\Bagisto\Tests\Stubs\BagistoTestRegistry;

    if (!class_exists(Payment::class)) {
        abstract class Payment
        {
            /** @var string */
            protected $code = '';

            public function getCode(): string
            {
                return $this->code;
            }

            public function getConfigData(string $field): mixed
            {
                $fullKey = 'sales.payment_methods.' . $this->code . '.' . $field;

                return BagistoTestRegistry::$config[$fullKey] ?? null;
            }

            public function getCart(): ?object
            {
                return BagistoTestRegistry::$cart;
            }

            abstract public function getRedirectUrl(): string;
        }
    }
}

namespace Webkul\Checkout\Facades {
    use Paymos\Bagisto\Tests\Stubs\BagistoTestRegistry;

    if (!class_exists(Cart::class)) {
        final class Cart
        {
            public static function getCart(): ?object
            {
                return BagistoTestRegistry::$cart;
            }

            public static function deActivateCart(): void
            {
                BagistoTestRegistry::$cartDeactivated = true;
            }
        }
    }
}

namespace Webkul\Sales\Repositories {
    if (!class_exists(OrderRepository::class)) {
        class OrderRepository
        {
            /** @var array<int|string, object> */
            public array $orders = [];

            /** @var array<int|string, list<string>> */
            public array $comments = [];

            private int $nextId = 1001;

            /**
             * @param array<string, mixed> $data
             */
            public function create(array $data): object
            {
                $id = $this->nextId++;
                $incrementId = isset($data['increment_id']) && is_string($data['increment_id'])
                    ? $data['increment_id']
                    : 'BAG-' . $id;

                $rawItems = is_array($data['items'] ?? null) ? $data['items'] : [];
                $orderItems = [];
                $itemId = 1;
                foreach ($rawItems as $rawItem) {
                    if (is_object($rawItem)) {
                        $orderItems[] = (object) [
                            'id'             => $rawItem->id ?? $itemId++,
                            'name'           => $rawItem->name ?? 'Item',
                            'qty_ordered'    => $rawItem->quantity ?? 1,
                            'qty_to_invoice' => $rawItem->quantity ?? 1,
                        ];
                    }
                }

                $order = new class ($id, $incrementId, $orderItems, (string) ($data['cart_currency_code'] ?? 'USD'), $data['grand_total'] ?? 0) {
                    public int $id;
                    public string $increment_id;
                    public string $status = 'pending';
                    public bool $invoiced = false;
                    public string $order_currency_code;
                    public mixed $grand_total;

                    /** @var list<string> */
                    public array $paymos_transaction_ids = [];

                    /** @var list<object> */
                    public array $items;

                    /**
                     * @param list<object> $items
                     */
                    public function __construct(int $id, string $incrementId, array $items, string $currency, mixed $grandTotal)
                    {
                        $this->id = $id;
                        $this->increment_id = $incrementId;
                        $this->items = $items;
                        $this->order_currency_code = $currency;
                        $this->grand_total = $grandTotal;
                    }

                    public function canInvoice(): bool
                    {
                        return !$this->invoiced && !in_array($this->status, ['canceled', 'closed'], true);
                    }
                };

                $this->orders[$id] = $order;

                return $order;
            }

            public function find(int|string $id): ?object
            {
                if (isset($this->orders[$id])) {
                    return $this->orders[$id];
                }
                if (is_numeric($id) && isset($this->orders[(int) $id])) {
                    return $this->orders[(int) $id];
                }
                foreach ($this->orders as $order) {
                    if (isset($order->increment_id) && (string) $order->increment_id === (string) $id) {
                        return $order;
                    }
                }

                return null;
            }

            public function updateOrderStatus(object $order, string $status): void
            {
                $order->status = $status;
            }

            public function cancel(int|string $orderId): bool
            {
                $order = $this->find($orderId);
                if (!is_object($order)) {
                    return false;
                }
                $order->status = 'canceled';

                return true;
            }

            public function addComment(int|string $orderId, string $comment): void
            {
                $this->comments[$orderId] ??= [];
                $this->comments[$orderId][] = $comment;
            }
        }
    }

    if (!class_exists(InvoiceRepository::class)) {
        class InvoiceRepository
        {
            /** @var list<array<string, mixed>> */
            public array $createdInvoices = [];

            private ?OrderRepository $orderRepository;

            public function __construct(?OrderRepository $orderRepository = null)
            {
                $this->orderRepository = $orderRepository;
            }

            /**
             * @param array<string, mixed> $data
             * @return array<string, mixed>
             */
            public function create(array $data): array
            {
                $this->createdInvoices[] = $data;
                if ($this->orderRepository !== null && isset($data['order_id'])) {
                    $order = $this->orderRepository->find($data['order_id']);
                    if (is_object($order)) {
                        $order->invoiced = true;
                    }
                }

                return $data;
            }
        }
    }
}

namespace {
    use Paymos\Bagisto\Tests\Stubs\BagistoTestRegistry;

    if (!function_exists('core')) {
        function core(): object
        {
            return new class () {
                public function getConfigData(string $key): mixed
                {
                    return BagistoTestRegistry::$config[$key] ?? null;
                }
            };
        }
    }

    if (!function_exists('config')) {
        function config(?string $key = null, mixed $default = null): mixed
        {
            if ($key === null) {
                return BagistoTestRegistry::$laravelConfig;
            }

            return array_key_exists($key, BagistoTestRegistry::$laravelConfig)
                ? BagistoTestRegistry::$laravelConfig[$key]
                : $default;
        }
    }

    if (!function_exists('app')) {
        function app(?string $abstract = null): mixed
        {
            if (BagistoTestRegistry::$app === null) {
                BagistoTestRegistry::$app = new \Paymos\Bagisto\Tests\Stubs\FakeLaravelApp();
            }
            if ($abstract === null) {
                return BagistoTestRegistry::$app;
            }

            return BagistoTestRegistry::$app->make($abstract);
        }
    }

    if (!function_exists('auth')) {
        function auth(?string $guard = null): object
        {
            return new class () {
                public function check(): bool
                {
                    return BagistoTestRegistry::$adminAuthenticated;
                }
            };
        }
    }

    if (!function_exists('csrf_token')) {
        function csrf_token(): ?string
        {
            return BagistoTestRegistry::$csrfToken;
        }
    }

    if (!function_exists('route')) {
        /**
         * @param array<string, mixed> $params
         */
        function route(string $name, array $params = []): string
        {
            return BagistoTestRegistry::$namedRoutes[$name] ?? ('https://store.example/' . str_replace('.', '/', $name));
        }
    }

    if (!function_exists('storage_path')) {
        function storage_path(string $path = ''): string
        {
            $base = BagistoTestRegistry::$storagePath !== ''
                ? BagistoTestRegistry::$storagePath
                : rtrim(sys_get_temp_dir(), '/\\') . '/paymos-bagisto-tests';

            return $path === '' ? $base : ($base . '/' . ltrim($path, '/\\'));
        }
    }

    if (!function_exists('request')) {
        function request(): ?\Illuminate\Http\Request
        {
            return BagistoTestRegistry::$currentRequest;
        }
    }
}
