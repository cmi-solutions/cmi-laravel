<?php

declare(strict_types=1);

namespace CMI\Standard;

use CMI\Support\Values;

/**
 * Cleaning of payment values, as in CMI's reference 2.SendData.php.
 *
 * @internal
 */
final class Sanitizer
{
    /** Trimmed, without < > ' ", cut to $maxLength characters. */
    public static function string(?string $value, int $maxLength = 255): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return Values::cut((string) preg_replace('/[<>\'"]/', '', Values::trim($value)), $maxLength);
    }

    public static function email(string $email): string
    {
        return Values::cut(mb_strtolower(Values::trim($email), 'UTF-8'), 64);
    }

    public static function escapeHtml(string $value): string
    {
        return strtr($value, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '"' => '&quot;', "'" => '&#39;']);
    }

    /**
     * str_without_accents() from CMI's reference 2.SendData.php, unchanged, then trimmed.
     *
     * Accented letters lose their accent (é -> e, Æ -> AE), and every character other than
     * a-z, A-Z, 0-9, "_", space and "-" is removed (so Arabic letters are dropped).
     */
    public static function removeAccents(string $value): string
    {
        $str = htmlentities($value, ENT_NOQUOTES, 'utf-8');
        $str = (string) preg_replace('#&([A-za-z])(?:acute|cedil|caron|circ|grave|orn|ring|slash|th|tilde|uml);#', '\1', $str);
        $str = (string) preg_replace('#&([A-za-z]{2})(?:lig);#', '\1', $str);
        $str = (string) preg_replace('#&[^;]+;#', '', $str);
        $str = (string) preg_replace('/[^a-zA-Z0-9_ -]/s', '', $str);

        return trim($str);
    }

    /**
     * CMI's anti-XSS filter replaces the character that follows "document" with "." before
     * checking the hash (integration guide V2.0, §4.1.4). Applying the same change keeps the
     * hash identical on both sides; it is idempotent ("document.x" is left unchanged).
     */
    public static function applyDocumentRule(string $value): string
    {
        if (stripos($value, 'document') === false) {
            return $value;
        }

        // One character, not one byte; for invalid UTF-8, one byte.
        return preg_replace('/(document)[\s\S]/iu', '$1.', $value)
            ?? (string) preg_replace('/(document)[\s\S]/i', '$1.', $value);
    }
}
