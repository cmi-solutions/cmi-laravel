<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Platform
    |--------------------------------------------------------------------------
    |
    | "test" uses CMI's test platform (testpayment.cmi.co.ma), "production" the
    | live one (payment.cmi.co.ma). gateway_url and api.url below override it.
    |
    */

    'environment' => env('CMI_ENVIRONMENT', 'test'),

    /*
    |--------------------------------------------------------------------------
    | Merchant account (Standard kit: CMI's payment page)
    |--------------------------------------------------------------------------
    |
    | The store key is a SECRET: whoever has it can forge a "paid" callback.
    | Keep it in .env only, never in Git.
    |
    */

    'client_id' => env('CMI_CLIENT_ID'),

    'store_key' => env('CMI_STORE_KEY'),

    // null: https://testpayment.cmi.co.ma/fim/est3Dgate or https://payment.cmi.co.ma/fim/est3Dgate
    'gateway_url' => env('CMI_GATEWAY_URL'),

    'storetype' => env('CMI_STORETYPE', '3d_pay_hosting'),

    'trantype' => env('CMI_TRANTYPE', 'PreAuth'),

    // "manual" (default): approved payments stay pre-authorized; capture them with CMI::postAuth()
    //                     or in CMI's back office.
    // "auto": approved payments are captured right away (CMI is answered ACTION=POSTAUTH).
    'confirmation_mode' => env('CMI_CONFIRMATION_MODE', 'manual'),

    // "inshore" (MAD) or "offshore" (foreign processing currency).
    'account_type' => env('CMI_ACCOUNT_TYPE', 'inshore'),

    // Where CMI posts the payment result, server to server. null: the package's route
    // (route('cmi.callback')). Must be https:// and reachable from the internet.
    'callback_url' => env('CMI_CALLBACK_URL'),

    /*
    |--------------------------------------------------------------------------
    | Payment page defaults
    |--------------------------------------------------------------------------
    |
    | Used by CMI::redirect() / CMI::paymentParams() when the order does not give them.
    |
    */

    'currency' => env('CMI_CURRENCY', '504'),

    'lang' => env('CMI_LANG', 'fr'),

    /*
    |--------------------------------------------------------------------------
    | Order check
    |--------------------------------------------------------------------------
    |
    | A class implementing CMI\Laravel\Contracts\ValidatesOrder. It runs BEFORE
    | CMI is answered, for every authentic approved payment: check the order
    | (exists, not paid yet, this amount), record the payment, and return
    | OrderCheck::Accepted (OrderCheck::AlreadyPaid for a payment recorded
    | before). Anything else answers FAILURE, so CMI does not capture. You can
    | also register a closure with CMI::validateOrderUsing(...).
    |
    | Without it, every authentic approved payment is accepted (with a warning
    | in your log): fine when you have no order to check, risky otherwise.
    |
    */

    'validate_order' => null,

    /*
    |--------------------------------------------------------------------------
    | API kit (capture, refund, void, order status)
    |--------------------------------------------------------------------------
    |
    | An API user created for API access in CMI's back office (not the store key).
    |
    */

    'api' => [
        // null: https://testpayment.cmi.co.ma/fim/api or https://payment.cmi.co.ma/fim/api
        'url' => env('CMI_API_URL'),
        'username' => env('CMI_API_USERNAME'),
        'password' => env('CMI_API_PASSWORD'),
        'timeout' => (float) env('CMI_API_TIMEOUT', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Routes
    |--------------------------------------------------------------------------
    |
    | POST {prefix}/callback   CMI's server-to-server callback (route cmi.callback)
    | GET|POST {prefix}/ok     the customer's return after a payment (cmi.return.ok)
    | GET|POST {prefix}/fail   the customer's return after a failure (cmi.return.fail)
    |
    | They are outside the "web" group: no session, no CSRF (CMI cannot send a
    | token), and the HASH is their protection. Add your own middleware here
    | (e.g. a rate limiter), never "web" or "auth".
    |
    */

    'routes' => [
        'enabled' => true,
        'prefix' => 'cmi',
        'domain' => null,
        'middleware' => [],
    ],

    // Where the customer lands after the return routes: your own pages, inside the "web" group.
    // The CMI order id is added as ?oid=... when CMI's signature is valid.
    'return' => [
        'ok_url' => env('CMI_RETURN_OK_URL', '/'),
        'fail_url' => env('CMI_RETURN_FAIL_URL', '/'),
    ],

    // Also accept the callback as a GET query string. Leave off unless CMI asks: query strings
    // end up in access logs.
    'support_get_method' => false,

    /*
    |--------------------------------------------------------------------------
    | Answers sent to CMI's callback
    |--------------------------------------------------------------------------
    |
    | Leave them null for CMI's standard answers (as in CMI's callback.php):
    |
    | success   approved payment accepted by your order check.
    |           null: "ACTION=POSTAUTH" ("auto" mode) or "APPROVED" ("manual")
    | declined  authentic decline (an acknowledgement). null: "APPROVED"
    | failure   wrong hash, refused order check, error. null: "FAILURE"
    |
    | Change them only if CMI asked you to.
    |
    */

    'callback_responses' => [
        'success' => env('CMI_SUCCESS_RESPONSE'),
        'declined' => env('CMI_DECLINED_RESPONSE'),
        'failure' => env('CMI_FAILURE_RESPONSE'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Payment page view and logs
    |--------------------------------------------------------------------------
    */

    // null: the built-in redirect page. Or a Blade view receiving $action and $fields.
    'redirect_view' => null,

    // Log channel for the package's warnings (null: the default channel). Secrets, the hash input
    // and customer data are never logged.
    'log_channel' => env('CMI_LOG_CHANNEL'),

];
