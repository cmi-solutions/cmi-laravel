<?php

declare(strict_types=1);

namespace CMI\Api;

/**
 * One transaction of an order, as reported by the status and history queries.
 * Amounts are decimal strings, converted from CMI's cents ("10000" -> "100.00").
 */
class CMIOrderTransaction
{
    public function __construct(
        public readonly OrderStatus $status,
        /** CMI's TRANS_STAT code (D, A, C, S, PN, V, R, NW, ERR, CNCL). */
        public readonly string $statusCode,
        /** CMI's CHARGE_TYPE_CD: "S" for an authorization/capture, "C" for a refund. */
        public readonly string $chargeType,
        /** True when the goods can be shipped (captured or settled payment). */
        public readonly bool $shipmentPossible,
        /** True for a temporary state (pending, reversal required, processing): query again later. */
        public readonly bool $transient,
        /** Authorized amount (ORIG_TRANS_AMT). */
        public readonly ?string $originalAmount = null,
        /** Captured amount (CAPTURE_AMT). */
        public readonly ?string $capturedAmount = null,
        /** AUTH_DTTM, as sent by CMI ("yyyy-MM-dd HH:mm:ss.S", Morocco time). */
        public readonly ?string $authorizedAt = null,
        /** CAPTURE_DTTM, as sent by CMI. */
        public readonly ?string $capturedAt = null,
        public readonly ?string $authCode = null,
        public readonly ?string $hostRefNum = null,
        /** PROC_RET_CD: the bank's return code for this transaction ("00" approved). */
        public readonly ?string $hostReturnCode = null,
        public readonly ?string $transId = null,
        public readonly ?string $settleId = null,
        public readonly ?string $xid = null,
        public readonly ?string $cavv = null,
        public readonly ?string $eci = null,
        public readonly ?string $mdStatus = null,
    ) {
    }
}
