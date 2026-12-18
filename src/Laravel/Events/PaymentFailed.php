<?php

declare(strict_types=1);

namespace CMI\Laravel\Events;

use CMI\Standard\CallbackResult;
use CMI\Standard\CallbackStatus;

/**
 * Every other callback, after CMI has been answered:
 *
 * - an authentic decline ($result->verified, status Declined): the customer may try again,
 *   and a later callback for the same order may be approved;
 * - an approved payment your order check refused (verified, status Failure): CMI was answered
 *   FAILURE and did not capture;
 * - a callback with a missing or wrong HASH ($result->verified === false): forged or altered,
 *   ignore its data.
 */
final class PaymentFailed
{
    public function __construct(
        public readonly CallbackResult $result,
    ) {
    }

    /** An authentic decline from CMI (not a forged callback, not a refusal of yours). */
    public function isDecline(): bool
    {
        return $this->result->verified && $this->result->status === CallbackStatus::Declined;
    }
}
