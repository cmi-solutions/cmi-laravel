<?php

declare(strict_types=1);

namespace CMI\Support;

/**
 * Currencies and languages CMI accepts.
 */
final class Currency
{
    /** Alphabetic code => [numeric code, name, decimals]. */
    public const SUPPORTED = [
        'USD' => ['840', 'United States Dollar', 2],
        'EUR' => ['978', 'Euro', 2],
        'JPY' => ['392', 'Japanese Yen', 0],
        'GBP' => ['826', 'British Pound Sterling', 2],
        'CNY' => ['156', 'Chinese Yuan', 2],
        'AUD' => ['036', 'Australian Dollar', 2],
        'CAD' => ['124', 'Canadian Dollar', 2],
        'CHF' => ['756', 'Swiss Franc', 2],
        'HKD' => ['344', 'Hong Kong Dollar', 2],
        'SGD' => ['702', 'Singapore Dollar', 2],
        'SEK' => ['752', 'Swedish Krona', 2],
        'KRW' => ['410', 'South Korean Won', 0],
        'NOK' => ['578', 'Norwegian Krone', 2],
        'NZD' => ['554', 'New Zealand Dollar', 2],
        'INR' => ['356', 'Indian Rupee', 2],
        'MXN' => ['484', 'Mexican Peso', 2],
        'TWD' => ['901', 'New Taiwan Dollar', 2],
        'ZAR' => ['710', 'South African Rand', 2],
        'BRL' => ['986', 'Brazilian Real', 2],
        'DKK' => ['208', 'Danish Krone', 2],
        'PLN' => ['985', 'Polish Zloty', 2],
        'THB' => ['764', 'Thai Baht', 2],
        'IDR' => ['360', 'Indonesian Rupiah', 2],
        'HUF' => ['348', 'Hungarian Forint', 2],
        'CZK' => ['203', 'Czech Koruna', 2],
        'ILS' => ['376', 'Israeli New Shekel', 2],
        'CLP' => ['152', 'Chilean Peso', 0],
        'PHP' => ['608', 'Philippine Peso', 2],
        'AED' => ['784', 'UAE Dirham', 2],
        'COP' => ['170', 'Colombian Peso', 2],
        'MAD' => ['504', 'Moroccan Dirham', 2],
        'SAR' => ['682', 'Saudi Riyal', 2],
        'TRY' => ['949', 'Turkish Lira', 2],
        'EGP' => ['818', 'Egyptian Pound', 2],
    ];

    public const LANGUAGES = [
        'en', 'tr', 'ar', 'fr', 'de', 'es', 'it', 'pt', 'ru',
        'zh', 'ja', 'ko', 'nl', 'pl', 'sv', 'no', 'da', 'fi',
        'cs', 'el', 'he', 'hi', 'th', 'id', 'vi', 'uk',
    ];

    private const LANGUAGE_NAMES = [
        'ENGLISH' => 'en', 'TURKISH' => 'tr', 'ARABIC' => 'ar', 'FRENCH' => 'fr', 'GERMAN' => 'de',
        'SPANISH' => 'es', 'ITALIAN' => 'it', 'PORTUGUESE' => 'pt', 'RUSSIAN' => 'ru', 'CHINESE' => 'zh',
        'JAPANESE' => 'ja', 'KOREAN' => 'ko', 'DUTCH' => 'nl', 'POLISH' => 'pl', 'SWEDISH' => 'sv',
        'NORWEGIAN' => 'no', 'DANISH' => 'da', 'FINNISH' => 'fi', 'CZECH' => 'cs', 'GREEK' => 'el',
        'HEBREW' => 'he', 'HINDI' => 'hi', 'THAI' => 'th', 'INDONESIAN' => 'id', 'VIETNAMESE' => 'vi',
        'UKRAINIAN' => 'uk',
    ];

    /** Alphabetic code ("MAD") of a currency given as "MAD", "mad" or "504", or null. */
    public static function code(mixed $currency): ?string
    {
        if (!is_string($currency) && !is_int($currency)) {
            return null;
        }
        $text = strtoupper((string) $currency);
        if (isset(self::SUPPORTED[$text])) {
            return $text;
        }
        foreach (self::SUPPORTED as $code => [$numeric]) {
            if ($numeric === $text) {
                return $code;
            }
        }

        return null;
    }

    /** Numeric code ("504") of a currency given as "MAD", "mad" or "504", or null. */
    public static function numeric(mixed $currency): ?string
    {
        $code = self::code($currency);

        return $code === null ? null : self::SUPPORTED[$code][0];
    }

    public static function isSupported(mixed $currency): bool
    {
        return self::code($currency) !== null;
    }

    public static function isMoroccanDirham(mixed $currency): bool
    {
        return self::code($currency) === 'MAD';
    }

    /** Two-letter code from "fr", "FR", "french" or "FRENCH", or null when not supported. */
    public static function language(mixed $lang): ?string
    {
        if (!is_string($lang) || $lang === '') {
            return null;
        }
        $text = Values::trim($lang);
        if (in_array(strtolower($text), self::LANGUAGES, true)) {
            return strtolower($text);
        }

        return self::LANGUAGE_NAMES[strtoupper($text)] ?? null;
    }
}
