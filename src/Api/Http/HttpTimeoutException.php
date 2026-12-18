<?php

declare(strict_types=1);

namespace CMI\Api\Http;

use RuntimeException;

/** Thrown by an HttpPost when the call did not finish in time. */
final class HttpTimeoutException extends RuntimeException
{
}
