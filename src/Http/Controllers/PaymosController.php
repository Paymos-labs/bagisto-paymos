<?php

declare(strict_types=1);

namespace Paymos\Bagisto\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;
use Paymos\Bagisto\Client\Constants;
use Paymos\Bagisto\Client\PaymosClient;
use Paymos\Bagisto\Client\PaymosException;
use Paymos\Bagisto\Client\Redactor;
use Paymos\Bagisto\Webhook\FileStateStore;
use Paymos\Bagisto\Webhook\ProblemDetails;
use Paymos\Bagisto\Webhook\StateStoreInterface;
use Paymos\Bagisto\Webhook\WebhookProcessor;
use Paymos\Bagisto\Webhook\WebhookVerifier;
use Webkul\Checkout\Facades\Cart;
use Webkul\Sales\Repositories\InvoiceRepository;
use Webkul\Sales\Repositories\OrderRepository;

/**
 * Bagisto 2.x storefront & webhook controller for Paymos Hosted Checkout.
 *
 * Security guarantees:
 * - redirect(): validates currency/amount, calls signed POST /v1/invoices, verifies payment_url
 *   against checkout.paymos.io / pay.paymos.io (allowing safe query strings like ?returnUrl=...),
 *   and persists the authoritative order snapshot (invoice_id, is_test, project_id, amount, currency).
 * - webhook(): fail-closed HMAC-SHA256 verification, atomic dedup, mandatory GET /v1/invoices/{id}
 *   reverse-verification for terminal invoice.* events (NOT paid_late), strict cross-environment
 *   isolation, monotonic transitions, and explicit http_response_code(...).
 * - cancel() / handleReturn(): never mark orders paid from browser redirect parameters.
 * - refund(): server-calculated full or overpayment refunds via POST /v1/refunds.
 */
final class PaymosController
{
    private ?OrderRepository $orderRepository;
    private ?InvoiceRepository $invoiceRepository;
    private StateStoreInterface $stateStore;
    private ?PaymosClient $client;

    /** @var array<string, mixed>|null */
    private ?array $configOverride;

    /** @var callable(): int */
    private $clock;

    /**
     * @param array<string, mixed>|null $configOverride
     * @param callable(): int|null      $clock
     */
    public function __construct(
        ?OrderRepository $orderRepository = null,
        ?InvoiceRepository $invoiceRepository = null,
        ?StateStoreInterface $stateStore = null,
        ?PaymosClient $client = null,
        ?array $configOverride = null,
        ?callable $clock = null
    ) {
        $this->orderRepository = $orderRepository;
        $this->invoiceRepository = $invoiceRepository;
        $this->stateStore = $stateStore ?? new FileStateStore(
            function_exists('storage_path')
                ? storage_path('app/paymos/state.json')
                : rtrim(sys_get_temp_dir(), '/\\') . '/paymos-bagisto/state.json'
        );
        $this->client = $client;
        $this->configOverride = $configOverride;
        $this->clock = $clock ?? static fn(): int => time();
    }

