<?php

declare(strict_types=1);

namespace CMI\Api;

use RuntimeException;

/**
 * A CMI answer is not a readable CC5Response, or a request value cannot be written.
 *
 * @internal turned into CMIApiException (INVALID_RESPONSE) or CMIValidationException
 */
final class CC5XmlException extends RuntimeException
{
}
