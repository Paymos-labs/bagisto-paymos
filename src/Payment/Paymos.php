<?php

declare(strict_types=1);

namespace Paymos\Bagisto\Payment;

require_once dirname(__DIR__) . '/Internal/Autoloader.php';

use Paymos\Bagisto\Internal\Autoloader;
use Paymos\Bagisto\Internal\CheckoutService;
use Paymos\Bagisto\Internal\Config;
use Paymos\Bagisto\Internal\CredentialStore;
use Paymos\Bagisto\Internal\DbDriverInterface;
use Paymos\Bagisto\Internal\PdoDbDriver;
use Paymos\Bagisto\Internal\SnapshotStore;
use Paymos\Client;
use Paymos\Http\TransportInterface;
use Paymos\Plugin\AmountGuard;
use Webkul\Payment\Payment\Payment;

/**
 * Bagisto 2.x Payment method adapter for Paymos Hosted Checkout.
 */
class Paymos extends Payment
{
    /** Inline vector mark (no external network fetch required). */
    public const LOGO_DATA_URI = 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCA0OCA0OCIgZmlsbD0ibm9uZSI+PHJlY3Qgd2lkdGg9IjQ4IiBoZWlnaHQ9IjQ4IiByeD0iMTIiIGZpbGw9IiMwQjEwMjAiLz48cGF0aCBkPSJNMTYgMzRWMTRoMTAuNWE2LjUgNi41IDAgMCAxIDAgMTNIMjJ2N2gtNnptNi0xMmgyLjVjMS43IDAgMy0xLjMgMy0zcy0xLjMtMy0zLTNIMjJ2NnoiIGZpbGw9IiNGMkZGRkYiLz48L3N2Zz4=';

    /** @var string */
    protected $code = 'paymos';

    private ?DbDriverInterface $dbDriver = null;
    private ?TransportInterface $transport = null;

    /** @var callable|null */
    private $keyProvider = null;

    /** @var callable|null */
    private $previousKeysProvider = null;

    /** @var callable|null */
    private $clock = null;

    /** @var callable|null */
    private $logger = null;

    public function __construct(
        ?DbDriverInterface $dbDriver = null,
        ?TransportInterface $transport = null,
        ?callable $keyProvider = null,
        ?callable $previousKeysProvider = null,
        ?callable $clock = null,
        ?callable $logger = null
    ) {
        Autoloader::register();
        $this->dbDriver = $dbDriver;
        $this->transport = $transport;
        $this->keyProvider = $keyProvider;
        $this->previousKeysProvider = $previousKeysProvider;
        $this->clock = $clock;
        $this->logger = $logger;
    }

    public function getRedirectUrl(): string
    {
        if (function_exists('route')) {
            return (string) \route('paymos.redirect');
        }

        return '/paymos/redirect';
    }

    /**
     * Fail-closed availability check:
     * - Method must be active in Bagisto admin config
     * - Paymos credentials for the selected mode (sandbox|live) must be connected in CredentialStore
     * - Active cart (when present) must have a currency and positive decimal total
     */
    public function isAvailable(): bool
    {
        if (!$this->isConfigTruthy($this->getConfigData('active'))) {
            return false;
        }

        try {
            $this->loadActiveConfig();
        } catch (\Throwable $e) {
            return false;
        }

        $cart = $this->getCart();
        if (is_object($cart)) {
            $currency = strtoupper(trim((string) ($cart->cart_currency_code ?? ($cart->base_currency_code ?? ''))));
            if ($currency === '') {
                return false;
            }
            $grandTotal = $cart->grand_total ?? ($cart->base_grand_total ?? 0);
            $normalized = AmountGuard::normalizeDecimal(is_float($grandTotal) ? number_format($grandTotal, 2, '.', '') : $grandTotal);
            if ($normalized === null || $normalized === '0' || $normalized[0] === '-') {
                return false;
            }
        }

        return true;
    }

    /**
     * Create or safely reuse/replace a Paymos hosted invoice for a Bagisto order via CheckoutService.
     *
     * @param array<string, mixed> $context
     * @return array{invoice_id: string, payment_url: string, external_order_id: string, reused: bool}
     */
    public function createCheckout(array $context): array
    {
        $config = $this->loadActiveConfig();
        $db = $this->resolveDbDriver();
        $transport = $this->resolveTransport();
        $clock = $this->clock ?: static fn (): int => time();

        $clientFactory = static function (string $env, Config $cfg) use ($transport, $clock): Client {
            return new Client($cfg->clientConfig($env), $transport, $clock);
        };

        $checkout = new CheckoutService(
            $config,
            new SnapshotStore($db, $clock),
            $clientFactory,
            $clock,
            $this->logger
        );

        return $checkout->createCheckout($context);
    }

    public function getImage(): string
    {
        return self::LOGO_DATA_URI;
    }

    public function getTitle(): string
    {
        $title = trim((string) ($this->getConfigData('title') ?? ''));

        return $title !== '' ? $title : 'Paymos Crypto Payments';
    }

    public function getDescription(): string
    {
        $description = trim((string) ($this->getConfigData('description') ?? ''));

        return $description !== ''
            ? $description
            : 'Pay with USDT, USDC, USD1, DAI, or gold-backed XAUT via Paymos Hosted Checkout.';
    }

    /**
     * Return safe non-secret display metadata for Bagisto checkout.
     *
     * @return array{title: string, value: string}
     */
    public function getAdditionalDetails(): array
    {
        return [
            'title' => $this->getTitle(),
            'value' => $this->getDescription(),
        ];
    }

    public function getMode(): string
    {
        $raw = $this->getConfigData('mode');
        if (!is_scalar($raw) || trim((string) $raw) === '') {
            return Config::ENV_SANDBOX;
        }

        return strtolower(trim((string) $raw));
    }

    private function loadActiveConfig(): Config
    {
        $store = new CredentialStore(
            $this->resolveDbDriver(),
            $this->keyProvider,
            $this->clock,
            $this->previousKeysProvider
        );

        return Config::fromSettings(
            ['mode' => $this->getMode()],
            $store->loadCredentials()
        );
    }

    private function resolveDbDriver(): DbDriverInterface
    {
        if ($this->dbDriver !== null) {
            return $this->dbDriver;
        }

        if (function_exists('app')) {
            try {
                $app = \app();
                if (is_object($app) && method_exists($app, 'bound') && $app->bound(DbDriverInterface::class) && method_exists($app, 'make')) {
                    $resolved = $app->make(DbDriverInterface::class);
                    if ($resolved instanceof DbDriverInterface) {
                        return $resolved;
                    }
                }
            } catch (\Throwable $e) {
                // Fall through to PdoDbDriver::fromLaravel().
            }
        }

        return PdoDbDriver::fromLaravel();
    }

    private function resolveTransport(): ?TransportInterface
    {
        if ($this->transport !== null) {
            return $this->transport;
        }

        if (function_exists('app')) {
            try {
                $app = \app();
                if (is_object($app) && method_exists($app, 'bound') && $app->bound(TransportInterface::class) && method_exists($app, 'make')) {
                    $resolved = $app->make(TransportInterface::class);
                    if ($resolved instanceof TransportInterface) {
                        return $resolved;
                    }
                }
            } catch (\Throwable $e) {
                // Fall back to default SDK transport.
            }
        }

        return null;
    }

    private function isConfigTruthy(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value === 1;
        }
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
        }

        return false;
    }
}
