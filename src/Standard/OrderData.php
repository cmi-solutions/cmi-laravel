<?php

declare(strict_types=1);

namespace CMI\Standard;

use CMI\Support\Amount;
use Stringable;

/**
 * The payment details CMI sent in a callback. Card and customer fields are left out of
 * var_dump()/dd(): log the order id, not the whole object.
 */
final class OrderData
{
    public function __construct(
        /** Your order id (oid). */
        public readonly ?string $orderId,
        /** The amount CMI processed, as an exact decimal string ("150.00"). Compare it with amountEquals(). */
        public readonly string $amount,
        public readonly ?string $currency,
        /** Bank transaction ID (TransId). Null when absent, e.g. on failure callbacks. */
        public readonly ?string $transactionId = null,
        /** Bank/gateway return code, "00" = approved (ProcReturnCode). */
        public readonly ?string $returnCode = null,
        /** "Approved", "Declined" or "Error" (Response). */
        public readonly ?string $response = null,
        /** 3-D Secure status (mdStatus). */
        public readonly ?string $mdStatus = null,
        public readonly ?string $errorMessage = null,
        public readonly ?string $errorCode = null,
        /** Order id echoed back by CMI (ReturnOid). */
        public readonly ?string $returnOid = null,
        public readonly ?string $clientIp = null,
        // Present on success
        public readonly ?string $authCode = null,
        /** EXTRA.TRXDATE, as sent by CMI. */
        public readonly ?string $transactionDate = null,
        public readonly ?string $maskedPan = null,
        public readonly ?string $cardHolderName = null,
        public readonly ?string $paymentType = null,
        public readonly ?string $cardBrand = null,
        public readonly ?string $cardIssuer = null,
        public readonly ?string $cardExpYear = null,
        public readonly ?string $cardExpMonth = null,
        public readonly ?string $hostRefNum = null,
        public readonly ?string $acqStan = null,
        public readonly ?string $eci = null,
        public readonly ?string $txStatus = null,
    ) {
    }

    /**
     * Whether CMI processed this amount, to the cent: amountEquals($order->total) is true for
     * "150", "150.0", 150 and 150.00 alike.
     */
    public function amountEquals(int|float|string|Stringable $expected): bool
    {
        return Amount::equals($this->amount, $expected);
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        $values = [];
        foreach (get_object_vars($this) as $name => $value) {
            $values[(string) $name] = $value;
        }
        foreach (['clientIp', 'maskedPan', 'cardHolderName', 'cardExpYear', 'cardExpMonth'] as $hidden) {
            unset($values[$hidden]);
        }

        return $values;
    }
}
