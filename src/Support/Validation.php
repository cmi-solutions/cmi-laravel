<?php

declare(strict_types=1);

namespace CMI\Support;

/**
 * URL, e-mail and phone checks shared by every kit.
 *
 * @internal
 */
final class Validation
{
    private const HOST_SCHEMES = ['http', 'https', 'ws', 'wss', 'ftp'];
    private const BLOCKED_REDIRECT_SCHEMES = ['javascript', 'data', 'vbscript', 'file'];

    /**
     * The URL's scheme (lower case) and host, or null when it is not an absolute URL.
     *
     * @return array{scheme: string, host: string}|null
     */
    public static function parseUrl(mixed $url): ?array
    {
        if (!is_string($url) || $url === '') {
            return null;
        }
        // No whitespace or control character anywhere.
        if (preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
            return null;
        }
        if (preg_match('/^([A-Za-z][A-Za-z0-9+.\-]*):/', $url, $match) !== 1) {
            return null;
        }
        $scheme = strtolower($match[1]);
        $parts = parse_url($url);
        if ($parts === false) {
            return null;
        }
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if (in_array($scheme, self::HOST_SCHEMES, true)) {
            if ($host === '' || !str_starts_with(substr($url, strlen($scheme) + 1), '//')) {
                return null;
            }
        }

        return ['scheme' => $scheme, 'host' => $host];
    }

    public static function isValidUrl(mixed $url): bool
    {
        return self::parseUrl($url) !== null;
    }

    public static function hasHttpProtocol(mixed $url): bool
    {
        $parts = self::parseUrl($url);

        return $parts !== null && in_array($parts['scheme'], ['http', 'https'], true);
    }

    /**
     * HTTPS, or plain HTTP on a local development host (localhost, *.localhost, 127.0.0.1, [::1]),
     * so the gateway, callback and API URLs are never used in clear text over the internet.
     */
    public static function isSecureOrLocalUrl(mixed $url): bool
    {
        $parts = self::parseUrl($url);
        if ($parts === null) {
            return false;
        }
        if ($parts['scheme'] === 'https') {
            return true;
        }
        if ($parts['scheme'] !== 'http') {
            return false;
        }
        $host = $parts['host'];

        return $host === 'localhost' || str_ends_with($host, '.localhost') || $host === '127.0.0.1' || $host === '::1';
    }

    /** http, https, or a safe custom scheme (mobile deeplink such as myapp://success). */
    public static function isValidRedirectUrl(mixed $url): bool
    {
        $parts = self::parseUrl($url);

        return $parts !== null && !in_array($parts['scheme'], self::BLOCKED_REDIRECT_SCHEMES, true);
    }

    public static function isValidEmail(mixed $email): bool
    {
        return is_string($email)
            && preg_match('/^[a-zA-Z0-9]+(?:[._+-][a-zA-Z0-9]+)*@[a-zA-Z0-9]+(?:[.-][a-zA-Z0-9]+)*\.[a-zA-Z]{2,}$/D', $email) === 1;
    }

    /**
     * Digits, spaces, dashes and parentheses, with an optional leading "+": 6 to 20 digits.
     * Leading zeros are allowed (Moroccan numbers such as 0612345678 or 00212612345678).
     */
    public static function isPhoneNumber(string $phone): bool
    {
        $trimmed = Values::trim($phone);
        if (preg_match('/^[+0-9][0-9\s\-()]*$/D', $trimmed) !== 1) {
            return false;
        }
        $cleaned = (string) preg_replace('/[\s\-()]/', '', $trimmed);

        return preg_match('/^\+?[0-9]{6,20}$/D', $cleaned) === 1;
    }

    /** Only the digits 0-9 (no sign, no decimal point). */
    public static function isDigits(string $value): bool
    {
        return preg_match('/^[0-9]+$/D', Values::trim($value)) === 1;
    }
}
