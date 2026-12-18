<?php

declare(strict_types=1);

namespace CMI\Api;

/**
 * Answer to an order status query.
 */
final class CMIOrderStatusResult extends CMIApiResponse
{
    /**
     * @param array<string, string> $fields
     * @param array<string, string> $extra
     */
    public function __construct(
        string $response,
        string $procReturnCode,
        ?string $message = null,
        ?string $errorCode = null,
        ?string $orderId = null,
        array $fields = [],
        array $extra = [],
        /** True when CMI found the order. */
        public readonly bool $found = false,
        /** The order's last successful transaction, or its last failed one when none succeeded. */
        public readonly ?CMIOrderTransaction $transaction = null,
        /** Masked card number (Extra.PAN), e.g. "4000 00** **** 0010". */
        public readonly ?string $maskedPan = null,
    ) {
        parent::__construct($response, $procReturnCode, $message, $errorCode, $orderId, $fields, $extra);
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        $values = parent::__debugInfo();
        unset($values['maskedPan']);

        return $values;
    }
}
