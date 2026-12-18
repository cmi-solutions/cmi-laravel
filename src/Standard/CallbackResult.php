<?php

declare(strict_types=1);

namespace CMI\Standard;

/**
 * Result of a callback verification.
 *
 * | Callback from CMI                       | success | verified | status                     |
 * |-----------------------------------------|---------|----------|----------------------------|
 * | Authentic, approved (ProcReturnCode 00) | true    | true     | PostAuth / Approved        |
 * | Approved, already recorded (AlreadyPaid)| true    | true     | PostAuth / Approved        |
 * | Authentic, declined                     | false   | true     | Declined                   |
 * | Approved, refused by validateOrder      | false   | true     | Failure                    |
 * | Missing or wrong HASH                   | false   | false    | Failure                    |
 *
 * $alreadyRecorded is true only for the second row: CMI gets the same answer as the first time,
 * but onSuccess / PaymentSucceeded does not run again.
 */
final class CallbackResult
{
    public function __construct(
        /** True only for an authentic, approved payment (ProcReturnCode "00"). */
        public readonly bool $success,
        public readonly CallbackStatus $status,
        /** True when the HASH matched, i.e. the data really comes from CMI. */
        public readonly bool $verified,
        public readonly string $message,
        public readonly ?OrderData $orderData = null,
        public readonly ?string $errorCode = null,
        public readonly ?string $errorMessage = null,
        /** The order check said this payment was already recorded (OrderCheck::AlreadyPaid). */
        public readonly bool $alreadyRecorded = false,
    ) {
    }

    /** Your order id (oid), when the callback carried one. */
    public function orderId(): ?string
    {
        return $this->orderData?->orderId;
    }
}
