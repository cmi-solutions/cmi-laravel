<?php

declare(strict_types=1);

namespace CMI\Api;

use Closure;
use CMI\Api\Http\CurlHttpPost;
use CMI\Api\Http\HttpPost;
use CMI\Api\Http\HttpResponse;
use CMI\Api\Http\HttpTimeoutException;
use CMI\Api\Http\ResponseTooLargeException;
use CMI\Exceptions\CMIApiException;
use CMI\Exceptions\CMIValidationException;
use CMI\Support\Values;
use CMI\Support\Log;
use CMI\Support\SecretString;
use CMI\Support\Validation;
use SensitiveParameter;
use Throwable;

/**
 * Sends one CC5Request to CMI's XML API and reads the CC5Response.
 *
 * - The request is posted as the form field DATA=<?xml ...?><CC5Request>...</CC5Request>, with
 *   the API user's Name, Password and ClientId first.
 * - https only (plain http only for localhost); redirects are refused, so the credentials are
 *   never resent to another URL.
 * - One attempt only: nothing is retried automatically (see CMIApiException).
 *
 * @internal
 */
final class CC5Transport
{
    public const DEFAULT_TIMEOUT = 30.0;
    public const MAX_TIMEOUT = 300.0;
    /** CMI's answers are a few kilobytes; anything far bigger is not a CC5Response. */
    public const MAX_RESPONSE_BYTES = 1048576;
    public const MAX_CLIENT_ID_LENGTH = 15;
    public const MAX_CREDENTIAL_LENGTH = 255;

    private readonly string $apiUrl;
    private readonly string $clientId;
    private readonly string $username;
    private readonly SecretString $password;
    private readonly float $timeout;
    private readonly HttpPost|Closure $http;

    /**
     * @param HttpPost|(Closure(string, string, array<string, string>, float): HttpResponse)|null $http
     */
    public function __construct(
        mixed $apiUrl,
        mixed $clientId,
        mixed $username,
        #[SensitiveParameter] mixed $password,
        mixed $timeout = self::DEFAULT_TIMEOUT,
        HttpPost|Closure|null $http = null,
    ) {
        $api = self::requireText($apiUrl, 'apiUrl', 2048);
        if (!Validation::isSecureOrLocalUrl($api)) {
            throw new CMIValidationException("apiUrl must be an https:// URL (plain http only for localhost), got \"{$api}\".");
        }
        $this->apiUrl = $api;
        $this->clientId = self::requireText($clientId, 'clientId', self::MAX_CLIENT_ID_LENGTH);
        $this->username = self::requireText($username, 'username', self::MAX_CREDENTIAL_LENGTH);
        // The password is not trimmed: spaces around it may be part of it.
        if (!is_string($password) || $password === '') {
            throw new CMIValidationException('password is required and must be a non-empty string.');
        }
        $this->password = new SecretString(self::requireText($password, 'password', self::MAX_CREDENTIAL_LENGTH, false));

        if (is_numeric($timeout) && !is_string($timeout)) {
            $timeout = (float) $timeout;
        }
        if (!is_float($timeout) || !is_finite($timeout) || $timeout <= 0 || $timeout > self::MAX_TIMEOUT) {
            throw new CMIValidationException(sprintf(
                'timeout must be a number of seconds greater than 0 and at most %s.',
                Values::numberToString(self::MAX_TIMEOUT),
            ));
        }
        $this->timeout = $timeout;
        $this->http = $http ?? new CurlHttpPost();
    }

    /** A required text setting: trimmed, not empty, not too long, no control characters. */
    public static function requireText(mixed $value, string $name, int $maxLength, bool $trim = true): string
    {
        if (!is_string($value) || Values::trim($value) === '') {
            throw new CMIValidationException("{$name} is required and must be a non-empty string.");
        }
        $text = $trim ? Values::trim($value) : $value;
        if (Values::length($text) > $maxLength) {
            throw new CMIValidationException("{$name} must be at most {$maxLength} characters.");
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $text) === 1) {
            throw new CMIValidationException("{$name} must not contain control characters (line breaks, tabs, invisible characters).");
        }

