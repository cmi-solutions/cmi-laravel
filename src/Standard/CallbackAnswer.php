<?php

declare(strict_types=1);

namespace CMI\Standard;

/**
 * HTTP status and body to answer CMI with.
 */
final class CallbackAnswer
{
    public function __construct(
        public readonly int $status,
        public readonly string $body,
    ) {
    }
}
