<?php

declare(strict_types=1);

namespace CMI\Api;

/**
 * Answer to an order history query.
 */
final class CMIOrderHistoryResult extends CMIApiResponse
{
    /**
     * @param array<string, string>     $fields
     * @param array<string, string>     $extra
     * @param list<CMIOrderHistoryEntry> $transactions every transaction of the order, in CMI's TRX1..TRXn order
     */
    public function __construct(
        string $response,
        string $procReturnCode,
        ?string $message = null,
        ?string $errorCode = null,
        ?string $orderId = null,
        array $fields = [],
        array $extra = [],
        public readonly bool $found = false,
        public readonly array $transactions = [],
    ) {
        parent::__construct($response, $procReturnCode, $message, $errorCode, $orderId, $fields, $extra);
    }
}
