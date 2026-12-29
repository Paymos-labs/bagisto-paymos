<?php

declare(strict_types=1);

namespace Paymos\Bagisto\Payment;

use InvalidArgumentException;
use Paymos\Bagisto\Client\Constants;
use Paymos\Bagisto\Client\PaymosClient;
use Paymos\Bagisto\Client\Redactor;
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

    public function getRedirectUrl(): string
    {
        if (function_exists('route')) {
            return (string) route('paymos.redirect');
        }

        return '/paymos/redirect';
    }

    /**
     * Fail-closed availability check:
     * - Method must be active in Bagisto admin config
     * - Valid prj_* project_id and matching Payment key pair (pk_* + sk_*) required
     * - Key environment must match configured environment (sandbox vs live)
     * - Active cart currency (when present) must be in Paymos's 50-currency allowlist with amount > 0
     */
    public function isAvailable(): bool
    {
        if (!$this->isConfigTruthy($this->getConfigData('active'))) {
            return false;
        }

        $projectId = trim((string) ($this->getConfigData('project_id') ?? ''));
        $apiKey = trim((string) ($this->getConfigData('api_key') ?? ''));
        $apiSecret = trim((string) ($this->getConfigData('api_secret') ?? ''));
        $configuredEnv = strtolower(trim((string) ($this->getConfigData('environment') ?? '')));

        if ($projectId === '' || $apiKey === '' || $apiSecret === '') {
            return false;
        }

        try {
            PaymosClient::validateProjectId($projectId);
            $meta = Redactor::validateCredentialPair($apiKey, $apiSecret);
        } catch (InvalidArgumentException) {
            return false;
        }

        if ($meta['role'] !== 'payment') {
            return false;
        }
        if ($configuredEnv !== '' && $configuredEnv !== $meta['environment']) {
            return false;
        }

        $cart = $this->getCart();
        if (is_object($cart)) {
            $currency = strtoupper(trim((string) ($cart->cart_currency_code ?? ($cart->base_currency_code ?? ''))));
            if ($currency === '' || !Constants::isSupportedCurrency($currency)) {
                return false;
            }
            $grandTotal = $cart->grand_total ?? ($cart->base_grand_total ?? 0);
            if (!is_numeric($grandTotal) || (float) $grandTotal <= 0.0) {
                return false;
            }
        }

        return true;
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
     * @return array{title:string, value:string}
     */
    public function getAdditionalDetails(): array
    {
        return [
            'title' => $this->getTitle(),
            'value' => $this->getDescription(),
        ];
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
