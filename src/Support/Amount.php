<?php

declare(strict_types=1);

namespace CMI\Support;

use CMI\Exceptions\CMIValidationException;
use Stringable;

/**
 * Amount formatting shared by every kit (payment page fields and API requests).
 */
final class Amount
{
    /**
     * Format an amount for CMI, with exactly 2 decimals.
     *
     * Any number of decimals is accepted. Amounts with more than 2 decimals are rounded half-up
     * to the cent, the way CMI's gateway does it ("125.6578" -> "125.66", "1.005" -> "1.01").
     * The rounding works on the decimal digits, never on a binary float, so the charged amount
     * is known exactly. Prefer string amounts ("150.00"), as Eloquent's decimal cast gives them.
     *
     * @throws CMIValidationException
     */
    public static function format(int|float|string|Stringable $amount): string
    {
        if (is_float($amount)) {
            if (!is_finite($amount)) {
                throw new CMIValidationException('Amount must be a valid finite number');
            }
            // Shortest decimal that round-trips: 1.005 -> "1.005", 19.99 * 3 -> "59.97000000000001".
            $text = Values::numberToString($amount);
        } elseif (is_int($amount)) {
            $text = (string) $amount;
        } else {
            $text = Values::trim((string) $amount);
        }

        if (
            preg_match('/^(-?)([0-9]*)(?:\.([0-9]+))?$/D', $text, $match) !== 1
            || ($match[2] === '' && ($match[3] ?? '') === '')
        ) {
            throw new CMIValidationException(sprintf(
                'Invalid amount format: "%s". Amount must contain only numeric characters (e.g., "220" or "220.50")',
                self::display($amount),
            ));
        }

        $sign = $match[1];
        $fraction = $match[3] ?? '';
        // Whole cents as a digit string, so very long inputs stay exact.
        $cents = ltrim(($match[2] === '' ? '0' : $match[2]) . str_pad(substr($fraction, 0, 2), 2, '0'), '0');
        if ($cents === '') {
            $cents = '0';
        }
        if (strlen($fraction) > 2 && $fraction[2] >= '5') {
            $cents = self::increment($cents); // half-up (away from zero)
        }

        $cents = str_pad($cents, 3, '0', STR_PAD_LEFT);
        $negative = $sign === '-' && trim($cents, '0') !== '';

        return ($negative ? '-' : '') . substr($cents, 0, -2) . '.' . substr($cents, -2);
    }

    /**
     * Whether two amounts are the same to the cent ("150", "150.0", 150 and 150.00 are).
     * Use it to compare CMI's callback amount with your order's amount.
     */
    public static function equals(int|float|string|Stringable $a, int|float|string|Stringable $b): bool
    {
        try {
            return self::format($a) === self::format($b);
        } catch (CMIValidationException) {
            return false;
        }
    }

    /**
     * "9196" (cents) -> "91.96". Null when empty or not a whole number.
     */
    public static function fromCents(?string $value): ?string
    {
        $text = $value === null ? '' : Values::trim($value);
        if ($text === '' || preg_match('/^-?[0-9]+$/D', $text) !== 1) {
            return null;
        }
        $negative = str_starts_with($text, '-');
        $digits = str_pad(ltrim(ltrim($text, '-'), '0'), 3, '0', STR_PAD_LEFT);
        $negative = $negative && trim($digits, '0') !== '';

        return ($negative ? '-' : '') . substr($digits, 0, -2) . '.' . substr($digits, -2);
    }

    /**
     * The leading number of a received amount as an exact decimal string ("10.25" -> "10.25", "abc" -> "0").
     */
    public static function parse(?string $value): string
    {
        $prefix = Values::numberPrefix($value);
        if ($prefix === null || str_contains($prefix, 'Infinity')) {
            return '0';
        }
        if (preg_match('/^([+-]?)([0-9]*)(?:\.([0-9]*))?$/D', $prefix, $m) === 1) {
            $integer = ltrim($m[2], '0');
            $fraction = $m[3] ?? '';
            $text = ($integer === '' ? '0' : $integer) . ($fraction !== '' ? '.' . $fraction : '');

            return ($m[1] === '-' && trim($text, '0.') !== '' ? '-' : '') . $text;
        }

        // Exponent notation ("1e3"): rare in CMI's answers, a float is precise enough.
        return Values::numberToString((float) $prefix);
    }

    private static function increment(string $digits): string
    {
        $i = strlen($digits) - 1;
        while ($i >= 0) {
            if ($digits[$i] !== '9') {
                $digits[$i] = (string) ((int) $digits[$i] + 1);

                return $digits;
            }
            $digits[$i] = '0';
            $i--;
        }

        return '1' . $digits;
    }

    private static function display(int|float|string|Stringable $amount): string
    {
        return is_float($amount) ? Values::numberToString($amount) : (string) $amount;
    }
}
