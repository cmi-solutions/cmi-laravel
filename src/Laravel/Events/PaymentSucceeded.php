<?php

declare(strict_types=1);

namespace CMI\Laravel\Events;

use CMI\Standard\CallbackResult;

/**
 * CMI's callback reported an approved payment, your order check accepted (and recorded) it, and
 * CMI has already been answered (ACTION=POSTAUTH in "auto" mode, APPROVED in "manual" mode).
 *
 * Use it for side effects: the confirmation e-mail, stock, notifications. Record the payment
 * itself in your order check (CMI\Laravel\Contracts\ValidatesOrder), which runs before CMI is
 * told to capture: an exception here is only logged, and CMI will not send the callback again.
 *
 * It is sent once per recorded payment: when your order check returns OrderCheck::AlreadyPaid
 * for the same callback again, it is not sent.
 */
final class PaymentSucceeded
{
    public function __construct(
        public readonly CallbackResult $result,
    ) {
    }
}
