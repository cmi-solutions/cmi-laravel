<?php

declare(strict_types=1);

namespace CMI\Exceptions;

use InvalidArgumentException;

/**
 * A setting or a payment request field is missing or invalid.
 *
 * Thrown before anything is sent to CMI, so it is always safe to fix and retry.
 * Messages never contain a secret (store key, API password).
 */
final class CMIValidationException extends InvalidArgumentException implements CMIException
{
}
