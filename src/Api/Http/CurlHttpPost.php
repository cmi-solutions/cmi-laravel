<?php

declare(strict_types=1);

namespace CMI\Api\Http;

use CMI\Api\CC5Transport;
use RuntimeException;
use SensitiveParameter;

/**
 * The default HttpPost, on ext-curl: certificates verified, redirects refused, http(s) only,
 * answers over 1 MB rejected, one deadline for the connection and the whole answer.
 *
 * It does not go through Laravel's Http facade on purpose: the facade's events are recorded by
 * tools such as Telescope, and the request body holds the API password.
 */
final class CurlHttpPost implements HttpPost
{
    public function post(string $url, #[SensitiveParameter] string $body, array $headers, float $timeout): HttpResponse
    {
        $handle = curl_init($url);
        if ($handle === false) {
            throw new RuntimeException('cURL could not be initialised');
        }

        $responseHeaders = [];
        $buffer = '';
        $tooLarge = false;
        $max = CC5Transport::MAX_RESPONSE_BYTES;
        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }
        $milliseconds = max(1, (int) ceil($timeout * 1000));

        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT_MS => $milliseconds,
            CURLOPT_TIMEOUT_MS => $milliseconds,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders, &$tooLarge, $max): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $name = strtolower(trim($parts[0]));
                    $value = trim($parts[1]);
                    $responseHeaders[$name] = $value;
                    if ($name === 'content-length' && ctype_digit($value) && (int) $value > $max) {
                        $tooLarge = true;

                        return 0; // abort the transfer
                    }
                } elseif (str_starts_with($line, 'HTTP/')) {
                    $responseHeaders = []; // a new status line (100 Continue): start over
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($ch, string $data) use (&$buffer, &$tooLarge, $max): int {
                if (strlen($buffer) + strlen($data) > $max) {
                    $tooLarge = true;

                    return 0; // abort the transfer
                }
                $buffer .= $data;

                return strlen($data);
            },
        ]);

        curl_exec($handle);
        $errno = curl_errno($handle);
        $error = curl_error($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        if (PHP_VERSION_ID < 80500) {
            curl_close($handle);
        }

        if ($tooLarge) {
            throw new ResponseTooLargeException('The answer is too large');
        }
        if ($errno === CURLE_OPERATION_TIMEDOUT) {
            throw new HttpTimeoutException('Timed out');
        }
        if ($errno !== 0) {
            throw new RuntimeException($error !== '' ? $error : "cURL error {$errno}");
        }

        /** @var array<string, string> $responseHeaders */
        return new HttpResponse($status, $responseHeaders, $buffer);
    }
}
