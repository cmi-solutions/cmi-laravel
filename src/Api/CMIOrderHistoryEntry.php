<?php

declare(strict_types=1);

namespace CMI\Api;

/**
 * One line of an order history.
 */
final class CMIOrderHistoryEntry extends CMIOrderTransaction
{
    public function __construct(
        OrderStatus $status,
        string $statusCode,
        string $chargeType,
        bool $shipmentPossible,
        bool $transient,
        ?string $originalAmount = null,
        ?string $capturedAmount = null,
        ?string $authorizedAt = null,
        ?string $capturedAt = null,
        ?string $authCode = null,
        ?string $hostRefNum = null,
        ?string $hostReturnCode = null,
        ?string $transId = null,
        ?string $settleId = null,
        ?string $xid = null,
        ?string $cavv = null,
        ?string $eci = null,
        ?string $mdStatus = null,
        /** VOID_DTTM, as sent by CMI. */
        public readonly ?string $voidedAt = null,
        /** The TRXn line as sent by CMI. */
        public readonly string $raw = '',
    ) {
        parent::__construct(
            $status, $statusCode, $chargeType, $shipmentPossible, $transient, $originalAmount, $capturedAmount,
            $authorizedAt, $capturedAt, $authCode, $hostRefNum, $hostReturnCode, $transId, $settleId, $xid, $cavv,
            $eci, $mdStatus,
        );
    }
}