    /**
     * Create a Bagisto order from the active cart, open a Paymos Hosted Checkout invoice,
     * persist the order snapshot, and redirect to the validated payment_url.
     */
    public function redirect(?Request $request = null): RedirectResponse|Response
    {
        $cart = class_exists(Cart::class) ? Cart::getCart() : null;
        if (!is_object($cart)) {
            return $this->problemHttpResponse(
                ProblemDetails::create(400, 'empty_cart', 'No active shopping cart found for Paymos checkout.', 'Bad Request')
            );
        }

        $currency = strtoupper(trim((string) ($cart->cart_currency_code ?? ($cart->base_currency_code ?? ''))));
        if (!Constants::isSupportedCurrency($currency)) {
            return $this->problemHttpResponse(
                ProblemDetails::create(400, 'unsupported_currency', 'Selected checkout currency is not supported by Paymos.', 'Bad Request')
            );
        }

        try {
            $formattedAmount = PaymosClient::formatAmountForCurrency(
                $cart->grand_total ?? ($cart->base_grand_total ?? 0),
                $currency
            );
            $client = $this->resolveClient(true);
        } catch (InvalidArgumentException|PaymosException) {
            return $this->problemHttpResponse(
                ProblemDetails::create(400, 'checkout_configuration_error', 'Paymos checkout could not be initialized with the current settings.', 'Bad Request')
            );
        }

        $order = $this->createOrderFromCart($cart);
        $orderId = is_object($order) && isset($order->id) ? $order->id : 0;
        $externalOrderId = is_object($order) && isset($order->increment_id) && is_string($order->increment_id) && trim($order->increment_id) !== ''
            ? trim($order->increment_id)
            : 'bagisto-' . $orderId;

        $invoiceParams = [
            'project_id'        => $client->getProjectId(),
            'amount'            => $formattedAmount,
            'currency'          => $currency,
            'external_order_id' => $externalOrderId,
        ];

        $customerFeePercent = $this->readConfigValue('customer_fee_percent');
        if ($customerFeePercent !== null && $customerFeePercent !== '' && is_numeric($customerFeePercent)) {
            $feeInt = (int) $customerFeePercent;
            if ($feeInt >= 0 && $feeInt <= 100) {
                $invoiceParams['customer_fee_percent'] = $feeInt;
            }
        }

        $products = $this->extractCartProducts($cart, $currency);
        if ($products !== []) {
            $invoiceParams['products'] = $products;
        }

        try {
            $invoice = $client->createInvoice($invoiceParams);
            if (
                !array_key_exists('is_test', $invoice)
                || !is_bool($invoice['is_test'])
                || $invoice['is_test'] !== $client->isSandbox()
            ) {
                return $this->problemHttpResponse(
                    ProblemDetails::create(
                        502,
                        'environment_mismatch',
                        'Paymos API returned an invoice whose environment does not match the configured gateway mode.',
                        'Bad Gateway'
                    )
                );
            }
            $invoiceId = trim((string) ($invoice['invoice_id'] ?? ''));
            $paymentUrl = PaymosClient::validatePaymentUrl((string) ($invoice['payment_url'] ?? ''), $invoiceId);
        } catch (PaymosException $e) {
            return $this->problemHttpResponse($e->getProblemDetails());
        } catch (InvalidArgumentException) {
            return $this->problemHttpResponse(
                ProblemDetails::create(502, 'untrusted_checkout_url', 'Paymos API returned an invalid Hosted Checkout URL.', 'Bad Gateway')
            );
        }

        $cancelToken = bin2hex(random_bytes(32));
        $baseCancelUrl = function_exists('route') ? (string) route('paymos.cancel') : '/paymos/cancel';
        $cancelUrl = $baseCancelUrl
            . (str_contains($baseCancelUrl, '?') ? '&' : '?')
            . 'order_id=' . rawurlencode($externalOrderId)
            . '&cancel_token=' . rawurlencode($cancelToken);

        if (preg_match('/\Ahttps?:\/\//i', $cancelUrl) === 1 && !preg_match('/(?:[?&])cancel(?:Url|_url)=/i', $paymentUrl)) {
            $candidatePaymentUrl = $paymentUrl
                . (str_contains($paymentUrl, '?') ? '&' : '?')
                . 'cancelUrl=' . rawurlencode($cancelUrl);
            try {
                $paymentUrl = PaymosClient::validatePaymentUrl($candidatePaymentUrl, $invoiceId);
            } catch (InvalidArgumentException) {
                // Keep the already-validated base payment_url if store cancel URL fails strict callback checks
            }
        }

        $ownerCustomerId = $this->extractOwnerCustomerId($cart, $order, $request);

        $now = ($this->clock)();
        $this->stateStore->saveOrderAttempt($externalOrderId, [
            'order_id'          => $orderId,
            'external_order_id' => $externalOrderId,
            'invoice_id'        => $invoiceId,
            'is_test'           => $client->isSandbox(),
            'project_id'        => $client->getProjectId(),
            'amount'            => $formattedAmount,
            'currency'          => $currency,
            'status'            => is_string($invoice['status'] ?? null) ? $invoice['status'] : 'awaiting_client',
            'payment_url'       => $paymentUrl,
            'cancel_token'      => $cancelToken,
            'cancel_url'        => $cancelUrl,
            'customer_id'       => $ownerCustomerId,
            'manual_review'     => false,
            'notes'             => [],
            'updated_at'        => $now,
        ]);

        if (class_exists(Cart::class) && method_exists(Cart::class, 'deActivateCart')) {
            Cart::deActivateCart();
        }

        return new RedirectResponse($paymentUrl, 302, [
            'Cache-Control'          => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Handle signed Paymos webhook deliveries with explicit HTTP status code emission.
     */
    public function webhook(?Request $request = null): Response
    {
        $method = $request !== null
            ? $request->getMethod()
            : (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');

        $headers = $request !== null
            ? $this->extractRequestHeaders($request)
            : WebhookVerifier::collectRequestHeaders();

        $rawBody = $request !== null
            ? (string) $request->getContent()
            : WebhookVerifier::readPhpInputBounded(Constants::MAX_WEBHOOK_BODY_BYTES);

        $client = $this->resolveClient(false);
        $gatewayIsTest = $this->resolveGatewayIsTest($client);
        $expectedProjectId = trim((string) ($this->readConfigValue('project_id') ?? $client->getProjectId()));
        $webhookSecret = $this->readNullableStringConfig('webhook_secret');
        $previousSecret = $this->readNullableStringConfig('previous_webhook_secret');
        $tolerance = $this->resolveToleranceSeconds();

        $processor = new WebhookProcessor(
            $client,
            $this->stateStore,
            $gatewayIsTest,
            $expectedProjectId,
            $webhookSecret,
            $previousSecret,
            $tolerance,
            $this->clock,
            function (array $transition): void {
                $this->applyBagistoTransition($transition);
            }
        );

        $result = $processor->process($method, $headers, $rawBody);

        // Explicitly emit the exact HTTP response status code for SAPI and standalone handlers.
        http_response_code($result['status']);

        return new Response($result['body'], $result['status'], $result['headers']);
    }

    /**
     * Handle customer-initiated cancellation from Hosted Checkout.
     *
     * Security:
     * - Requires a cryptographically random cancel_token matching the attempt record via hash_equals().
     * - When authenticated customer identity is available on both attempt and request/session,
     *   enforces matching ownership.
     * - Rejects missing/invalid cancel_token or ownership mismatch with HTTP 403 WITHOUT cancelling
     *   any Paymos invoice or Bagisto order.
     * - Cancels via Paymos API ONLY when local status is in CANCELLABLE_INVOICE_STATUSES ('awaiting_client').
     */
    public function cancel(?Request $request = null): RedirectResponse|Response
    {
        $externalOrderId = $request !== null ? trim((string) $request->query('order_id', '')) : '';
        $invoiceId = $request !== null ? trim((string) $request->query('invoice_id', '')) : '';
        $providedToken = $request !== null ? trim((string) $request->query('cancel_token', '')) : '';

        $attempt = $externalOrderId !== ''
            ? $this->stateStore->findOrderAttempt($externalOrderId)
            : ($invoiceId !== '' ? $this->stateStore->findOrderAttemptByInvoiceId($invoiceId) : null);

        $storedToken = ($attempt !== null && is_string($attempt['cancel_token'] ?? null))
            ? trim($attempt['cancel_token'])
            : '';

        if (
            $attempt === null
            || $storedToken === ''
            || $providedToken === ''
            || !hash_equals($storedToken, $providedToken)
        ) {
            return $this->problemHttpResponse(
                ProblemDetails::create(
                    403,
                    'forbidden_cancel',
                    'Valid cancel authorization token is required.',
                    'Forbidden'
                )
            );
        }

        $attemptCustomerId = $this->normalizeCustomerId($attempt['customer_id'] ?? null);
        $currentCustomerId = $this->extractRequestCustomerId($request);
        if (
            $attemptCustomerId !== null
            && $currentCustomerId !== null
            && !hash_equals($attemptCustomerId, $currentCustomerId)
        ) {
            return $this->problemHttpResponse(
                ProblemDetails::create(
                    403,
                    'forbidden_cancel',
                    'Authenticated customer does not own this checkout attempt.',
                    'Forbidden'
                )
            );
        }

        $status = is_string($attempt['status'] ?? null) ? $attempt['status'] : '';
        $savedInvoiceId = is_string($attempt['invoice_id'] ?? null) ? $attempt['invoice_id'] : '';
        $savedExternalId = is_string($attempt['external_order_id'] ?? null) ? $attempt['external_order_id'] : '';

        if ($savedInvoiceId !== '' && Constants::isCancellableInvoiceStatus($status)) {
            try {
                $client = $this->resolveClient(true);
                $client->cancelInvoice($savedInvoiceId, 'Customer cancelled checkout in Bagisto storefront.');
                $this->stateStore->saveOrderAttempt($savedExternalId, [
                    'status'       => 'cancelled',
                    'cancel_token' => null,
                    'updated_at'   => ($this->clock)(),
                ]);
                if ($this->orderRepository !== null && isset($attempt['order_id'])) {
                    $this->orderRepository->cancel($attempt['order_id']);
                }
            } catch (PaymosException|InvalidArgumentException) {
                // Fail safely without leaking credentials or mutating settled orders
            }
        }

        $target = function_exists('route') ? (string) route('shop.checkout.cart.index') : '/checkout/cart';

        return new RedirectResponse($target, 302, ['Cache-Control' => 'no-store']);
    }

    /**
     * Safe return URL handler. Never marks an order paid based on browser query parameters;
     * settlement happens exclusively via signed, reverse-verified webhooks.
     */
    public function handleReturn(?Request $request = null): RedirectResponse
    {
        $target = function_exists('route') ? (string) route('shop.checkout.onepage.success') : '/checkout/onepage/success';

        return new RedirectResponse($target, 302, ['Cache-Control' => 'no-store']);
    }

    /**
     * Initiate a server-calculated full or overpayment refund via POST /v1/refunds.
     *
     * Accepts both HTTP route invocations (reading `mode` and `external_order_id` from Request input)
     * and direct programmatic calls.
     */
    public function refund(
        int|string $orderId,
        ?string $mode = null,
        ?string $externalOrderId = null,
        ?Request $request = null
    ): Response {
        $httpRequest = $request;
        if ($httpRequest === null && function_exists('request')) {
            $candidate = request();
            if ($candidate instanceof Request) {
                $httpRequest = $candidate;
            }
        }

        $rawMode = $mode;
        if ($rawMode === null) {
            $reqMode = $httpRequest !== null ? $this->readRequestInput($httpRequest, 'mode') : null;
            if ($reqMode !== null && !is_string($reqMode)) {
                return $this->problemHttpResponse(
                    ProblemDetails::create(400, 'invalid_refund_mode', 'Refund mode must be "full" or "overpayment".', 'Bad Request')
                );
            }
            $rawMode = is_string($reqMode) && trim($reqMode) !== '' ? $reqMode : 'full';
        }

        $cleanMode = strtolower(trim($rawMode));
        if (!in_array($cleanMode, Constants::REFUND_MODES, true)) {
            return $this->problemHttpResponse(
                ProblemDetails::create(400, 'invalid_refund_mode', 'Refund mode must be "full" or "overpayment".', 'Bad Request')
            );
        }

        if ($externalOrderId === null && $httpRequest !== null) {
            $reqExtId = $this->readRequestInput($httpRequest, 'external_order_id');
            if ($reqExtId !== null) {
                if (!is_string($reqExtId)) {
                    return $this->problemHttpResponse(
                        ProblemDetails::create(400, 'invalid_refund_request', 'Refund external_order_id must be a string.', 'Bad Request')
                    );
                }
                $externalOrderId = $reqExtId;
            }
        }

        $orderKey = (string) $orderId;
        $attempt = $this->stateStore->findOrderAttempt($orderKey);
        if ($attempt === null && $this->orderRepository !== null) {
            $order = $this->orderRepository->find($orderId);
            if (is_object($order) && isset($order->increment_id) && is_string($order->increment_id)) {
                $attempt = $this->stateStore->findOrderAttempt($order->increment_id);
            }
        }

        if ($attempt === null || !isset($attempt['invoice_id']) || !is_string($attempt['invoice_id']) || trim($attempt['invoice_id']) === '') {
            return $this->problemHttpResponse(
                ProblemDetails::create(404, 'invoice_not_found', 'No Paymos invoice record was found for the specified Bagisto order.', 'Not Found')
            );
        }

        $savedExternalId = (string) ($attempt['external_order_id'] ?? $orderKey);
        $refundExternalId = ($externalOrderId !== null && trim($externalOrderId) !== '')
            ? trim($externalOrderId)
            : 'bagisto-refund-' . $savedExternalId . '-' . $cleanMode;

        try {
            $client = $this->resolveClient(true);
            $refund = $client->createRefund($attempt['invoice_id'], $cleanMode, $refundExternalId);
        } catch (PaymosException $e) {
            return $this->problemHttpResponse($e->getProblemDetails());
        } catch (InvalidArgumentException) {
            return $this->problemHttpResponse(
                ProblemDetails::create(400, 'invalid_refund_request', 'Refund request parameters are invalid.', 'Bad Request')
            );
        }

        $note = 'Refund requested (' . $cleanMode . '): ' . Redactor::sanitizeForDisplay((string) ($refund['withdrawal_id'] ?? $refundExternalId));
        $notes = is_array($attempt['notes'] ?? null) ? $attempt['notes'] : [];
        $notes[] = $note;
        $this->stateStore->saveOrderAttempt($savedExternalId, [
            'notes'      => $notes,
            'updated_at' => ($this->clock)(),
        ]);

        if ($this->orderRepository !== null && isset($attempt['order_id']) && method_exists($this->orderRepository, 'addComment')) {
            $this->orderRepository->addComment($attempt['order_id'], $note);
        }

        $body = json_encode(
            [
                'ok'                => true,
                'invoice_id'        => $attempt['invoice_id'],
                'mode'              => $cleanMode,
                'external_order_id' => $refundExternalId,
                'withdrawal_id'     => $refund['withdrawal_id'] ?? null,
                'status'            => $refund['status'] ?? 'created',
            ],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );

        http_response_code(200);

        return new Response($body, 200, [
            'Content-Type'           => 'application/json; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control'          => 'no-store',
        ]);
    }

    /**
     * Apply a verified, reverse-checked Paymos state transition to Bagisto repositories.
     *
     * @param array<string, mixed> $transition
     */
    private function applyBagistoTransition(array $transition): void
    {
        $action = (string) ($transition['action'] ?? '');
        $orderSnapshot = isset($transition['order']) && is_array($transition['order']) ? $transition['order'] : null;
        $orderId = $orderSnapshot['order_id'] ?? null;
        $note = is_string($transition['note'] ?? null) ? $transition['note'] : '';

        if ($orderId === null || $this->orderRepository === null) {
            return;
        }

        $order = $this->orderRepository->find($orderId);
        if (!is_object($order)) {
            return;
        }

        if ($action === 'settle') {
            if ($this->invoiceRepository !== null && method_exists($order, 'canInvoice') && $order->canInvoice()) {
                $this->invoiceRepository->create($this->prepareInvoiceData($order));
            }
            if (method_exists($this->orderRepository, 'updateOrderStatus')) {
                $this->orderRepository->updateOrderStatus($order, 'processing');
            }
            if ($note !== '' && method_exists($this->orderRepository, 'addComment')) {
                $this->orderRepository->addComment($orderId, $note);
            }

            return;
        }

        if ($action === 'fail') {
            $currentOrderStatus = strtolower((string) ($order->status ?? ''));
            if (!in_array($currentOrderStatus, ['processing', 'completed', 'closed'], true)) {
                $this->orderRepository->cancel($orderId);
            }
            if ($note !== '' && method_exists($this->orderRepository, 'addComment')) {
                $this->orderRepository->addComment($orderId, $note);
            }

            return;
        }

        // note_only (invoice.paid_late), manual_review, status_update, refund_update:
        // record sanitized note ONLY — never mark order paid or reopen terminal order.
        if ($note !== '' && method_exists($this->orderRepository, 'addComment')) {
            $this->orderRepository->addComment($orderId, $note);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function prepareInvoiceData(object $order): array
    {
        $items = [];
        if (isset($order->items) && is_iterable($order->items)) {
            foreach ($order->items as $item) {
                if (is_object($item) && isset($item->id)) {
                    $qty = isset($item->qty_to_invoice) ? (int) $item->qty_to_invoice : (int) ($item->qty_ordered ?? 1);
                    if ($qty > 0) {
                        $items[$item->id] = $qty;
                    }
                }
            }
        }

        return [
            'order_id' => $order->id ?? 0,
            'invoice'  => [
                'items' => $items,
            ],
        ];
    }

    private function createOrderFromCart(object $cart): object
    {
        if ($this->orderRepository !== null) {
            $payload = method_exists($cart, 'toOrderPayload')
                ? $cart->toOrderPayload()
                : [
                    'cart_id'            => $cart->id ?? null,
                    'grand_total'        => $cart->grand_total ?? ($cart->base_grand_total ?? 0),
                    'cart_currency_code' => $cart->cart_currency_code ?? ($cart->base_currency_code ?? 'USD'),
                    'payment_method'     => 'paymos',
                    'items'              => $cart->items ?? [],
                ];

            return $this->orderRepository->create($payload);
        }

        return (object) [
            'id'           => $cart->id ?? 1,
            'increment_id' => 'bagisto-' . ($cart->id ?? 1),
        ];
    }

    /**
     * Build strict 4-field Paymos products[] line items from Bagisto cart items.
     *
     * @return list<array{title:string, quantity:int, unit_amount:string, description?:string}>
     */
    private function extractCartProducts(object $cart, string $currency): array
    {
        if (!isset($cart->items) || !is_iterable($cart->items)) {
            return [];
        }

        $products = [];
        $decimals = Constants::currencyDecimals($currency) ?? 2;

        foreach ($cart->items as $item) {
            if (!is_object($item) || count($products) >= 50) {
                continue;
            }
            $name = Redactor::sanitizeForDisplay((string) ($item->name ?? ($item->sku ?? 'Item')));
            if ($name === '') {
                $name = 'Item';
            }
            $qty = isset($item->quantity) ? (int) $item->quantity : 1;
            if ($qty < 1) {
                continue;
            }
            $rawPrice = $item->price ?? ($item->base_price ?? 0);
            if (!is_numeric($rawPrice) || (float) $rawPrice < 0.0) {
                continue;
            }
            $unitAmount = number_format((float) $rawPrice, $decimals, '.', '');
            $entry = [
                'title'       => Redactor::utf8Substr($name, 0, 200),
                'quantity'    => $qty,
                'unit_amount' => $unitAmount,
            ];
            if (isset($item->sku) && is_string($item->sku) && trim($item->sku) !== '') {
                $desc = Redactor::sanitizeForDisplay('SKU: ' . $item->sku);
                if ($desc !== '') {
                    $entry['description'] = Redactor::utf8Substr($desc, 0, 2000);
                }
            }
            $products[] = $entry;
        }

        return $products;
    }

    private function resolveClient(bool $requireCredentials): PaymosClient
    {
        if ($this->client !== null) {
            return $this->client;
        }

        $apiKey = trim((string) ($this->readConfigValue('api_key') ?? ''));
        $apiSecret = trim((string) ($this->readConfigValue('api_secret') ?? ''));
        $projectId = trim((string) ($this->readConfigValue('project_id') ?? ''));

        if ($apiKey === '' || $apiSecret === '') {
            if ($requireCredentials) {
                throw PaymosException::create(401, 'missing_api_credentials', 'Paymos API credentials are not configured.');
            }

            return new PaymosClient('', '', $projectId, Constants::API_BASE_URL, Constants::DEFAULT_TIMEOUT_SECONDS, null, $this->clock);
        }

        try {
            return new PaymosClient(
                $apiKey,
                $apiSecret,
                $projectId,
                Constants::API_BASE_URL,
                Constants::DEFAULT_TIMEOUT_SECONDS,
                null,
                $this->clock
            );
        } catch (InvalidArgumentException $e) {
            if ($requireCredentials) {
                throw $e;
            }

            return new PaymosClient('', '', '', Constants::API_BASE_URL, Constants::DEFAULT_TIMEOUT_SECONDS, null, $this->clock);
        }
    }

    private function resolveGatewayIsTest(PaymosClient $client): bool
    {
        if ($client->hasCredentials()) {
            return $client->isSandbox();
        }
        $env = strtolower(trim((string) ($this->readConfigValue('environment') ?? 'sandbox')));

        return $env !== 'live';
    }

    private function resolveToleranceSeconds(): int
    {
        $raw = $this->readConfigValue('webhook_tolerance_seconds');
        if ($raw === null || $raw === '') {
            return Constants::DEFAULT_WEBHOOK_TOLERANCE_SECONDS;
        }
        if (is_int($raw)) {
            return max(Constants::MIN_WEBHOOK_TOLERANCE_SECONDS, min(Constants::MAX_WEBHOOK_TOLERANCE_SECONDS, $raw));
        }
        if (is_string($raw) && preg_match('/\A(?:0|[1-9][0-9]*)\z/', trim($raw)) === 1) {
            return max(Constants::MIN_WEBHOOK_TOLERANCE_SECONDS, min(Constants::MAX_WEBHOOK_TOLERANCE_SECONDS, (int) trim($raw)));
        }

        return Constants::DEFAULT_WEBHOOK_TOLERANCE_SECONDS;
    }

    private function readConfigValue(string $field): mixed
    {
        if ($this->configOverride !== null && array_key_exists($field, $this->configOverride)) {
            return $this->configOverride[$field];
        }
        if (function_exists('core')) {
            $core = core();
            if (is_object($core) && method_exists($core, 'getConfigData')) {
                return $core->getConfigData('sales.payment_methods.paymos.' . $field);
            }
        }

        return null;
    }

    private function readNullableStringConfig(string $field): ?string
    {
        $val = $this->readConfigValue($field);
        if (!is_string($val)) {
            return null;
        }
        $trimmed = trim($val);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @return array<string, string|list<string>>
     */
    private function extractRequestHeaders(Request $request): array
    {
        $headers = [];
        if (isset($request->headers) && is_object($request->headers) && method_exists($request->headers, 'all')) {
            $raw = $request->headers->all();
            if (is_array($raw)) {
                foreach ($raw as $name => $values) {
                    if (!is_string($name)) {
                        continue;
                    }
                    if (is_array($values)) {
                        $filtered = array_values(array_filter($values, 'is_string'));
                        if (count($filtered) === 1) {
                            $headers[$name] = $filtered[0];
                        } elseif (count($filtered) > 1) {
                            $headers[$name] = $filtered;
                        }
                    } elseif (is_string($values)) {
                        $headers[$name] = $values;
                    }
                }
            }
        }

        return $headers;
    }

    private function problemHttpResponse(ProblemDetails $problem): Response
    {
        $http = $problem->toHttpResponse();
        http_response_code($http['status']);

        return new Response($http['body'], $http['status'], $http['headers']);
    }

    private function extractOwnerCustomerId(object $cart, object $order, ?Request $request): ?string
    {
        $fromRequest = $this->extractRequestCustomerId($request);
        if ($fromRequest !== null) {
            return $fromRequest;
        }
        if (isset($order->customer_id)) {
            $norm = $this->normalizeCustomerId($order->customer_id);
            if ($norm !== null) {
                return $norm;
            }
        }
        if (isset($cart->customer_id)) {
            return $this->normalizeCustomerId($cart->customer_id);
        }

        return null;
    }

    private function extractRequestCustomerId(?Request $request): ?string
    {
        if ($request === null) {
            return null;
        }
        if (method_exists($request, 'user')) {
            $user = $request->user();
            if (is_object($user) && isset($user->id)) {
                return $this->normalizeCustomerId($user->id);
            }
        }

        return null;
    }

    private function normalizeCustomerId(mixed $value): ?string
    {
        if (is_int($value) && $value > 0) {
            return (string) $value;
        }
        if (is_string($value) && trim($value) !== '') {
            return trim($value);
        }

        return null;
    }

    private function readRequestInput(Request $request, string $key): mixed
    {
        if (method_exists($request, 'input')) {
            $val = $request->input($key);
            if ($val !== null) {
                return $val;
            }
        }

        $rawContent = $request->getContent();
        if (is_string($rawContent) && trim($rawContent) !== '') {
            try {
                $decoded = json_decode($rawContent, true, Constants::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
                if (is_array($decoded) && array_key_exists($key, $decoded)) {
                    return $decoded[$key];
                }
            } catch (\JsonException) {
                // Ignore non-JSON bodies
            }
        }

        return $request->query($key);
    }
}
