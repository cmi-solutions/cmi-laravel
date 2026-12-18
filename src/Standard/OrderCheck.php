<?php

declare(strict_types=1);

namespace CMI\Standard;

/**
 * What your order check (validateOrder) decided about an authentic approved payment. It runs
 * BEFORE CMI is answered, so it is where the payment is recorded:
 *
 * - Accepted: the order matched and you recorded the payment just now. CMI is answered
 *   ACTION=POSTAUTH ("auto") or APPROVED ("manual"), then onSuccess / PaymentSucceeded runs.
 * - AlreadyPaid: you had already recorded this payment (the same callback again). CMI gets the
 *   same answer as the first time, and onSuccess / PaymentSucceeded does NOT run again.
 * - Refused: unknown order, wrong amount, order not payable... CMI is answered FAILURE and does
 *   not capture.
 *
 * A check may also return true (Accepted) or false (Refused).
 */
enum OrderCheck
{
    case Accepted;
    case AlreadyPaid;
    case Refused;

    /** true is Accepted, an OrderCheck is itself, anything else (false, null, "yes"...) is Refused. */
    public static function of(mixed $outcome): self
    {
        if ($outcome instanceof self) {
            return $outcome;
        }

        return $outcome === true ? self::Accepted : self::Refused;
    }
}
