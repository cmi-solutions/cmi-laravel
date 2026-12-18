<?php

declare(strict_types=1);

namespace CMI\Api;

/**
 * Answer to a PostAuth (capture), refund (Credit) or Void.
 */
final class CMITransactionResult extends CMIApiResponse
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
        /** True when CMI answered Response=Approved with ProcReturnCode=00. */
        public readonly bool $approved = false,
        public readonly ?string $transId = null,
        public readonly ?string $groupId = null,
        public readonly ?string $authCode = null,
        public readonly ?string $hostRefNum = null,
        /** Extra.SETTLEID. */
        public readonly ?string $settleId = null,
        /** Extra.TRXDATE, as sent by CMI ("yyyyMMdd HH:mm:ss", Morocco time). */
        public readonly ?string $transactionDate = null,
        /** Extra.CARDBRAND, e.g. "VISA". */
        public readonly ?string $cardBrand = null,
        /** Extra.CARDISSUER. */
        public readonly ?string $cardIssuer = null,
    ) {
        parent::__construct($response, $procReturnCode, $message, $errorCode, $orderId, $fields, $extra);
    }
}
