<?php

declare(strict_types=1);

namespace Paymos\Bagisto\Http\Controllers;

require_once dirname(__DIR__, 2) . '/Internal/Autoloader.php';

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Paymos\Bagisto\Internal\Autoloader;
use Paymos\Bagisto\Internal\CallbackProcessor;
use Paymos\Bagisto\Internal\CheckoutService;
use Paymos\Bagisto\Internal\Config;
use Paymos\Bagisto\Internal\ConnectHandler;
use Paymos\Bagisto\Internal\CredentialStore;
use Paymos\Bagisto\Internal\DbDriverInterface;
use Paymos\Bagisto\Internal\PdoDbDriver;
use Paymos\Bagisto\Internal\PdoEventStore;
use Paymos\Bagisto\Internal\Reconciler;
use Paymos\Bagisto\Internal\RefundAdapter;
use Paymos\Bagisto\Internal\RefundIntentStore;
use Paymos\Bagisto\Internal\SnapshotStore;
use Paymos\Bagisto\Internal\Translation;
use Paymos\Bagisto\Providers\PaymosServiceProvider;
use Paymos\Client;
use Paymos\Http\TransportInterface;
use Paymos\Plugin\AmountGuard;
use Paymos\Plugin\EnvironmentGuard;
use Paymos\Plugin\RefundStates;
use Paymos\Webhook\WebhookEvent;
use Webkul\Checkout\Facades\Cart;
use Webkul\Sales\Repositories\InvoiceRepository;
use Webkul\Sales\Repositories\OrderRepository;

/**
 * Bagisto 2.x storefront, webhook, Connect, and Refunds controller backed by paymos/php-sdk.
 */
final class PaymosController
{
    public const CALLBACK_PATH = '/paymos/webhook';

    private ?OrderRepository $orderRepository;
    private ?InvoiceRepository $invoiceRepository;
    private ?DbDriverInterface $dbDriver;
    private ?TransportInterface $transport;

    /** @var array<string, mixed>|null */
    private ?array $configOverride;

    /** @var callable|null */
    private $clock;

    /** @var callable|null */
    private $logger = null;

    /** @var callable|null */
    private $keyProvider = null;

    /** @var callable|null */
    private $previousKeysProvider = null;

    /** @var callable|null */
    private $refundNativeHandler = null;

    /** @var callable|null */
    private $adminAuthorizer = null;

    /** @var callable|null */
    private $csrfVerifier = null;

    private ?string $sourceUrlOverride = null;
    private ?string $connectBaseUrlOverride = null;
    private ?string $localeOverride = null;

    /** @var list<array{platform_ref: string, note: string, context: array<string, mixed>}> */
    private array $recordedNotes = [];

    /**
     * @param array<string, mixed>|null $configOverride
     * @param callable(): int|null      $clock
     */
    public function __construct(
        ?OrderRepository $orderRepository = null,
        ?InvoiceRepository $invoiceRepository = null,
        ?DbDriverInterface $dbDriver = null,
        ?TransportInterface $transport = null,
        ?array $configOverride = null,
        ?callable $clock = null
    ) {
        Autoloader::register();
        $this->orderRepository = $orderRepository;
        $this->invoiceRepository = $invoiceRepository;
        $this->dbDriver = $dbDriver;
        $this->transport = $transport;
        $this->configOverride = $configOverride;
        $this->clock = $clock;
    }