        return $text;
    }

    /**
     * Non-secret settings, for logs and dumps.
     *
     * @return array{apiUrl: string, clientId: string, username: string, password: string, timeout: float}
     */
    public function describe(): array
    {
        return [
            'apiUrl' => $this->apiUrl,
            'clientId' => $this->clientId,
            'username' => $this->username,
            'password' => SecretString::MASK,
            'timeout' => $this->timeout,
        ];
    }

    /**
     * Send one CC5Request (credentials first, then $elements) and read the CC5Response.
     *
     * @param list<array{0: string, 1: string|list<array{0: string, 1: mixed}>}> $elements
     *
     * @return array{fields: array<string, string>, extra: array<string, string>}
     *
     * @throws CMIApiException       when no usable answer comes back. Never retries.
     * @throws CMIValidationException when a request value cannot be written as XML (nothing was sent)
     */
    public function send(string $operation, string $orderId, array $elements): array
    {
        $headers = [
            'Content-Type' => 'application/x-www-form-urlencoded; charset=UTF-8',
            'Accept' => 'application/xml, text/xml, */*',
        ];

        // The request body (which holds the password) is never kept in a local variable of this
        // frame, and the HTTP client's exceptions are never chained, so error reporters do not
        // see it.
        try {
            $response = $this->http instanceof HttpPost
                ? $this->http->post($this->apiUrl, $this->encode($elements), $headers, $this->timeout)
                : self::callClosure($this->http, $this->apiUrl, $this->encode($elements), $headers, $this->timeout);
        } catch (HttpTimeoutException) {
            Log::warning("CMI API {$operation} for order {$orderId}: timed out");

            throw new CMIApiException(
                CMIApiException::TIMEOUT,
                $operation,
                sprintf('CMI API %s timed out after %s s.', $operation, Values::numberToString($this->timeout)),
            );
        } catch (ResponseTooLargeException) {
            throw $this->tooLarge($operation, $orderId);
        } catch (CC5XmlException $error) { // a request value XML cannot carry: nothing was sent
            throw new CMIValidationException($error->getMessage());
        } catch (Throwable $error) { // any other failure is NETWORK
            Log::warning("CMI API {$operation} for order {$orderId}: network error");
            $reason = $error->getMessage() !== '' ? $error->getMessage() : $error::class;

            throw new CMIApiException(CMIApiException::NETWORK, $operation, "CMI API {$operation} failed: {$reason}.");
        }

        if ($response->status < 200 || $response->status >= 300) {
            Log::warning("CMI API {$operation} for order {$orderId}: HTTP {$response->status}");

            throw new CMIApiException(
                CMIApiException::HTTP_STATUS,
                $operation,
                "CMI API {$operation} answered HTTP {$response->status}.",
                $response->status,
            );
        }
        if (strlen($response->body) > self::MAX_RESPONSE_BYTES) {
            throw $this->tooLarge($operation, $orderId);
        }

        $headersLower = array_change_key_case($response->headers, CASE_LOWER);
        $text = self::toUtf8($response->body, self::charset($headersLower, $response->body));
        try {
            $answer = CC5Xml::parseResponse($text);
        } catch (CC5XmlException $error) {
            Log::warning("CMI API {$operation} for order {$orderId}: invalid answer ({$error->getMessage()})");

            throw new CMIApiException(CMIApiException::INVALID_RESPONSE, $operation, "CMI API {$operation}: {$error->getMessage()}");
        }

        Log::debug(sprintf(
            'CMI API %s for order %s: %s (%s)',
            $operation,
            $orderId,
            $answer['fields']['Response'] ?? '?',
            $answer['fields']['ProcReturnCode'] ?? '?',
        ));

        return $answer;
    }

    /** @param list<array{0: string, 1: string|list<array{0: string, 1: mixed}>}> $elements */
    private function encode(array $elements): string
    {
        return http_build_query(['DATA' => CC5Xml::buildRequest([
            ['Name', $this->username],
            ['Password', $this->password->getValue()],
            ['ClientId', $this->clientId],
            ...$elements,
        ])], '', '&', PHP_QUERY_RFC1738);
    }

    private function tooLarge(string $operation, string $orderId): CMIApiException
    {
        Log::warning("CMI API {$operation} for order {$orderId}: invalid answer (too large)");

        return new CMIApiException(CMIApiException::INVALID_RESPONSE, $operation, "CMI API {$operation}: The CMI answer is too large.");
    }

    /**
     * Charset: the Content-Type header, else the XML declaration, else UTF-8.
     *
     * @param array<string, string> $headers
     */
    private static function charset(array $headers, string $body): string
    {
        if (preg_match('/charset=["\']?([\w-]+)/i', $headers['content-type'] ?? '', $match) === 1) {
            return $match[1];
        }
        if (preg_match('/<\?xml[^>]*encoding=["\']([\w-]+)["\']/i', substr($body, 0, 200), $match) === 1) {
            return $match[1];
        }

        return 'UTF-8';
    }

    /**
     * Call a closure transport; anything but an HttpResponse is a NETWORK error.
     *
     * @param array<string, string> $headers
     */
    private static function callClosure(Closure $http, string $url, #[SensitiveParameter] string $body, array $headers, float $timeout): HttpResponse
    {
        $response = $http($url, $body, $headers, $timeout);
        if (!$response instanceof HttpResponse) {
            throw new \UnexpectedValueException('the HTTP client returned no response');
        }

        return $response;
    }

    private static function toUtf8(string $body, string $charset): string
    {
        $charset = strtoupper($charset);
        if ($charset !== 'UTF-8' && $charset !== 'UTF8' && in_array($charset, array_map('strtoupper', mb_list_encodings()), true)) {
            $converted = mb_convert_encoding($body, 'UTF-8', $charset);
            if (is_string($converted)) {
                return $converted;
            }
        }

        return mb_scrub($body, 'UTF-8');
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return $this->describe();
    }
}
