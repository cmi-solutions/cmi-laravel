<?php

declare(strict_types=1);

namespace CMI\Api;

/**
 * Status of an order transaction, from CMI's TRANS_STAT and CHARGE_TYPE_CD.
 */
enum OrderStatus: string
{
    /** D */
    case Declined = 'declined';
    /** A */
    case Preauthorized = 'preauthorized';
    /** C: can ship */
    case Captured = 'captured';
    /** S: can ship */
    case Settled = 'settled';
    /** C or S on a refund line (CHARGE_TYPE_CD C) */
    case Refunded = 'refunded';
    /** V */
    case Voided = 'voided';
    /** PN: not final yet, query again */
    case Pending = 'pending';
    /** R: not final yet, query again */
    case ReversalRequired = 'reversal_required';
    /** NW: not final yet, query again */
    case Processing = 'processing';
    /** ERR: recurring orders */
    case Error = 'error';
    /** CNCL: recurring orders */
    case Cancelled = 'cancelled';
    /** A code this package does not know */
    case Unknown = 'unknown';

    /** CMI's transaction status table (TRANS_STAT x CHARGE_TYPE_CD). */
    public static function fromCodes(string $statusCode, string $chargeType): self
    {
        $code = strtoupper(\CMI\Support\Values::trim($statusCode));
        if (strtoupper(\CMI\Support\Values::trim($chargeType)) === 'C' && ($code === 'C' || $code === 'S')) {
            return self::Refunded;
        }

        return match ($code) {
            'D' => self::Declined,
            'A' => self::Preauthorized,
            'C' => self::Captured,
            'S' => self::Settled,
            'V' => self::Voided,
            'PN' => self::Pending,
            'R' => self::ReversalRequired,
            'NW' => self::Processing,
            'ERR' => self::Error,
            'CNCL' => self::Cancelled,
            default => self::Unknown,
        };
    }

    /** True when the goods can be shipped (captured or settled payment). */
    public function shipmentPossible(): bool
    {
        return $this === self::Captured || $this === self::Settled;
    }

    /** True for a temporary state: query again later (CMI suggests every 5 minutes). */
    public function transient(): bool
    {
        return $this === self::Pending || $this === self::ReversalRequired || $this === self::Processing;
    }
}
