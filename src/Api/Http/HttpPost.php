<?php

declare(strict_types=1);

namespace CMI\Api\Http;

use SensitiveParameter;

/**
 * Sends one HTTP POST to CMI's XML API. Implement it to use another HTTP client or a proxy.
 *
 * - Throw HttpTimeoutException on a timeout, ResponseTooLargeException for an answer over
 *   CC5Transport::MAX_RESPONSE_BYTES, and any other exception on a network failure.
 * - Never follow redirects: they would resend the API credentials to another URL.
 * - Never log $body: it holds the API password.
 */
interface HttpPost
{
    /**
     * @param array<string, string> $headers
     * @param float                 $timeout seconds allowed for the whole call
     */
    public function post(string $url, #[SensitiveParameter] string $body, array $headers, float $timeout): HttpResponse;
}
