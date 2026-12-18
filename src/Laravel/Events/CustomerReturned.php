<?php

declare(strict_types=1);

namespace CMI\Laravel\Events;

use CMI\Standard\CallbackResult;

/**
 * The customer came back from CMI's payment page through the package's okUrl / failUrl routes,
 * with a valid CMI signature. Dispatched before the customer is redirected to your page.
 *
 * The server-to-server callback (PaymentSucceeded / PaymentFailed) is the source of truth. Use
 * this event as a fallback when the callback cannot reach your shop (local development, a
 * firewall): an approved return ($result->success) means CMI authorized the payment, not that it
 * was captured. Check with CMI::orderStatus() before shipping.
 */
final class CustomerReturned
{
    public function __construct(
        public readonly CallbackResult $result,
        /** True on the okUrl route, false on the failUrl route. */
        public readonly bool $ok,
    ) {
    }
}
