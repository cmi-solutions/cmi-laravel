<?php

declare(strict_types=1);

namespace CMI\Support;

use CMI\Exceptions\CMIValidationException;
use Stringable;

/**
 * Value conversions with fixed rules, so payment requests and callbacks are read the same way
 * whatever the input type: text form, trimming, number parsing, "is it given".
 *
 * @internal
 */
final class Values
{
    /** The whitespace and line terminators trim() removes (Unicode spaces included, unlike PHP's trim()). */
    private const WHITESPACE = '[\x{0009}-\x{000D}\x{0020}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]';

    /** Whitespace and line terminators removed at both ends, Unicode spaces included. */
    public static function trim(string $value): string
    {
        $trimmed = preg_replace('/^' . self::WHITESPACE . '+|' . self::WHITESPACE . '+$/u', '', $value);

        // Not valid UTF-8: only ASCII whitespace can be recognised.
        return $trimmed ?? trim($value, " \t\n\r\v\f");
    }

    /**
     * The text form of a value a payment request can hold (true -> "true", 1.5 -> "1.5").
     *
     * @throws CMIValidationException for a value that has no text form (an object, a resource)
     */
    public static function string(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_string($value) => $value,
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value) => (string) $value,
            is_float($value) => self::numberToString($value),
            is_array($value) => implode(',', array_map(self::string(...), $value)),
            $value instanceof Stringable => (string) $value,
            default => throw new CMIValidationException(
                sprintf('A payment value of type %s cannot be sent to CMI.', get_debug_type($value)),
            ),
        };
    }

    /** A posted form value as text. A repeated field keeps its last value, like $_POST. */
    public static function fieldString(mixed $value): string
    {
        if (is_array($value)) {
            $value = $value === [] ? null : end($value);
        }

        return self::string($value);
    }

    /**
     * Whether a value counts as given: null, false, '', 0, 0.0 and [] do not, but "0" does
     * (unlike PHP's own truthiness).
     */
    public static function truthy(mixed $value): bool
    {
        return !($value === null || $value === false || $value === '' || $value === 0 || $value === 0.0 || $value === []);
    }

    /** A number as its shortest text that reads back to the same number (19.99 * 3 -> "59.97000000000001"). */
    public static function numberToString(float $number): string
    {
        if (is_nan($number)) {
            return 'NaN';
        }
        if (is_infinite($number)) {
            return $number > 0 ? 'Infinity' : '-Infinity';
        }
        if ($number == 0.0) {
            return '0'; // also -0
        }

        // Shortest digits that round-trip.
        $formatted = '';
        for ($precision = 0; $precision <= 16; $precision++) {
            $formatted = sprintf('%.' . $precision . 'e', $number);
            if ((float) $formatted === $number) {
                break;
            }
        }
        [$mantissa, $exponent] = explode('e', $formatted);
        $negative = str_starts_with($mantissa, '-');
        $digits = rtrim(str_replace(['-', '.'], '', $mantissa), '0');
        if ($digits === '') {
            $digits = '0';
        }
        $k = strlen($digits);
        $n = (int) $exponent + 1; // value = 0.digits x 10^n

        if ($k <= $n && $n <= 21) {
            $text = $digits . str_repeat('0', $n - $k);
        } elseif (0 < $n && $n <= 21) {
            $text = substr($digits, 0, $n) . '.' . substr($digits, $n);
        } elseif (-6 < $n && $n <= 0) {
            $text = '0.' . str_repeat('0', -$n) . $digits;
        } else {
            $e = $n - 1;
            $text = $digits[0] . ($k > 1 ? '.' . substr($digits, 1) : '') . 'e' . ($e >= 0 ? '+' : '-') . abs($e);
        }

        return ($negative ? '-' : '') . $text;
    }

    /** The leading number of a value ("10.25abc" -> "10.25"), or null when it does not start with one. */
    public static function numberPrefix(mixed $value): ?string
    {
        $text = self::trim(self::fieldString($value));
        if (preg_match('/^[+-]?(?:Infinity|(?:[0-9]+\.?[0-9]*|\.[0-9]+)(?:[eE][+-]?[0-9]+)?)/', $text, $match) === 1) {
            return $match[0];
        }

        return null;
    }

    /**
     * A value as a number, for checks such as "greater than 0": "" is 0, "0xff" is 255, and a value
     * that is not entirely a number ("10abc", null) is NAN.
     */
    public static function toNumber(mixed $value): float
    {
        if ($value === null) {
            return NAN;
        }
        if (is_bool($value)) {
            return $value ? 1.0 : 0.0;
        }
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (!is_string($value)) {
            return NAN;
        }
        $text = self::trim($value);
        if ($text === '') {
            return 0.0;
        }
        if (preg_match('/^[+-]?(?:(?:[0-9]+\.?[0-9]*|\.[0-9]+)(?:[eE][+-]?[0-9]+)?|Infinity)$/', $text) === 1) {
            if (str_contains($text, 'Infinity')) {
                return str_starts_with($text, '-') ? -INF : INF;
            }

            return (float) $text;
        }
        if (preg_match('/^0[xX][0-9a-fA-F]+$/', $text) === 1) {
            return (float) hexdec($text);
        }

        return NAN;
    }

    /** Length in characters (code points). */
    public static function length(string $value): int
    {
        return mb_strlen($value, 'UTF-8');
    }

    /** The first $length characters (code points). */
    public static function cut(string $value, int $length): string
    {
        return mb_substr($value, 0, $length, 'UTF-8');
    }
}
