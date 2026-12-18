<?php

declare(strict_types=1);

namespace CMI\Laravel;

use Closure;
use CMI\Api\CMIApiClient;
use CMI\Api\CMIOrderHistoryResult;
use CMI\Api\CMIOrderStatusResult;
use CMI\Api\CMITransactionResult;
use CMI\Api\Http\HttpPost;
use CMI\Exceptions\CMIValidationException;
use CMI\Laravel\Contracts\ValidatesOrder;
use CMI\Laravel\Events\PaymentFailed;
use CMI\Laravel\Events\PaymentSucceeded;
use CMI\Laravel\Http\RequestFields;
use CMI\Standard\CallbackHandler;
use CMI\Standard\CallbackResult;
use CMI\Standard\CMIPaymentGateway;
use CMI\Standard\OrderCheck;
use CMI\Support\Validation;
use CMI\Testing\FakeCmiApi;
use Illuminate\Container\Container as ContainerInstance;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Stringable;

/**
 * What the CMI facade calls: the gateway and API client built from config/cmi.php, the payment
 * redirect, the callback handler and the API shortcuts.
 *
 * It is a singleton, so it keeps nothing that comes from a request: the URLs it signs for CMI are
 * built from config('app.url'), never from the request's Host header, and the services it needs
 * while handling a callback are resolved from the current container (Octane-safe).
 */
class CmiManager
{
    public const URLS = [
        'test' => [
            'gateway' => 'https://testpayment.cmi.co.ma/fim/est3Dgate',
            'api' => 'https://testpayment.cmi.co.ma/fim/api',
        ],
        'production' => [
            'gateway' => 'https://payment.cmi.co.ma/fim/est3Dgate',
            'api' => 'https://payment.cmi.co.ma/fim/api',
        ],
    ];

    private ?CMIPaymentGateway $gateway = null;
    private ?CMIApiClient $api = null;
    private ?CallbackHandler $handler = null;

    /** @var (Closure(CallbackResult): OrderCheck)|null */
    private ?Closure $validateOrder = null;

    public function __construct(
        private readonly Container $app,
    ) {
    }

    // ------------------------------------------------------------------ kits

    /** The Standard kit's gateway, built from config/cmi.php. */
    public function gateway(): CMIPaymentGateway
    {
        if ($this->gateway !== null) {
            return $this->gateway;
        }
        $clientId = $this->config('client_id');
        $storeKey = $this->config('store_key');
        if (!is_scalar($clientId) || (string) $clientId === '' || !is_string($storeKey) || $storeKey === '') {
            throw new CMIValidationException(
                'CMI is not configured: set CMI_CLIENT_ID and CMI_STORE_KEY in your .env file (see config/cmi.php).',
            );
        }

        $gatewayUrl = $this->stringConfig('gateway_url') ?? $this->platformUrl('gateway');
        $callbackUrl = $this->stringConfig('callback_url') ?? $this->routeUrl('cmi.callback');
        if ($callbackUrl !== null && $this->isProduction($gatewayUrl) && !str_starts_with(strtolower($callbackUrl), 'https://')) {
            throw new CMIValidationException(sprintf(
                'The CMI callback URL must be a public https:// URL in production (got "%s"). Set APP_URL to your site\'s https URL, or CMI_CALLBACK_URL.',
                $callbackUrl,
            ));
        }

        return $this->gateway = new CMIPaymentGateway(
            storeKey: $storeKey,
            clientId: is_int($clientId) ? $clientId : (string) $clientId,
            gatewayUrl: $gatewayUrl,
            storetype: $this->stringConfig('storetype') ?? '3d_pay_hosting',
            trantype: $this->stringConfig('trantype') ?? 'PreAuth',
            callbackUrl: $callbackUrl,
            confirmationMode: $this->stringConfig('confirmation_mode'),
            accountType: $this->stringConfig('account_type'),
        );
    }

