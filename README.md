# cmi-laravel

**Laravel package for the CMI payment gateway (Centre Monétique Interbancaire, Morocco).**
It sends customers to CMI's payment page, verifies CMI's callbacks and calls CMI's back-office API, with
routes, events, a facade and Artisan commands ready to use.

- **Ready-made routes**: `POST /cmi/callback` answers CMI (`ACTION=POSTAUTH`, `APPROVED` or `FAILURE`). `/cmi/ok` and `/cmi/fail` bring the customer back to your pages.
- **Laravel events**: `PaymentSucceeded`, `PaymentFailed` and `CustomerReturned`. They are dispatched after CMI has been answered, so a slow listener never delays the answer.
- **Two kits, one package**: the **Standard kit** handles the payment page; the **API kit** captures, refunds, voids and checks orders.
- **Secure by default**:
  - SHA-512 (`ver3`) hashes, verified in constant time.
  - The raw request body is hashed, so Laravel's input middleware cannot break the check.
  - Secrets cannot be dumped or serialized.
  - URLs must be https, and API calls never follow redirects.
  - The API kit does not use the `Http` facade, so Telescope never records the API password.
- Requires **PHP 8.2+** and **Laravel 12 or 13**. The Standard and API kits also work without Laravel.

---

## Contents

- [Installation](#installation)
- [How a payment works](#how-a-payment-works)
- [Quick start](#quick-start)
- [Configuration](#configuration)
- [The callback](#the-callback)
- [The customer's return](#the-customers-return)
- [Payment request fields](#payment-request-fields)
- [API kit: capture, refund, void, order status](#api-kit-capture-refund-void-order-status)
- [Artisan commands](#artisan-commands)
- [Testing your application](#testing-your-application)
- [Without Laravel](#without-laravel)
- [Logging](#logging)
- [Security](#security)
- [Troubleshooting](#troubleshooting)
- [Development](#development)

---

## Installation

```bash
composer require cmi-solutions/cmi-laravel
php artisan vendor:publish --tag=cmi-config     # optional: copies config/cmi.php
```

Add your CMI settings to `.env`:

```dotenv
CMI_ENVIRONMENT=test                 # test | production
CMI_CLIENT_ID=600000000              # merchant ID from CMI
CMI_STORE_KEY=...                    # secret: server only
CMI_CONFIRMATION_MODE=auto           # auto: capture approved payments; manual (default): pre-authorize only
CMI_RETURN_OK_URL=/checkout/success  # where customers land after paying
CMI_RETURN_FAIL_URL=/checkout/failed

# API kit (optional): an API user created in CMI's back office
CMI_API_USERNAME=...
CMI_API_PASSWORD=...                 # secret: server only
```

Then check the configuration, without contacting CMI:

```bash
php artisan cmi:check
```

---

## How a payment works

1. Your controller returns `CMI::redirect([...])`, a page that posts the signed form to CMI.
2. The customer pays on CMI's page (3-D Secure included).
3. CMI posts the result to **`/cmi/callback`**, server to server. The package:
   - checks the `HASH`;
   - runs your order check;
   - answers CMI (`ACTION=POSTAUTH`, `APPROVED` or `FAILURE`);
   - then dispatches `PaymentSucceeded` or `PaymentFailed`.
4. CMI sends the customer back to `/cmi/ok` or `/cmi/fail`. The package checks the signature and dispatches `CustomerReturned`. It then redirects the customer (303) to your `return.ok_url` or `return.fail_url`, with `?oid=ORDER-ID`.

The callback is the source of truth: mark orders paid in your `PaymentSucceeded` listener, not on the return page.

---

## Quick start

**1. Send the customer to CMI**

```php
use CMI\Laravel\Facades\CMI;

class CheckoutController
{
    public function pay(Order $order)
    {
        return CMI::redirect([
            'oid' => $order->reference,
            'amount' => $order->total,            // "150.00", 150, 150.5...
            'email' => $order->email,
            'BillToName' => $order->customer_name,
            'tel' => $order->phone,               // optional
        ]);
    }
}
```

The package fills in `okUrl`, `failUrl`, `callbackUrl` (its own routes), `shopUrl` (your home page),
`currency` and `lang` (from the config). The URLs are built from **`APP_URL`**, never from the request's
`Host` header, because they are signed: set `APP_URL` to your site's public address (https in production). It also adds `rnd`, `hashAlgorithm` and the `HASH`. Fields you
pass yourself always win.

**2. Check the order and record the payment, before CMI is answered**

Your order check runs for every authentic approved payment, **before** CMI is told to capture it. Record the
payment there, so a payment is never captured without being recorded. It is also your protection against
altered amounts and replayed callbacks.

```php
namespace App\Payments;

use App\Models\Order;
use CMI\Laravel\Contracts\ValidatesOrder;
use CMI\Standard\CallbackResult;
use CMI\Standard\OrderCheck;
use Illuminate\Support\Facades\DB;

class CheckCmiOrder implements ValidatesOrder
{
    public function validate(CallbackResult $result): OrderCheck
    {
        return DB::transaction(function () use ($result): OrderCheck {
            // Locked: two copies of the same callback cannot both record the payment.
            $order = Order::where('reference', $result->orderId())->lockForUpdate()->first();
            if ($order === null || !$result->orderData->amountEquals($order->total)) {   // to the cent
                return OrderCheck::Refused;
            }
            if ($order->status === 'paid') {
                // The same payment again: CMI gets the same answer, PaymentSucceeded is not sent twice.
                return $order->cmi_transaction_id === $result->orderData->transactionId
                    ? OrderCheck::AlreadyPaid
                    : OrderCheck::Refused;
            }
            if ($order->status !== 'pending') {
                return OrderCheck::Refused;
            }
            $order->update(['status' => 'paid', 'cmi_transaction_id' => $result->orderData->transactionId]);

            return OrderCheck::Accepted;
        });
    }
}
```

Register it in `config/cmi.php` (`'validate_order' => App\Payments\CheckCmiOrder::class`), or in a service
provider: `CMI::validateOrderUsing(CheckCmiOrder::class)`, or a closure.

| The check returns | CMI is answered | Then |
|---|---|---|
| `OrderCheck::Accepted` (or `true`) | `ACTION=POSTAUTH` (auto) / `APPROVED` (manual) | `PaymentSucceeded` |
| `OrderCheck::AlreadyPaid` | the same answer as the first time | no event |
| `OrderCheck::Refused`, `false`, anything else, or an exception | `FAILURE`: CMI does not capture | `PaymentFailed` |

**Without an order check** the package logs a warning and accepts every authentic approved callback, so a
merchant with no order to check (a donation page, a payment link) can still take payments. Then a replayed
callback sends `PaymentSucceeded` again: make your listener idempotent, or record the payment (in your own
payments table, for instance) in an order check anyway. `php artisan cmi:check` reminds you.

If CMI's answer gets lost after you recorded the payment, the order is paid in your database while CMI has the
payment pre-authorized only: `CMI::orderStatus()` shows it, and `CMI::postAuth()` captures it.

**3. Side effects: confirmation e-mail, stock…**

```php
use CMI\Laravel\Events\PaymentFailed;
use CMI\Laravel\Events\PaymentSucceeded;
use Illuminate\Support\Facades\Event;

// AppServiceProvider::boot(), or listener classes in app/Listeners (auto-discovered)
Event::listen(function (PaymentSucceeded $event) {
    // The payment is already recorded by your order check.
    Mail::to(...)->send(new OrderPaid($event->result->orderId()));
});

Event::listen(function (PaymentFailed $event) {
    if ($event->isDecline()) {
        // An authentic decline: the customer may try again.
    }
});
```

The listeners run after CMI has been answered, in the same PHP process, once the response is sent. They do
not need a queue. Implement `ShouldQueue` to move slow work out of the request (the event, card details
included, is then stored in your queue). Exceptions in listeners are logged with the order ID and never change
CMI's answer, which has already been sent: don't record the payment here.

**4. Your success and failure pages** are ordinary routes in the `web` group. They read `?oid=` to show the order.

---

## Configuration

Every setting has an environment variable. The defaults are in [`config/cmi.php`](config/cmi.php).

| Setting | Env | Default | Description |
|---|---|---|---|
| `environment` | `CMI_ENVIRONMENT` | `test` | `test` or `production`: picks CMI's gateway and API URLs |
| `client_id` | `CMI_CLIENT_ID` | — | Merchant ID from CMI (digits only). **Required** |
| `store_key` | `CMI_STORE_KEY` | — | Secret key from CMI. **Required** |
| `gateway_url` | `CMI_GATEWAY_URL` | per environment | Override the payment page URL |
| `storetype` | `CMI_STORETYPE` | `3d_pay_hosting` | `3d_pay_hosting`, `3d`, `pay_hosting`… |
| `trantype` | `CMI_TRANTYPE` | `PreAuth` | `PreAuth`, `Auth`… |
| `confirmation_mode` | `CMI_CONFIRMATION_MODE` | `manual` | `auto`: approved payments are captured (`ACTION=POSTAUTH`). `manual`: they stay pre-authorized (`APPROVED`); capture them with `CMI::postAuth()` or in the back office |
| `account_type` | `CMI_ACCOUNT_TYPE` | `inshore` | `inshore` (MAD) or `offshore` (foreign processing currency) |
| `callback_url` | `CMI_CALLBACK_URL` | the `cmi.callback` route on `APP_URL` | Where CMI posts the result (https only; required to be https in production) |
| `currency`, `lang` | `CMI_CURRENCY`, `CMI_LANG` | `504`, `fr` | Defaults for each payment |
| `validate_order` | — | `null` | Your `ValidatesOrder` class. Strongly recommended whenever you have orders |
| `api.url` / `api.username` / `api.password` / `api.timeout` | `CMI_API_URL`, `CMI_API_USERNAME`, `CMI_API_PASSWORD`, `CMI_API_TIMEOUT` | per environment / — / — / `30` | API kit |
| `routes.enabled` / `prefix` / `domain` / `middleware` | — | `true` / `cmi` / `null` / `[]` | The package's routes. Never put them in the `web` group: CMI cannot send a CSRF token |
| `return.ok_url` / `return.fail_url` | `CMI_RETURN_OK_URL`, `CMI_RETURN_FAIL_URL` | `/` | Where customers land after the return routes |
| `callback_responses.success` / `.declined` / `.failure` | `CMI_SUCCESS_RESPONSE`, `CMI_DECLINED_RESPONSE`, `CMI_FAILURE_RESPONSE` | `null` (CMI's standard answers) | Custom answers to CMI's callback. Change them only if CMI asked you to |
| `support_get_method` | — | `false` | Also accept GET callbacks. ⚠️ Query strings end up in access logs: enable only if CMI requires it |
| `redirect_view` | — | `null` | A Blade view for the redirect page. It receives `$action`, `$fields` and `$nonce` |
| `log_channel` | `CMI_LOG_CHANNEL` | default channel | Where the package logs |

`CMI::gateway()` and `CMI::api()` are built once per request from the config. After changing the config at
runtime (multi-store), call `CMI::flush()`.

---

## The callback

| Callback from CMI | `success` | `verified` | `status` | Answer sent to CMI | Event |
|---|---|---|---|---|---|
| Authentic, approved (`ProcReturnCode` `00`), accepted by your order check | `true` | `true` | `PostAuth` (auto) or `Approved` (manual) | `ACTION=POSTAUTH` / `APPROVED` | `PaymentSucceeded` |
| The same payment again (your check returned `AlreadyPaid`; `alreadyRecorded` is `true`) | `true` | `true` | `PostAuth` / `Approved` | the same answer | none |
| Authentic, declined | `false` | `true` | `Declined` | `APPROVED` (an acknowledgement, as in CMI's `callback.php`) | `PaymentFailed`, `isDecline()` |
| Approved, but your order check refused it | `false` | `true` | `Failure` | `FAILURE` (CMI does not capture) | `PaymentFailed` |
| Missing or wrong `HASH` (forged or altered) | `false` | `false` | `Failure` | `FAILURE` | `PaymentFailed` |

The answers can be changed with `callback_responses` in `config/cmi.php` (see Configuration).

`$result->orderData` holds:
- order and amount: `orderId`, `amount` (a string such as `"150.00"`), `currency`;
- transaction: `transactionId`, `returnCode`, `response`, `errorMessage`, `authCode`;
- card: `maskedPan`, `cardBrand`, and more.

Card and customer fields are hidden from `dump()` and `var_dump()`. Log the order ID, not the whole object.
Never trust the data of a result with `verified === false`.

The route reads the **raw request body**. PHP renames fields such as `EXTRA.TRXDATE` to `EXTRA_TRXDATE`, and
`TrimStrings` changes values. Either change would make an authentic callback fail its hash check.

To verify fields yourself, use `CMI::verify($request)` (or an array of fields). For your own route, use
`CMI::callbackHandler()->evaluate($fields)`.

---

## The customer's return

CMI posts the customer's browser back cross-site. A route in the `web` group would refuse it (CSRF), and the
session cookie would not be sent (SameSite). So `/cmi/ok` and `/cmi/fail` do three things:
1. check CMI's signature;
2. dispatch `CustomerReturned($result, $ok)`;
3. redirect with a 303 to your `return.ok_url` / `return.fail_url`, where the session works again.

Use `CustomerReturned` only as a fallback, when the callback cannot reach your shop (for example in local
development). An approved return means CMI authorized the payment, not that it was captured. Check with
`CMI::orderStatus()` before shipping.

---

## Payment request fields

| Field | Required | Notes |
|---|---|---|
| `amount` | ✅ | At least 1. More than 2 decimals are rounded half-up to the cent, as CMI does (`"125.6578"` → `125.66`). Prefer strings for exact amounts |
| `BillToName` | ✅ | Up to 255 characters |
| `email` | ✅ | Up to 64 characters |
| `oid` | | Your order ID, up to 64 characters (generated if omitted) |
| `currency` | | `504`/`MAD` (default from config) |
| `lang` | | `fr`, `en`, `ar` (default from config) |
| `okUrl`, `failUrl`, `shopUrl` | | Default to the package's return routes and your home page |
| `tel`, `description` | | Up to 32 and 125 characters |
| `AutoRedirect`, `redirectGet`, `sessiontimeout`, `CallbackResponse` | | Skip the receipt page; return with GET instead of POST; set the page timeout in seconds (30–2700, default 1800); `false` turns the callback off for this payment |
| `amountCur` + `symbolCur` | | Show the amount in another currency (inshore only) |
| `BillToCompany`, `BillToStreet1..3`, `BillToCity`, `BillToStateProv`, `BillToPostalCode`, `BillToCountry`, `BillToTelVoice` | | Billing address |
| `id1`, `itemnumber1`, `productcode1`, `qty1`, `desc1`, `price1`, `total1`, … | | Order lines (numbered) |

Other fields go to CMI as they are. Field names are case-insensitive, and `null` means "not given".

Like CMI's PHP script, the package removes accents and other characters from `BillToName`, `BillToCompany`,
`BillToStreet1`, `BillToCity`, `BillToStateProv`, `BillToPostalCode` and `BillToCountry`. For example, `Zoé`
becomes `Zoe`, and Arabic letters are dropped, so a `BillToName` written only in Arabic is refused. Invalid input
throws `CMI\Exceptions\CMIValidationException`.

**Building your own form or page:**
- `CMI::paymentParams([...])` returns the signed fields, and `CMI::redirectWithParams($params)` renders them.
- For a strict CSP, `CMI::redirect($order, $nonce)` adds your nonce to the page. It uses Vite's nonce by default, when one is set.

---

## API kit: capture, refund, void, order status

| Facade method | CMI operation | Use it to |
|---|---|---|
| `CMI::postAuth($orderId, $amount = null)` | PostAuth | Capture a pre-authorized order, fully or partly |
| `CMI::refund($orderId, $amount = null, $currency = null)` | Credit | Refund a captured order, fully or partly (several partial refunds allowed) |
| `CMI::void($orderId)` | Void | Cancel a pre-authorization, capture, sale or refund |
| `CMI::orderStatus($orderId)` | ORDERSTATUS | Check an order, e.g. when CMI's callback never arrived |
| `CMI::orderHistory($orderId)` | ORDERHISTORY | List every transaction of an order |

The API kit signs in with an **API user**, not the `store_key`: a name and password created for API access in
CMI's back office.

```php
use CMI\Exceptions\CMIApiException;
use CMI\Laravel\Facades\CMI;

// confirmation_mode "manual" leaves payments pre-authorized: capture when you ship
$capture = CMI::postAuth($order->reference);
if (! $capture->approved) {
    Log::warning('CMI capture refused', ['code' => $capture->procReturnCode, 'message' => $capture->message]);
}

CMI::refund($order->reference, '50.00');        // partial refund
$status = CMI::orderStatus($order->reference);
if ($status->found && $status->transaction?->shipmentPossible) {
    // captured or settled: safe to ship
}
```

**Results.** A refused operation is a result, not an exception. `approved` is `false`, and these properties say why:
- `response` (`Declined` or `Error`);
- `procReturnCode` (`00` approved, `99` gateway error, other values are bank codes);
- `message` and `errorCode`.

`fields` and `extra` hold CMI's whole answer.

**Order statuses** (`$status->transaction->status`, an `OrderStatus` enum). Amounts are converted from cents to
strings (`"150.00"`).

| Status | CMI code | `shipmentPossible` | `transient` (query again later) |
|---|---|---|---|
| `Preauthorized` | A | no | no |
| `Captured` / `Settled` | C / S | **yes** | no |
| `Refunded` | C or S on a refund line | no | no |
| `Voided` / `Declined` | V / D | no | no |
| `Pending` / `ReversalRequired` / `Processing` | PN / R / NW | no | **yes** |
| `Error` / `Cancelled` | ERR / CNCL | no | no |

**Errors.** `CMIApiException` means no usable answer came back. Its `errorCode` is `TIMEOUT`, `NETWORK`,
`HTTP_STATUS` or `INVALID_RESPONSE`. The client never retries by itself.

Wrong settings throw `CMIValidationException` before anything is sent. For example: an `http://` URL, a missing
or too long value, a control character in the credentials, or a currency without an amount.

> **After any `CMIApiException` on a capture, refund or void, check before retrying.** The request may have
> reached CMI even though the answer was lost. Call `CMI::orderStatus()` (or `orderHistory()` for refunds) first,
> or the money may move twice.

**Your own HTTP client.** The default transport is cURL. It verifies certificates, refuses redirects and rejects
answers over 1 MB. To use a proxy or another client, bind your own `CMI\Api\Http\HttpPost` implementation in the
container. It must not follow redirects.

---

## Artisan commands

| Command | What it does |
|---|---|
| `php artisan cmi:check` | Shows the configuration (the store key hidden) and warns about a missing order check or a local callback URL. Nothing is sent to CMI |
| `php artisan cmi:status ORDER-123` | The order's status at CMI (API kit) |
| `php artisan cmi:history ORDER-123` | Every transaction of the order (API kit) |

---

## Testing your application

**The callback.** Post signed fields to the route, the way CMI does:

```php
use CMI\Laravel\Events\PaymentSucceeded;
use CMI\Standard\Hash;

Event::fake();

$fields = ['oid' => 'ORDER-1', 'amount' => '150.00', 'ProcReturnCode' => '00', 'Response' => 'Approved', /* ... */];
$fields['HASH'] = Hash::forCallback($fields, config('cmi.store_key'));

$this->call('POST', '/cmi/callback', [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], http_build_query($fields))
    ->assertSee('ACTION=POSTAUTH');

Event::assertDispatched(PaymentSucceeded::class);
```

**The API kit.** Replace CMI's API with a fake. Queue its answers, then inspect what was sent. Recorded requests
never contain the password.

```php
use CMI\Testing\FakeCmiApi;

$fake = CMI::fakeApi()
    ->push(FakeCmiApi::approved('ORDER-1'))
    ->push(FakeCmiApi::orderStatus('ORDER-1', transStat: 'C', amountCents: 15000))
    ->pushTimeout();

// ... your code calls CMI::postAuth(), CMI::orderStatus(), CMI::void() ...

$fake->assertSent(fn (array $request) => ($request['Type'] ?? null) === 'PostAuth' && $request['OrderId'] === 'ORDER-1');
```

---

## Without Laravel

The Standard and API kits are plain PHP. Laravel's packages are only needed for the `CMI\Laravel` namespace.

```php
use CMI\Api\CMIApiClient;
use CMI\Standard\CMIPaymentGateway;

$gateway = CMIPaymentGateway::fromArray([
    'storeKey' => getenv('CMI_STORE_KEY'),
    'clientId' => getenv('CMI_CLIENT_ID'),
    'gatewayUrl' => 'https://testpayment.cmi.co.ma/fim/est3Dgate',
    'storetype' => '3d_pay_hosting',
    'trantype' => 'PreAuth',
    'callbackUrl' => 'https://shop.example.ma/cmi/callback',
    'confirmationMode' => 'auto',
]);

echo $gateway->generatePaymentForm($gateway->createPaymentParams([...]));

// callback.php: read the raw body (not $_POST, which renames EXTRA.* fields)
$handler = $gateway->createCallbackHandler(validateOrder: fn ($result) => /* your check */ true);
[$result, $answer] = $handler->evaluate(\CMI\Standard\FormBody::parse(file_get_contents('php://input')));
http_response_code($answer->status);
echo $answer->body;
$handler->notify($result);   // runs onSuccess / onFailure

$api = new CMIApiClient('https://testpayment.cmi.co.ma/fim/api', getenv('CMI_CLIENT_ID'), getenv('CMI_API_USERNAME'), getenv('CMI_API_PASSWORD'));
```

`fromArray()` accepts camel case (`storeKey`) and snake case (`store_key`). It rejects unknown or
duplicate keys, so a typo fails at startup.

---

## Logging

The package logs to `log_channel`, or to your default channel. It logs warnings such as a missing order check, a
store key under 16 characters, or a failed API call. It logs errors such as an order check or a listener that threw. It never logs secrets, the hash input or customer data.
Without Laravel, give it any PSR-3 logger with `CMI\Support\Log::setLogger($logger)`.

---

## Security

- **Keep secrets on the server.**
  - The `store_key` signs every payment and callback: whoever has it can forge a "paid" callback.
  - The API password can capture and refund.
  - Keep both in `.env` or a secret manager, and never commit them.
- **The package never outputs them.**
  - They are kept in a `SecretString`: `dump()`, `var_export()` and JSON show `********`, and serializing it fails.
  - The gateway and API client refuse to be serialized, so they never land in a cache or a queued job.
  - Exceptions never chain the API request body.
  - The API kit uses its own cURL transport rather than the `Http` facade, so Telescope and HTTP-client listeners never see the password.
  - If a real key was ever committed, change it in CMI's back office.
- **Use a long random store key.** CMI's `ver3` hash is unsalted, so a short key can be guessed from one payment form. The package warns below 16 characters.
- **Callbacks are verified** with a constant-time SHA-512 comparison. A valid callback can still be **replayed**:
  - in your `ValidatesOrder`, lock the order row, check the order, the amount and "not already paid", and record the payment, in one transaction;
  - return `OrderCheck::AlreadyPaid` for a payment you recorded before.
- **Signed URLs come from `APP_URL`**, never from the request's `Host` header (which the sender chooses). Set `APP_URL` to your public https address; in production a non-https callback URL is refused.
- **Your success page** reads `?oid=`: anyone can type an order reference there, so show a summary only to the customer who placed the order (check the session), not the order details to whoever has the link.
- **API calls** use https only, refuse redirects (so credentials are never resent elsewhere) and reject answers over 1 MB. CMI's XML answers are read by a small parser that refuses `DOCTYPE` and entity declarations, so there is no XXE and no "billion laughs".
- **Rate-limit** the callback route: add `throttle:60,1` to `routes.middleware`.

---

## Troubleshooting

| Problem | Fix |
|---|---|
| `Hash verification failed` on callbacks | Use the store key of that CMI environment (test or production). In your own route, give the verifier the raw body (`CMI::verify($request)`), not `$request->all()` |
| CMI shows "3D-1004 Code de sécurité erroné" | The `store_key` does not match the `client_id` (wrong key, or a key with extra characters) |
| `callbackUrl must use https://` behind a load balancer | Laravel sees `http://`: configure trusted proxies (`$middleware->trustProxies(at: '*')` in `bootstrap/app.php`), or set `CMI_CALLBACK_URL` |
| The callback never reaches you in development | CMI cannot call `localhost`. Use a tunnel such as `ngrok http 8000` and set `CMI_CALLBACK_URL` to its https URL. `CustomerReturned` also works as a fallback |
| CMI gets a 419 or a redirect to the login page | The routes were put in the `web` or `auth` group: keep `routes.middleware` free of them |
| CMI gets a 503 | The application is in maintenance mode: CMI's callback is refused too |
| `Amount must be greater than 0` | The amount is 0 or negative, or rounds to `0.00` (amounts are sent to the cent) |
| Approved callbacks answer `FAILURE` | Your order check did not return `true`, or it threw (see the log) |
| API `TIMEOUT` / `NETWORK` on a capture or refund | Call `CMI::orderStatus()` before trying again |

---

## Development

```bash
composer install
composer test          # unit, PHP-parity, cURL transport (local php -S server) and Laravel feature tests
composer analyse       # PHPStan, max level, with Larastan
```

`tests/fixtures/php_parity.json` holds hashes computed by CMI's reference PHP scripts. Never edit them by hand.

---

## License

MIT, see [LICENSE](LICENSE).
