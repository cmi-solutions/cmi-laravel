<?php

declare(strict_types=1);

namespace CMI\Standard;

/**
 * What CMI is answered for an approved payment.
 */
enum ConfirmationMode: string
{
    /** Approved payments are captured: CMI is answered ACTION=POSTAUTH. */
    case Auto = 'auto';

    /** Approved payments stay pre-authorized (APPROVED): capture them later (API kit or back office). */
    case Manual = 'manual';
}