    /** The API kit's client, built from config/cmi.php ('api'). */
    public function api(): CMIApiClient
    {
        if ($this->api !== null) {
            return $this->api;
        }
        $username = $this->stringConfig('api.username');
        $password = $this->stringConfig('api.password');
        if ($username === null || $password === null) {
            throw new CMIValidationException(
                'The CMI API is not configured: set CMI_API_USERNAME and CMI_API_PASSWORD in your .env file (see config/cmi.php).',
            );
        }
        $clientId = $this->config('client_id');
        $timeout = $this->config('api.timeout', 30);

        return $this->api = new CMIApiClient(
            apiUrl: $this->stringConfig('api.url') ?? $this->platformUrl('api'),
            clientId: is_scalar($clientId) ? (string) $clientId : null,
            username: $username,
            password: $password,
            timeout: is_numeric($timeout) ? (float) $timeout : 30.0,
            http: $this->app->bound(HttpPost::class) ? $this->app->make(HttpPost::class) : null,
        );
    }

    /**
     * Replace CMI's XML API with a fake for your tests (see FakeCmiApi).
     */
    public function fakeApi(?FakeCmiApi $fake = null): FakeCmiApi
    {
        $fake ??= new FakeCmiApi();
        $this->app->instance(HttpPost::class, $fake);
        $this->api = null;

        return $fake;
    }

    // ------------------------------------------------------------------ payment page

    /**
     * The signed fields to post to CMI. Missing okUrl, failUrl and shopUrl default to the
     * package's return routes and your site's home page; currency and lang to config/cmi.php.
     *
     * @param  array<array-key, mixed> $order CMI fields: amount, oid, email, BillToName...
     * @return array<string, string>
     */
    public function paymentParams(array $order): array
    {
        return $this->gateway()->createPaymentParams($this->withDefaults($order));
    }

    /**
     * The response that sends the customer to CMI's payment page: an HTML page that posts the
     * signed form by itself.
     *
     *     return CMI::redirect([
     *         'oid' => $order->reference,
     *         'amount' => $order->total,
     *         'email' => $order->email,
     *         'BillToName' => $order->customer_name,
     *     ]);
     *
     * @param array<array-key, mixed> $order CMI fields
     * @param string|null             $nonce your CSP nonce (default: Vite's nonce, when set)
     */
    public function redirect(array $order, ?string $nonce = null): Response
    {
        return $this->redirectWithParams($this->paymentParams($order), $nonce);
    }