    /**
     * Create a Bagisto order from the active cart, open a Paymos Hosted Checkout invoice
     * through CheckoutService, deactivate the cart on success, and redirect to payment_url.
     */
    public function redirect(?Request $request = null): RedirectResponse|Response
    {
        $locale = $this->resolveLocale();
        $cart = class_exists(Cart::class) ? Cart::getCart() : null;
        if (!is_object($cart)) {
            return $this->respondJson(400, [
                'error' => 'empty_cart',
                'message' => Translation::text('payment_cannot_be_used', $locale),
            ]);
        }

        $currency = strtoupper(trim((string) ($cart->cart_currency_code ?? ($cart->base_currency_code ?? ''))));
        $rawTotal = $cart->grand_total ?? ($cart->base_grand_total ?? 0);
        $formattedAmount = AmountGuard::normalizeDecimal(self::normalizeMoney($rawTotal));
        if ($currency === '' || $formattedAmount === null || $formattedAmount === '0' || $formattedAmount[0] === '-') {
            return $this->respondJson(400, [
                'error' => 'invalid_cart_amount',
                'message' => Translation::text('payment_cannot_be_used', $locale),
            ]);
        }

        try {
            $config = $this->loadActiveConfig();
        } catch (\Throwable $e) {
            return $this->respondJson(400, [
                'error' => 'not_connected',
                'message' => Translation::text('payment_unavailable', $locale),
            ]);
        }

        $order = $this->createOrderFromCart($cart);
        $orderId = is_object($order) && isset($order->id) && is_scalar($order->id)
            ? trim((string) $order->id)
            : '';
        if ($orderId === '') {
            return $this->respondJson(500, [
                'error' => 'order_creation_failed',
                'message' => Translation::text('payment_unavailable', $locale),
            ]);
        }

        $clientId = $this->extractOwnerCustomerId($cart, $order, $request);
        $items = (isset($cart->items) && is_iterable($cart->items))
            ? $cart->items
            : ((isset($order->items) && is_iterable($order->items)) ? $order->items : []);

        try {
            $checkout = new CheckoutService(
                $config,
                $this->makeSnapshotStore(),
                $this->makeClientFactory(),
                $this->resolveClock(),
                $this->resolveLogger()
            );

            $result = $checkout->createCheckout([
                'platform_ref' => $orderId,
                'amount' => $formattedAmount,
                'invoice_total' => $formattedAmount,
                'currency' => $currency,
                'client_id' => $clientId,
                'items' => $items,
                'locale' => $locale,
            ]);
        } catch (\Throwable $e) {
            ($this->resolveLogger())('warning', 'Paymos checkout failed: ' . Config::redactSecrets($e->getMessage()), [
                'order_id' => $orderId,
            ]);

            return $this->respondJson(502, [
                'error' => 'checkout_failed',
                'message' => CheckoutService::safeFailureMessage($e, $locale),
            ]);
        }

        if (class_exists(Cart::class) && method_exists(Cart::class, 'deActivateCart')) {
            Cart::deActivateCart();
        }

        return new RedirectResponse($result['payment_url'], 302, [
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Handle signed Paymos webhooks on POST /paymos/webhook via CallbackProcessor.
     */
    public function webhook(?Request $request = null): Response
    {
        $method = $request !== null
            ? strtoupper($request->getMethod())
            : strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'POST'));

        if ($method !== 'POST') {
            return $this->respondJson(405, ['error' => 'method_not_allowed']);
        }

        $maxBytes = 1048576;
        $rawBody = $request !== null
            ? (string) $request->getContent()
            : (string) file_get_contents('php://input', false, null, 0, $maxBytes + 1);
        if (strlen($rawBody) > $maxBytes) {
            return $this->respondJson(413, ['error' => 'payload_too_large']);
        }

        try {
            $config = $this->loadWebhookConfig();
        } catch (\Throwable $e) {
            return $this->respondJson(500, ['error' => 'configuration_error']);
        }

        $signatureHeader = $this->extractWebhookSignature($request);

        $processor = $this->makeCallbackProcessor($config);
        $result = $processor->handle(
            $rawBody,
            $signatureHeader,
            $this->makeOrderLoader(),
            $this->makePaymentApplier(),
            $this->makeNoteRecorder(),
            ($this->resolveClock())()
        );

        return $this->respondJson($result['status'], $result['body']);
    }

    /**
     * Safe return URL handler (/paymos/success).
     * Never marks orders paid from browser query parameters; settlement occurs only via signed webhooks or Reconciler.
     */
    public function success(?Request $request = null): RedirectResponse
    {
        $target = function_exists('route') ? (string) \route('shop.checkout.onepage.success') : '/checkout/onepage/success';

        return new RedirectResponse($target, 302, ['Cache-Control' => 'no-store']);
    }

    /**
     * Safe cancel return handler (/paymos/cancel).
     * Never cancels or mutates orders from unauthenticated browser parameters.
     */
    public function cancel(?Request $request = null): RedirectResponse
    {
        $target = function_exists('route') ? (string) \route('shop.checkout.cart.index') : '/checkout/cart';

        return new RedirectResponse($target, 302, ['Cache-Control' => 'no-store']);
    }

    /**
     * Protected admin route: GET /admin/paymos/connect
     */
    public function connectStatus(?Request $request = null): Response
    {
        $req = $request ?? $this->resolveCurrentRequest();
        $authError = $this->enforceAdminRouteAuth($req, false);
        if ($authError !== null) {
            return $authError;
        }

        $locale = $this->resolveLocale();
        $mode = $this->resolveModeSetting();
        $credentials = [];
        try {
            $credentials = $this->makeCredentialStore()->loadCredentials();
        } catch (\Throwable $e) {
            $credentials = [];
        }

        $environments = array_values(array_keys($credentials));
        $connected = $environments !== [];
        $webhookUrl = function_exists('route') ? (string) \route('paymos.webhook') : self::CALLBACK_PATH;

        return $this->respondJson(200, [
            'connected' => $connected,
            'mode' => $mode,
            'environments' => $environments,
            'webhook_url' => $webhookUrl,
            'labels' => Translation::all($locale),
        ]);
    }

    /**
     * Protected admin + CSRF route: POST /admin/paymos/connect/start
     */
    public function connectStart(?Request $request = null): Response
    {
        $req = $request ?? $this->resolveCurrentRequest();
        $authError = $this->enforceAdminRouteAuth($req, true);
        if ($authError !== null) {
            return $authError;
        }

        try {
            $handler = new ConnectHandler(
                $this->makeCredentialStore(),
                $this->resolveTransport(),
                static function (): void {
                },
                $this->resolveConnectBaseUrl()
            );
            $sourceUrl = $this->resolveSourceUrl($req);
            $returnUrl = $this->requestString($req, 'return_url');
            $data = $handler->start($sourceUrl, $returnUrl);

            return $this->respondJson(200, $data);
        } catch (\InvalidArgumentException $e) {
            return $this->respondJson(400, [
                'error' => Translation::text('connect_https_required', $this->resolveLocale()),
            ]);
        } catch (\Throwable $e) {
            return $this->respondJson(400, [
                'error' => Translation::text('connect_failed', $this->resolveLocale()),
            ]);
        }
    }

    /**
     * Protected admin + CSRF route: POST /admin/paymos/connect/poll
     */
    public function connectPoll(?Request $request = null): Response
    {
        $req = $request ?? $this->resolveCurrentRequest();
        $authError = $this->enforceAdminRouteAuth($req, true);
        if ($authError !== null) {
            return $authError;
        }

        try {
            $handler = new ConnectHandler(
                $this->makeCredentialStore(),
                $this->resolveTransport(),
                static function (): void {
                },
                $this->resolveConnectBaseUrl()
            );
            $sourceUrl = $this->resolveSourceUrl($req);
            $data = $handler->poll($sourceUrl);

            return $this->respondJson(200, $data);
        } catch (\InvalidArgumentException $e) {
            return $this->respondJson(400, [
                'error' => Translation::text('connect_https_required', $this->resolveLocale()),
            ]);
        } catch (\RuntimeException $e) {
            return $this->respondJson(400, [
                'error' => $this->connectErrorMessage($e, $this->resolveLocale()),
            ]);
        } catch (\Throwable $e) {
            return $this->respondJson(400, [
                'error' => Translation::text('connect_failed', $this->resolveLocale()),
            ]);
        }
    }

    /**
     * Protected admin + CSRF route: POST /admin/paymos/connect/disconnect
     */
    public function connectDisconnect(?Request $request = null): Response
    {
        $req = $request ?? $this->resolveCurrentRequest();
        $authError = $this->enforceAdminRouteAuth($req, true);
        if ($authError !== null) {
            return $authError;
        }

        try {
            $this->makeCredentialStore()->clearCredentials();

            return $this->respondJson(200, ['status' => 'disconnected']);
        } catch (\Throwable $e) {
            return $this->respondJson(500, [
                'error' => Translation::text('connect_failed', $this->resolveLocale()),
            ]);
        }
    }

    /**
     * Protected admin route: GET /admin/paymos/refunds/{orderId}
     */
    public function refundPanel(Request $request, int|string $orderId): Response
    {
        $authError = $this->enforceAdminRouteAuth($request, false);
        if ($authError !== null) {
            return $authError;
        }

        try {
            $config = $this->loadWebhookConfig();
            $adapter = $this->makeRefundAdapter($config, static function (): void {
            });
            $panel = $adapter->panel($orderId, $this->resolveLocale());

            return $this->respondJson(200, $panel);
        } catch (\Throwable $e) {
            return $this->respondJson(400, [
                'message' => Translation::text('refund_failed', $this->resolveLocale()),
                'reason' => Config::redactSecrets($e->getMessage()),
            ]);
        }
    }

    /**
     * Protected admin + CSRF route: POST /admin/paymos/refunds/submit
     */
    public function refundSubmit(Request $request): Response
    {
        $authError = $this->enforceAdminRouteAuth($request, true);
        if ($authError !== null) {
            return $authError;
        }

        try {
            $config = $this->loadWebhookConfig();
            $adapter = $this->makeRefundAdapter($config, static function (): void {
            });
            $input = $this->extractRequestPayload($request);
            $intent = $adapter->submit($input);

            return $this->respondJson(200, [
                'operation_id' => $intent->operationId(),
                'withdrawal_id' => $intent->withdrawalId(),
                'cash_state' => $intent->cashState(),
                'projection_state' => $intent->projectionState(),
                'review_reason' => $intent->toArray()['review_reason'],
            ]);
        } catch (\Throwable $e) {
            $reason = Config::redactSecrets($e->getMessage());
            $locale = $this->resolveLocale();
            $message = Translation::text('refund_failed', $locale);
            if ($reason === 'refund_reconnect_required') {
                $message .= ' ' . Translation::text('refund_reconnect_hint', $locale);
            }

            return $this->respondJson(409, [
                'message' => $message,
                'reason' => $reason,
            ]);
        }
    }

    /**
     * Protected admin + CSRF route: POST /admin/paymos/refunds/check
     */
    public function refundCheck(Request $request): Response
    {
        $authError = $this->enforceAdminRouteAuth($request, true);
        if ($authError !== null) {
            return $authError;
        }

        try {
            $operationId = $this->requestString($request, 'operation_id');
            if ($operationId === '') {
                return $this->respondJson(400, ['message' => 'operation_id is required.']);
            }
            $config = $this->loadWebhookConfig();
            $adapter = $this->makeRefundAdapter($config, static function (): void {
            });
            $action = $adapter->reconcile($operationId);

            return $this->respondJson(200, ['ok' => true, 'action' => $action]);
        } catch (\Throwable $e) {
            return $this->respondJson(409, [
                'message' => Translation::text('refund_failed', $this->resolveLocale()),
                'reason' => Config::redactSecrets($e->getMessage()),
            ]);
        }
    }

    /**
     * Execute 10-minute scheduled invoice + refund reconciliation.
     *
     * @return array{invoices: int, refunds: int}
     */
    public function runScheduledReconciliation(bool $force = false): array
    {
        $config = $this->loadWebhookConfig();
        $credentialStore = $this->makeCredentialStore();
        $snapshots = $this->makeSnapshotStore();
        $processor = $this->makeCallbackProcessor($config);

        $reconciler = new Reconciler(
            $config,
            $credentialStore,
            $snapshots,
            $processor,
            $this->makeClientFactory(),
            $this->resolveClock(),
            $this->resolveLogger()
        );

        $invoicesApplied = $reconciler->run(
            $this->makeOrderLoader(),
            $this->makePaymentApplier(),
            $this->makeNoteRecorder(),
            $force
        );

        $refundAdapter = $this->makeRefundAdapter($config, static function (): void {
        });
        $refundsChecked = $refundAdapter->run(($this->resolveClock())());

        return [
            'invoices' => $invoicesApplied,
            'refunds' => $refundsChecked,
        ];
    }

    public function setDbDriver(DbDriverInterface $dbDriver): self
    {
        $this->dbDriver = $dbDriver;

        return $this;
    }

    public function setTransport(TransportInterface $transport): self
    {
        $this->transport = $transport;

        return $this;
    }

    public function setClock(callable $clock): self
    {
        $this->clock = $clock;

        return $this;
    }

    public function setLogger(callable $logger): self
    {
        $this->logger = $logger;

        return $this;
    }

    public function setKeyProvider(callable $keyProvider): self
    {
        $this->keyProvider = $keyProvider;

        return $this;
    }

    public function setPreviousKeysProvider(callable $previousKeysProvider): self
    {
        $this->previousKeysProvider = $previousKeysProvider;

        return $this;
    }

    public function setRefundNativeHandler(callable $handler): self
    {
        $this->refundNativeHandler = $handler;

        return $this;
    }

    public function setAdminAuthorizer(callable $authorizer): self
    {
        $this->adminAuthorizer = $authorizer;

        return $this;
    }

    public function setCsrfVerifier(callable $verifier): self
    {
        $this->csrfVerifier = $verifier;

        return $this;
    }

    public function setSourceUrlOverride(?string $sourceUrl): self
    {
        $this->sourceUrlOverride = $sourceUrl;

        return $this;
    }

    public function setConnectBaseUrlOverride(?string $connectBaseUrl): self
    {
        $this->connectBaseUrlOverride = $connectBaseUrl;

        return $this;
    }

    public function setLocaleOverride(?string $locale): self
    {
        $this->localeOverride = $locale;

        return $this;
    }

    /**
     * @return list<array{platform_ref: string, note: string, context: array<string, mixed>}>
     */
    public function getRecordedNotes(): array
    {
        return $this->recordedNotes;
    }

    public function getCredentialStore(): CredentialStore
    {
        return $this->makeCredentialStore();
    }

    public function getSnapshotStore(): SnapshotStore
    {
        return $this->makeSnapshotStore();
    }

    public function getRefundIntentStore(): RefundIntentStore
    {
        return $this->makeRefundIntentStore();
    }

    private function loadActiveConfig(): Config
    {
        $settings = ['mode' => $this->resolveModeSetting()];
        $credentials = $this->makeCredentialStore()->loadCredentials();

        return Config::fromSettings($settings, $credentials);
    }

    private function loadWebhookConfig(): Config
    {
        $settings = ['mode' => $this->resolveModeSetting()];
        $credentials = $this->makeCredentialStore()->loadCredentials();

        return Config::forWebhook($settings, $credentials);
    }

    private function resolveModeSetting(): string
    {
        $raw = $this->readConfigValue('mode');
        if (!is_scalar($raw) || trim((string) $raw) === '') {
            return Config::ENV_SANDBOX;
        }

        return strtolower(trim((string) $raw));
    }

    private function makeCredentialStore(): CredentialStore
    {
        return new CredentialStore(
            $this->resolveDbDriver(),
            $this->keyProvider,
            $this->resolveClock(),
            $this->previousKeysProvider
        );
    }

    private function makeSnapshotStore(): SnapshotStore
    {
        return new SnapshotStore(
            $this->resolveDbDriver(),
            $this->resolveClock()
        );
    }

    private function makeRefundIntentStore(): RefundIntentStore
    {
        return new RefundIntentStore(
            $this->resolveDbDriver(),
            $this->makeCredentialStore(),
            $this->resolveClock()
        );
    }

    private function makeCallbackProcessor(Config $config): CallbackProcessor
    {
        $eventStore = new PdoEventStore($this->resolveDbDriver(), $this->resolveClock());
        $refundHandler = function (WebhookEvent $event, string $environment) use ($config): void {
            $adapter = $this->makeRefundAdapter($config, static function (): void {
            });
            $adapter->callback($event, $environment);
        };

        return new CallbackProcessor(
            $config,
            $this->makeSnapshotStore(),
            $eventStore,
            $this->makeClientFactory(),
            $refundHandler,
            $this->resolveLogger()
        );
    }

    private function makeRefundAdapter(Config $config, callable $authorize): RefundAdapter
    {
        return new RefundAdapter(
            $config,
            $this->makeCredentialStore(),
            $this->makeSnapshotStore(),
            $this->makeRefundIntentStore(),
            $this->makeClientFactory(),
            $this->refundNativeHandler ?: $this->makeBagistoRefundNativeHandler($config),
            $authorize,
            $this->resolveClock(),
            $this->resolveLogger()
        );
    }

    /**
     * @return callable(string, array<string, mixed>): array<string, mixed>
     */
    private function makeBagistoRefundNativeHandler(Config $config): callable
    {
        return function (string $command, array $input) use ($config): array {
            $orderId = trim((string) ($input['order_id'] ?? ($input['invoice_id'] ?? '')));

            if ($command === 'snapshot') {
                return $this->loadBagistoRefundSnapshot(
                    $config,
                    $orderId,
                    isset($input['paymos_invoice_id']) && is_string($input['paymos_invoice_id']) ? trim($input['paymos_invoice_id']) : null,
                    isset($input['environment']) && is_string($input['environment']) ? trim($input['environment']) : null
                );
            }

            if ($command === 'refundLocally') {
                $markerId = trim((string) ($input['marker_id'] ?? ('paymos_refund_' . ($input['withdrawal_id'] ?? ''))));
                $amount = (string) ($input['amount'] ?? '');
                $currency = (string) ($input['currency'] ?? '');
                if ($this->orderRepository !== null && $orderId !== '') {
                    $order = $this->orderRepository->find($orderId);
                    if (is_object($order)) {
                        if (method_exists($this->orderRepository, 'updateOrderStatus')) {
                            $this->orderRepository->updateOrderStatus($order, 'closed');
                        }
                        if (method_exists($this->orderRepository, 'addComment')) {
                            $this->orderRepository->addComment(
                                $order->id ?? $orderId,
                                'Paymos full refund completed (' . $amount . ' ' . $currency . ', ref ' . $markerId . ').'
                            );
                        }
                    }
                }
                return ['ok' => true];
            }

            if ($command === 'recordOverpaymentNote') {
                $note = 'Paymos overpayment refund completed: '
                    . (string) ($input['amount'] ?? '') . ' ' . (string) ($input['asset'] ?? '')
                    . ' (withdrawal ' . (string) ($input['withdrawal_id'] ?? '') . '). Order remains paid.';
                $this->recordOrderNote($orderId, $note, ['kind' => 'overpayment_refund']);
                return ['ok' => true];
            }

            if ($command === 'recordUnrecordedRefundNote') {
                $note = 'Paymos refund completed for unrecorded/duplicate payment ('
                    . (string) ($input['crypto_amount'] ?? '') . ' ' . (string) ($input['asset'] ?? '')
                    . ', withdrawal ' . (string) ($input['withdrawal_id'] ?? '') . '). Bagisto order ledger left untouched.';
                $this->recordOrderNote($orderId, $note, ['kind' => 'unrecorded_refund']);
                return ['ok' => true];
            }

            throw new \RuntimeException('refund_native_command_unknown');
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function loadBagistoRefundSnapshot(
        Config $config,
        string $orderId,
        ?string $paymosInvoiceId = null,
        ?string $environment = null
    ): array {
        $snapshots = $this->makeSnapshotStore();
        $paidSnapshots = $snapshots->findPaidByPlatformRef($orderId);
        if ($paidSnapshots === []) {
            throw new \RuntimeException('refund_payment_mapping_missing');
        }

        $wantedInvoiceId = ($paymosInvoiceId !== null && trim($paymosInvoiceId) !== '') ? trim($paymosInvoiceId) : null;
        $wantedEnv = ($environment !== null && trim($environment) !== '') ? EnvironmentGuard::normalize($environment) : null;

        if ($wantedInvoiceId !== null || $wantedEnv !== null) {
            $mapping = null;
            foreach ($paidSnapshots as $candidate) {
                if ($wantedInvoiceId !== null && (string) ($candidate['paymos_invoice_id'] ?? '') !== $wantedInvoiceId) {
                    continue;
                }
                if ($wantedEnv !== null && EnvironmentGuard::normalize($candidate['environment'] ?? '') !== $wantedEnv) {
                    continue;
                }
                $mapping = $candidate;
                break;
            }
            if ($mapping === null) {
                throw new \RuntimeException('refund_payment_mapping_missing');
            }
        } else {
            $activeEnv = EnvironmentGuard::normalize($config->environment());
            $mapping = $paidSnapshots[0];
            if ($activeEnv !== '') {
                foreach ($paidSnapshots as $candidate) {
                    if (EnvironmentGuard::normalize($candidate['environment'] ?? '') === $activeEnv) {
                        $mapping = $candidate;
                        break;
                    }
                }
            }
        }

        $markers = $snapshots->readRefundMarkers($mapping);
        $alreadyRefunded = false;
        foreach ($markers as $marker) {
            if (is_array($marker) && ($marker['mode'] ?? '') === RefundStates::FULL) {
                $alreadyRefunded = true;
                break;
            }
        }

        $orderObj = $this->orderRepository !== null ? $this->orderRepository->find($orderId) : null;
        if ($this->orderRepository !== null && !is_object($orderObj)) {
            throw new \RuntimeException('refund_payment_mapping_missing');
        }

        $orderStatus = is_object($orderObj) && isset($orderObj->status) && is_scalar($orderObj->status)
            ? strtolower(trim((string) $orderObj->status))
            : 'processing';
        $orderAmount = is_object($orderObj) && isset($orderObj->grand_total)
            ? self::normalizeMoney($orderObj->grand_total)
            : self::normalizeMoney($mapping['amount'] ?? '');
        $orderCurrency = is_object($orderObj) && isset($orderObj->order_currency_code) && is_scalar($orderObj->order_currency_code)
            ? strtoupper(trim((string) $orderObj->order_currency_code))
            : strtoupper(trim((string) ($mapping['currency'] ?? '')));

        if ($orderStatus === 'closed') {
            $alreadyRefunded = true;
        }

        $txId = trim((string) ($mapping['transaction_id'] ?? ''));

        return [
            'order' => [
                'id' => $orderId,
                'status' => $orderStatus,
                'amount' => $orderAmount,
                'currency' => $orderCurrency,
            ],
            'order_object' => $orderObj,
            'mapping' => $mapping,
            'transaction' => $txId !== '' ? [
                'order_id' => $orderId,
                'transaction_id' => $txId,
                'amount' => $orderAmount,
                'currency' => $orderCurrency,
            ] : null,
            'unrecorded_paymos_payment' => false,
            'transaction_refunded' => $alreadyRefunded,
        ];
    }

    /**
     * @return callable(string): (?array{id: string, amount: string, total?: string, currency: string, status?: string, is_paid: bool, transaction_ids?: list<string>})
     */
    private function makeOrderLoader(): callable
    {
        return function (string $platformRef): ?array {
            if ($this->orderRepository === null) {
                $snap = $this->makeSnapshotStore()->findLatestForPlatformRef($platformRef);
                if ($snap === null) {
                    return null;
                }
                return [
                    'id' => $platformRef,
                    'amount' => (string) ($snap['amount'] ?? ''),
                    'currency' => strtoupper(trim((string) ($snap['currency'] ?? ''))),
                    'status' => 'pending',
                    'is_paid' => false,
                    'transaction_ids' => [],
                ];
            }

            $order = $this->orderRepository->find($platformRef);
            if (!is_object($order)) {
                return null;
            }

            $status = isset($order->status) && is_scalar($order->status)
                ? strtolower(trim((string) $order->status))
                : 'pending';
            $isPaid = in_array($status, ['processing', 'completed', 'paid'], true)
                || (isset($order->invoiced) && $order->invoiced === true);
            $amount = self::normalizeMoney($order->grand_total ?? ($order->base_grand_total ?? ''));
            $currency = strtoupper(trim((string) ($order->order_currency_code ?? ($order->base_currency_code ?? ''))));
            $txIds = [];
            if (isset($order->paymos_transaction_ids) && is_array($order->paymos_transaction_ids)) {
                foreach ($order->paymos_transaction_ids as $tid) {
                    if (is_scalar($tid) && trim((string) $tid) !== '') {
                        $txIds[] = trim((string) $tid);
                    }
                }
            }

            return [
                'id' => (string) ($order->id ?? $platformRef),
                'amount' => $amount,
                'total' => $amount,
                'currency' => $currency,
                'status' => $status,
                'is_paid' => $isPaid,
                'transaction_ids' => $txIds,
            ];
        };
    }

    /**
     * @return callable(string, string, string, array<string, mixed>): void
     */
    private function makePaymentApplier(): callable
    {
        return function (string $platformRef, string $amount, string $transactionId, array $eventData): void {
            if ($this->orderRepository === null) {
                return;
            }

            $order = $this->orderRepository->find($platformRef);
            if (!is_object($order)) {
                throw new \RuntimeException('Bagisto order was not found: ' . $platformRef);
            }

            if ($this->invoiceRepository !== null && method_exists($order, 'canInvoice') && $order->canInvoice()) {
                $this->invoiceRepository->create($this->prepareInvoiceData($order));
            }

            if (method_exists($this->orderRepository, 'updateOrderStatus')) {
                $this->orderRepository->updateOrderStatus($order, 'processing');
            }

            if (property_exists($order, 'paymos_transaction_ids') && is_array($order->paymos_transaction_ids)) {
                $order->paymos_transaction_ids[] = $transactionId;
            }

            $note = 'Paymos payment confirmed (' . $amount . ', tx: ' . Config::redactSecrets($transactionId) . ').';
            if (method_exists($this->orderRepository, 'addComment')) {
                $this->orderRepository->addComment($order->id ?? $platformRef, $note);
            }
        };
    }

    /**
     * @return callable(string, string, array<string, mixed>): void
     */
    private function makeNoteRecorder(): callable
    {
        return function (string $platformRef, string $note, array $context = []): void {
            $this->recordOrderNote($platformRef, $note, $context);
        };
    }

    /**
     * @param array<string, mixed> $context
     */
    private function recordOrderNote(string $platformRef, string $note, array $context = []): void
    {
        $safeNote = Config::redactSecrets($note);
        $this->recordedNotes[] = [
            'platform_ref' => $platformRef,
            'note' => $safeNote,
            'context' => $context,
        ];

        if ($this->orderRepository !== null && $platformRef !== '' && method_exists($this->orderRepository, 'addComment')) {
            $order = $this->orderRepository->find($platformRef);
            if (is_object($order)) {
                $this->orderRepository->addComment($order->id ?? $platformRef, $safeNote);
            }
        }

        ($this->resolveLogger())(
            isset($context['severity']) && is_string($context['severity']) ? $context['severity'] : 'info',
            $safeNote,
            array_merge(['order_id' => $platformRef], $context)
        );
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
            'invoice' => [
                'items' => $items,
            ],
        ];
    }

    private function createOrderFromCart(object $cart): object
    {
        if ($this->orderRepository !== null) {
            if (method_exists($cart, 'toOrderPayload')) {
                $payload = $cart->toOrderPayload();
            } elseif (class_exists(\Webkul\Sales\Transformers\OrderResource::class)) {
                $payload = (new \Webkul\Sales\Transformers\OrderResource($cart))->jsonSerialize();
            } else {
                $payload = [
                    'cart_id' => $cart->id ?? null,
                    'grand_total' => $cart->grand_total ?? ($cart->base_grand_total ?? 0),
                    'cart_currency_code' => $cart->cart_currency_code ?? ($cart->base_currency_code ?? 'USD'),
                    'payment_method' => 'paymos',
                    'items' => $cart->items ?? [],
                ];
            }

            return $this->orderRepository->create($payload);
        }

        return (object) [
            'id' => $cart->id ?? 1,
            'increment_id' => 'BAG-' . ($cart->id ?? 1),
        ];
    }

    private function enforceAdminRouteAuth(?Request $request, bool $requireCsrf): ?Response
    {
        if (!$this->isAdminAuthorized($request)) {
            return $this->respondJson(403, [
                'error' => 'forbidden',
                'message' => 'Administrator access is required.',
            ]);
        }

        if ($requireCsrf && !$this->isCsrfValid($request)) {
            return $this->respondJson(419, [
                'error' => 'csrf_token_mismatch',
                'message' => 'CSRF token mismatch.',
            ]);
        }

        return null;
    }

    private function isAdminAuthorized(?Request $request): bool
    {
        if ($this->adminAuthorizer !== null) {
            try {
                $result = ($this->adminAuthorizer)($request);
                return $result !== false;
            } catch (\Throwable $e) {
                return false;
            }
        }

        if (function_exists('auth')) {
            try {
                $guard = \auth('admin');
                if (is_object($guard) && method_exists($guard, 'check') && $guard->check() === true) {
                    return true;
                }
            } catch (\Throwable $e) {
                // Fall through to request user check.
            }
        }

        if ($request !== null && method_exists($request, 'user')) {
            $user = $request->user();
            if (is_object($user)) {
                if (isset($user->is_admin) && $user->is_admin === true) {
                    return true;
                }
                if (isset($user->role_id) && is_numeric($user->role_id) && (int) $user->role_id > 0) {
                    return true;
                }
            }
        }

        return false;
    }

    private function isCsrfValid(?Request $request): bool
    {
        if ($this->csrfVerifier !== null) {
            try {
                return ($this->csrfVerifier)($request) === true;
            } catch (\Throwable $e) {
                return false;
            }
        }

        // Double-check X-CSRF-TOKEN / _token in constant time and fail closed if no session token is available.
        $expected = null;
        if (function_exists('csrf_token')) {
            try {
                $token = \csrf_token();
                if (is_string($token) && trim($token) !== '') {
                    $expected = trim($token);
                }
            } catch (\Throwable $e) {
                $expected = null;
            }
        }
        if ($expected === null && isset($_SESSION) && is_array($_SESSION) && isset($_SESSION['_token']) && is_string($_SESSION['_token']) && trim($_SESSION['_token']) !== '') {
            $expected = trim($_SESSION['_token']);
        }
        if ($expected === null) {
            return false;
        }

        $provided = '';
        if ($request !== null) {
            $headerToken = $request->headers->get('X-CSRF-TOKEN');
            if (is_string($headerToken) && trim($headerToken) !== '') {
                $provided = trim($headerToken);
            } else {
                $inputToken = $request->input('_token');
                if (is_string($inputToken) && trim($inputToken) !== '') {
                    $provided = trim($inputToken);
                }
            }
        }

        return $provided !== '' && hash_equals($expected, $provided);
    }

    private function makeClientFactory(): callable
    {
        $transport = $this->resolveTransport();
        $clock = $this->resolveClock();

        return static function (string $env, Config $cfg) use ($transport, $clock): Client {
            return new Client($cfg->clientConfig($env), $transport, $clock);
        };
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
                        $this->dbDriver = $resolved;
                        return $resolved;
                    }
                }
            } catch (\Throwable $e) {
                // Fall back to PdoDbDriver::fromLaravel().
            }
        }

        $this->dbDriver = PdoDbDriver::fromLaravel();

        return $this->dbDriver;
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

    private function resolveConnectBaseUrl(): string
    {
        if ($this->connectBaseUrlOverride !== null && trim($this->connectBaseUrlOverride) !== '') {
            return rtrim(trim($this->connectBaseUrlOverride), '/');
        }

        return PaymosServiceProvider::resolveConnectBaseUrl();
    }

    private function resolveSourceUrl(?Request $request): string
    {
        if ($this->sourceUrlOverride !== null && trim($this->sourceUrlOverride) !== '') {
            return rtrim(trim($this->sourceUrlOverride), '/');
        }

        if ($request !== null) {
            $explicit = $this->requestString($request, 'source_url');
            if ($explicit !== '') {
                return rtrim($explicit, '/');
            }
        }

        if (function_exists('config')) {
            try {
                $appUrl = \config('app.url');
                if (is_string($appUrl) && trim($appUrl) !== '') {
                    return rtrim(trim($appUrl), '/');
                }
            } catch (\Throwable $e) {
                // Fall through.
            }
        }

        if ($request !== null && method_exists($request, 'getSchemeAndHttpHost')) {
            $host = (string) $request->getSchemeAndHttpHost();
            if (trim($host) !== '') {
                return rtrim(trim($host), '/');
            }
        }

        return '';
    }

    private function resolveLocale(): string
    {
        return Translation::resolveLocale($this->localeOverride);
    }

    private function resolveClock(): callable
    {
        return $this->clock ?: static fn (): int => time();
    }

    private function resolveLogger(): callable
    {
        if ($this->logger !== null) {
            return $this->logger;
        }

        return static function (string $level, string $message, array $context = []): void {
            if (class_exists(\Illuminate\Support\Facades\Log::class) && method_exists(\Illuminate\Support\Facades\Log::class, $level)) {
                \Illuminate\Support\Facades\Log::$level($message, $context);
            }
        };
    }

    private function resolveCurrentRequest(): ?Request
    {
        if (function_exists('request')) {
            $candidate = \request();
            if ($candidate instanceof Request) {
                return $candidate;
            }
        }

        return null;
    }

    private function readConfigValue(string $field): mixed
    {
        if ($this->configOverride !== null && array_key_exists($field, $this->configOverride)) {
            return $this->configOverride[$field];
        }
        if (function_exists('core')) {
            $core = \core();
            if (is_object($core) && method_exists($core, 'getConfigData')) {
                return $core->getConfigData('sales.payment_methods.paymos.' . $field);
            }
        }

        return null;
    }

    private function extractWebhookSignature(?Request $request): string
    {
        if ($request !== null) {
            $sig = $request->headers->get('X-Webhook-Signature');
            if (is_string($sig) && trim($sig) !== '') {
                return trim($sig);
            }
        }

        if (isset($_SERVER['HTTP_X_WEBHOOK_SIGNATURE']) && is_string($_SERVER['HTTP_X_WEBHOOK_SIGNATURE'])) {
            return trim($_SERVER['HTTP_X_WEBHOOK_SIGNATURE']);
        }

        return '';
    }

    /**
     * @return array<string, mixed>
     */
    private function extractRequestPayload(?Request $request): array
    {
        if ($request === null) {
            return [];
        }

        $raw = $request->getContent();
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        if (method_exists($request, 'all')) {
            $all = $request->all();
            if (is_array($all)) {
                return $all;
            }
        }

        $fields = [
            'order_id', 'invoice_id', 'mode', 'request_token', 'amount', 'currency',
            'transaction_id', 'operation_id', 'source_url', 'return_url',
            'address', 'destination_address', 'network', 'parts', 'crypto_amount', 'recipient', 'wallet',
        ];
        $payload = [];
        foreach ($fields as $field) {
            $val = $request->input($field);
            if ($val !== null) {
                $payload[$field] = $val;
            }
        }

        return $payload;
    }

    private function requestString(?Request $request, string $key): string
    {
        if ($request === null) {
            return '';
        }
        $val = $request->input($key);

        return is_scalar($val) ? trim((string) $val) : '';
    }

    private function connectErrorMessage(\RuntimeException $e, string $locale): string
    {
        $raw = Config::redactSecrets($e->getMessage());
        if (str_starts_with($raw, 'Paymos connection failed:') && Translation::isEnglish($locale)) {
            return $raw;
        }

        return Translation::text('connect_failed', $locale);
    }

    private function extractOwnerCustomerId(object $cart, object $order, ?Request $request): ?string
    {
        if ($request !== null && method_exists($request, 'user')) {
            $user = $request->user();
            if (is_object($user) && isset($user->id) && is_scalar($user->id) && trim((string) $user->id) !== '') {
                return trim((string) $user->id);
            }
        }
        if (isset($order->customer_id) && is_scalar($order->customer_id) && trim((string) $order->customer_id) !== '') {
            return trim((string) $order->customer_id);
        }
        if (isset($cart->customer_id) && is_scalar($cart->customer_id) && trim((string) $cart->customer_id) !== '') {
            return trim((string) $cart->customer_id);
        }

        return null;
    }

    private static function normalizeMoney(mixed $value): string
    {
        if (is_float($value)) {
            return is_finite($value) ? number_format($value, 2, '.', '') : '';
        }
        if (is_scalar($value)) {
            return trim((string) $value);
        }

        return '';
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function respondJson(int $status, array $payload): Response
    {
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($body)) {
            $body = '{"error":"encoding_error"}';
        }

        if (!headers_sent()) {
            http_response_code($status);
        }

        return new Response($body, $status, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
