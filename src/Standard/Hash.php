<?php

declare(strict_types=1);

namespace CMI\Standard;

use CMI\Support\Values;
use CMI\Support\SecretString;
use SensitiveParameter;

/**
 * CMI "ver3" hash, exactly as in CMI's reference PHP scripts (2.SendData.php, callback.php):
 * field names sorted with natcasesort(), "hash" and "encoding" skipped, "\" then "|" escaped,
 * values joined with "|", the escaped store key appended, then base64(sha512).
 */
final class Hash
{
    /**
     * Hash of a payment request (2.SendData.php). Values are hashed exactly as they are posted
     * to CMI: the builder has already trimmed and cleaned them.
     *
     * @param array<array-key, mixed> $params
     */
    public static function forRequest(array $params, #[SensitiveParameter] string|SecretString $storeKey): string
    {
        return self::compute($params, $storeKey, static fn (string $value): string => $value);
    }

    /**
     * Hash of a callback or okUrl/failUrl request (callback.php): each received value loses one
     * trailing newline and is HTML-entity-decoded, and is not trimmed.
     *
     * @param array<array-key, mixed> $params
     */
    public static function forCallback(array $params, #[SensitiveParameter] string|SecretString $storeKey): string
    {
        return self::compute($params, $storeKey, static fn (string $value): string => html_entity_decode(
            (string) preg_replace("/\n$/", '', $value),
            ENT_QUOTES,
            'UTF-8',
        ));
    }

    /**
     * @param array<array-key, mixed>   $params
     * @param callable(string): string $transform
     */
    private static function compute(array $params, #[SensitiveParameter] string|SecretString $storeKey, callable $transform): string
    {
        // array_keys() gives numeric-looking names ("123") as integers: compare them as text.
        $names = array_map('strval', array_keys($params));
        natcasesort($names); // stable since PHP 8.0

        $hashval = '';
        foreach ($names as $name) {
            $lower = strtolower($name);
            if ($lower === 'hash' || $lower === 'encoding') {
                continue;
            }
            $value = $transform(Values::fieldString($params[$name]));
            $hashval .= self::escape(Sanitizer::applyDocumentRule($value)) . '|';
        }
        $key = $storeKey instanceof SecretString ? $storeKey->getValue() : $storeKey;
        $hashval .= self::escape($key);

        return base64_encode(hash('sha512', $hashval, true));
    }

    private static function escape(string $value): string
    {
        return str_replace('|', '\\|', str_replace('\\', '\\\\', $value));
    }
}