    /**
     * The redirect page for fields you already signed with paymentParams().
     *
     * @param array<string, string> $params
     */
    public function redirectWithParams(array $params, ?string $nonce = null): Response
    {
        $view = $this->stringConfig('redirect_view');
        if ($view !== null) {
            /** @var \Illuminate\Contracts\View\Factory $views */
            $views = $this->app->make('view');
            if (!$views->exists($view)) {
                throw new CMIValidationException(sprintf('The CMI redirect view "%s" (cmi.redirect_view) does not exist.', $view));
            }
            $html = $views->make($view, [
                'action' => $this->gateway()->getGatewayUrl(),
                'fields' => $params,
                'nonce' => $nonce ?? $this->cspNonce(),
            ])->render();
        } else {
            $html = $this->gateway()->generatePaymentForm($params, $nonce ?? $this->cspNonce());
        }

        return new Response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            // The page holds a signed payment form: never cache it.
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    // ------------------------------------------------------------------ callback

    /**
     * Verify a callback or a customer return from CMI: check its HASH and read it. Give the
     * request itself (its raw body is read) or the fields as received.
     *
     * @param Request|array<array-key, mixed> $input
     */
    public function verify(Request|array $input): CallbackResult
    {
        return $this->gateway()->verifyCallback($input instanceof Request ? RequestFields::from($input) : $input);
    }

    /**
     * Register the order check run before CMI is answered (instead of config('cmi.validate_order')).
     * It checks the order and records the payment, then returns OrderCheck::Accepted (or true),
     * OrderCheck::AlreadyPaid for a payment it recorded before, or OrderCheck::Refused (or false).
     * See CMI\Laravel\Contracts\ValidatesOrder for the recommended implementation.
     *
     * @param (callable(CallbackResult): (bool|OrderCheck))|class-string<ValidatesOrder>|null $callback
     */
    public function validateOrderUsing(callable|string|null $callback): void
    {
        if ($callback === null) {
            $this->validateOrder = null;
        } elseif (is_string($callback) && !is_callable($callback)) {
            $this->validateOrder = fn (CallbackResult $result): OrderCheck => OrderCheck::of($this->resolveValidator($callback)->validate($result));
        } else {
            // Only true or OrderCheck::Accepted / AlreadyPaid accept the payment, as in the callback handler.
            $this->validateOrder = static fn (CallbackResult $result): OrderCheck => OrderCheck::of($callback($result));
        }
        $this->handler = null;
    }

    /** Whether an order check is registered (validateOrderUsing() or config('cmi.validate_order')). */
    public function hasOrderCheck(): bool
    {
        return $this->orderCheck() !== null;
    }

    /**
     * The callback handler used by the package's callback route: your order check before the
     * answer, then the PaymentSucceeded / PaymentFailed events.
     */
    public function callbackHandler(): CallbackHandler
    {
        if ($this->handler !== null) {
            return $this->handler;
        }
        // The dispatcher is resolved when the event is sent, from the current container.
        $dispatch = fn (object $event) => $this->container()->make(Dispatcher::class)->dispatch($event);

        // Without an order check, authentic approved callbacks are accepted (the handler logs a
        // warning): a merchant may have no order to check, such as a donation page or a payment link.
        return $this->handler = $this->gateway()->createCallbackHandler(
            validateOrder: $this->orderCheck(),
            onSuccess: static fn (CallbackResult $result) => $dispatch(new PaymentSucceeded($result)),
            onFailure: static fn (CallbackResult $result) => $dispatch(new PaymentFailed($result)),
            successResponse: $this->callbackResponse('success', ''),
            failureResponse: $this->callbackResponse('failure', 'FAILURE'),
            declinedResponse: $this->callbackResponse('declined', 'APPROVED'),
            supportGetMethod: (bool) $this->config('support_get_method', false),
        );
    }

    // ------------------------------------------------------------------ API shortcuts

    /** Capture a pre-authorized order, fully (no amount) or partly. */
    public function postAuth(string $orderId, int|float|string|Stringable|null $amount = null): CMITransactionResult
    {
        return $this->api()->postAuth($orderId, $amount);
    }

    /** Refund a captured order, fully (no amount) or partly. */
    public function refund(string $orderId, int|float|string|Stringable|null $amount = null, ?string $currency = null): CMITransactionResult
    {
        return $this->api()->refund($orderId, $amount, $currency);
    }

    /** Cancel an order's pre-authorization, capture, sale or refund. */
    public function void(string $orderId): CMITransactionResult
    {
        return $this->api()->void($orderId);
    }

    /** The order's status at CMI (e.g. when the callback never arrived). */
    public function orderStatus(string $orderId): CMIOrderStatusResult
    {
        return $this->api()->orderStatus($orderId);
    }

    /** Every transaction of the order at CMI. */
    public function orderHistory(string $orderId): CMIOrderHistoryResult
    {
        return $this->api()->orderHistory($orderId);
    }

    /** Forget the gateway and API client built from the config (after changing it at runtime). */
    public function flush(): void
    {
        $this->gateway = null;
        $this->api = null;
        $this->handler = null;
    }

    // ------------------------------------------------------------------ helpers

    /**
     * @param  array<array-key, mixed> $order
     * @return array<array-key, mixed>
     */
    private function withDefaults(array $order): array
    {
        $given = array_change_key_case(array_filter($order, static fn (mixed $v): bool => $v !== null), CASE_LOWER);
        $defaults = [
            'okUrl' => fn (): ?string => $this->routeUrl('cmi.return.ok'),
            'failUrl' => fn (): ?string => $this->routeUrl('cmi.return.fail'),
            'shopUrl' => fn (): string => $this->appUrl(),
            'currency' => fn (): ?string => $this->stringConfig('currency'),
            'lang' => fn (): ?string => $this->stringConfig('lang'),
        ];
        foreach ($defaults as $field => $default) {
            if (!array_key_exists(strtolower($field), $given)) {
                $value = $default();
                if ($value !== null) {
                    $order[$field] = $value;
                }
            }
        }

        return $order;
    }

    /**
     * A custom answer to CMI's callback (config('cmi.callback_responses')), or CMI's standard one
     * when it is null. A string is used as it is.
     */
    private function callbackResponse(string $kind, string $default): string
    {
        $value = $this->config('callback_responses.' . $kind);
        if ($value === null) {
            return $default;
        }
        if (!is_string($value)) {
            throw new CMIValidationException(sprintf(
                "cmi.callback_responses.%s must be a string or null (got %s).",
                $kind,
                get_debug_type($value),
            ));
        }

        return $value;
    }

    /** @return (Closure(CallbackResult): OrderCheck)|null */
    private function orderCheck(): ?Closure
    {
        if ($this->validateOrder !== null) {
            return $this->validateOrder;
        }
        $class = $this->stringConfig('validate_order');
        if ($class === null) {
            return null;
        }

        return fn (CallbackResult $result): OrderCheck => OrderCheck::of($this->resolveValidator($class)->validate($result));
    }

    private function resolveValidator(string $class): ValidatesOrder
    {
        $validator = $this->container()->make($class);
        if (!$validator instanceof ValidatesOrder) {
            throw new CMIValidationException(sprintf('%s must implement %s.', $class, ValidatesOrder::class));
        }

        return $validator;
    }

    private function platformUrl(string $kind): string
    {
        $environment = strtolower($this->stringConfig('environment') ?? 'test');
        if (!isset(self::URLS[$environment])) {
            throw new CMIValidationException(sprintf(
                'Unknown CMI environment "%s": use "test" or "production" (CMI_ENVIRONMENT).',
                $environment,
            ));
        }

        return self::URLS[$environment][$kind];
    }

    /**
     * Whether payments go to CMI's production platform: CMI_ENVIRONMENT=production, or a gateway
     * URL on CMI's production host.
     */
    public function isProduction(?string $gatewayUrl = null): bool
    {
        if (strtolower($this->stringConfig('environment') ?? 'test') === 'production') {
            return true;
        }
        $gatewayUrl ??= $this->stringConfig('gateway_url');
        $host = $gatewayUrl === null ? null : (Validation::parseUrl($gatewayUrl)['host'] ?? null);

        return $host === parse_url(self::URLS['production']['gateway'], PHP_URL_HOST);
    }

    /**
     * The absolute URL of a package route, built from config('app.url'). Never from the
     * request: its Host header is chosen by whoever sends the request, and these URLs are signed.
     */
    private function routeUrl(string $name): ?string
    {
        $route = $this->app->make('router')->getRoutes()->getByName($name);
        if ($route === null) {
            return null;
        }
        $path = '/' . ltrim($route->uri(), '/');
        $domain = $route->getDomain();
        if (is_string($domain) && $domain !== '') {
            return parse_url($this->appUrl(), PHP_URL_SCHEME) . '://' . $domain . $path;
        }

        return $this->appUrl() . $path;
    }

    /** config('app.url') without its trailing slash: your site's public address. */
    private function appUrl(): string
    {
        $url = $this->app->make('config')->get('app.url');
        if (!is_string($url) || !Validation::hasHttpProtocol(trim($url))) {
            throw new CMIValidationException(
                "APP_URL must be your site's public address (e.g. https://shop.example.ma): the URLs signed for CMI are built from it.",
            );
        }

        return rtrim(trim($url), '/');
    }

    /** The current container (Octane gives each request its own copy of the application). */
    private function container(): Container
    {
        return ContainerInstance::getInstance();
    }

    private function cspNonce(): ?string
    {
        $class = 'Illuminate\\Foundation\\Vite';
        if (!class_exists($class) || !$this->app->bound($class)) {
            return null;
        }
        $nonce = $this->app->make($class)->cspNonce();

        return is_string($nonce) && $nonce !== '' ? $nonce : null;
    }

    private function config(string $key, mixed $default = null): mixed
    {
        return $this->app->make('config')->get('cmi.' . $key, $default);
    }

    private function stringConfig(string $key): ?string
    {
        $value = $this->config($key);
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }

        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
