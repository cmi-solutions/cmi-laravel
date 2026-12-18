<?php

declare(strict_types=1);

namespace CMI\Api\Http;

use RuntimeException;

/** Thrown by an HttpPost when the answer is bigger than CC5Transport::MAX_RESPONSE_BYTES. */
final class ResponseTooLargeException extends RuntimeException
{
}
