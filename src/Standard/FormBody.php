<?php

declare(strict_types=1);

namespace CMI\Standard;

/**
 * Reads CMI's application/x-www-form-urlencoded callback body exactly as it was sent.
 *
 * PHP's own $_POST (and parse_str()) turn dots and spaces in field names into "_"
 * ("EXTRA.TRXDATE" becomes "EXTRA_TRXDATE"), and frameworks may trim the values. Reading the
 * raw body keeps both names and values intact. A repeated field keeps its last value, like $_POST.
 */
final class FormBody
{
    public const MAX_FIELDS = 2000;

    /** @return array<string, string> */
    public static function parse(string $body): array
    {
        $fields = [];
        $count = 0;
        foreach (explode('&', $body) as $pair) {
            if ($pair === '') {
                continue;
            }
            if (++$count > self::MAX_FIELDS) {
                break;
            }
            $equals = strpos($pair, '=');
            $name = urldecode($equals === false ? $pair : substr($pair, 0, $equals));
            $value = $equals === false ? '' : urldecode(substr($pair, $equals + 1));
            $fields[$name] = $value; // the last value wins
        }

        return $fields;
    }
}
