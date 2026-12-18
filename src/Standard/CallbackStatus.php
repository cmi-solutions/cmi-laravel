<?php

declare(strict_types=1);

namespace CMI\Standard;

/**
 * Status of a verified (or refused) callback. The value is what CMI is answered by default,
 * except DECLINED, which is acknowledged with "APPROVED" as in CMI's callback.php.
 */
enum CallbackStatus: string
{
    /** Authentic, approved, confirmation mode "auto": CMI captures. */
    case PostAuth = 'ACTION=POSTAUTH';

    /** Authentic, approved, confirmation mode "manual": the payment stays pre-authorized. */
    case Approved = 'APPROVED';

    /** Authentic callback of a failed attempt (ProcReturnCode other than "00"). */
    case Declined = 'DECLINED';

    /** Missing or wrong HASH, technical error, or the order check refused the payment. */
    case Failure = 'FAILURE';
}
