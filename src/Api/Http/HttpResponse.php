<?php

declare(strict_types=1);

namespace CMI\Api\Http;

/**
 * What an HttpPost returns.
 */
final class HttpResponse
{
    /**
     * @param array<string, string> $headers response headers, names in lower case
     */
    public function __construct(
        public readonly int $status,
        public readonly array $headers = [],
        public readonly string $body = '',
    ) {
    }
}
