<?php

declare(strict_types=1);

namespace CMI\Api;

use CMI\Support\Values;

/**
 * CC5 XML: the request builder and a small reader for CMI's CC5Response.
 *
 * CMI's responses are flat: a <CC5Response> root, simple elements, and one <Extra> element whose
 * children are simple elements too. The reader handles exactly that shape, without libxml. It
 * refuses DOCTYPE and entity declarations, so no entity expansion (XXE, "billion laughs") can
 * happen, and it is a single forward scan whose time grows linearly with the answer's size. Deep
 * nesting and huge element counts are refused, so memory use stays small.
 *
 * @internal
 */
final class CC5Xml
{
    /** CMI's answers are 3 levels deep (CC5Response > Extra > item). */
    public const MAX_DEPTH = 16;

    /** CMI's answers have a few dozen elements. */
    public const MAX_ELEMENTS = 10000;

    /**
     * <?xml ...?><CC5Request>...</CC5Request> from ordered elements.
     *
     * @param list<array{0: string, 1: string|list<array{0: string, 1: mixed}>}> $elements
     *
     * @throws CC5XmlException for a value XML cannot carry
     */
    public static function buildRequest(array $elements): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>' . self::writeNode('CC5Request', $elements);
    }

    /** Escape text for an XML element. */
    public static function escape(string $value): string
    {
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]|\x{FFFE}|\x{FFFF}/u', $value) !== 0) {
            // A control character, or not valid UTF-8 (preg_match() gives false).
            throw new CC5XmlException('A request value contains a control character that XML does not allow.');
        }

        return str_replace(['&', '<', '>', '"', "'"], ['&amp;', '&lt;', '&gt;', '&quot;', '&apos;'], $value);
    }

    private static function writeNode(string $name, mixed $node): string
    {
        if (preg_match('/^[A-Za-z_][\w.\-]*$/D', $name) !== 1) {
            throw new CC5XmlException("Invalid XML element name: {$name}");
        }
        if (is_string($node)) {
            return "<{$name}>" . self::escape($node) . "</{$name}>";
        }
        $inner = '';
        foreach ((array) $node as $child) {
            /** @var array{0: string, 1: mixed} $child */
            $inner .= self::writeNode($child[0], $child[1]);
        }

        return "<{$name}>{$inner}</{$name}>";
    }

    /**
     * Read a CC5Response. Element names are kept as sent; when an element repeats, the last one
     * wins. Values are entity-decoded and trimmed (tabs kept: TRXn lines are tab-separated).
     *
     * @return array{fields: array<string, string>, extra: array<string, string>}
     *
     * @throws CC5XmlException
     */
    public static function parseResponse(string $xml): array
    {
        $source = str_starts_with($xml, "\u{FEFF}") ? substr($xml, 3) : $xml; // byte order mark
        // Node i is ($names[i], $texts[i], $children[i]); node 0 is the document.
        $names = ['#document'];
        $texts = [''];
        $children = [[]];
        $stack = [0];
        $length = strlen($source);
        $i = 0;

        while ($i < $length) {
            $lt = strpos($source, '<', $i);
            $textEnd = $lt === false ? $length : $lt;
            $current = $stack[count($stack) - 1];
            if ($textEnd > $i) {
                $texts[$current] .= self::decodeEntities(substr($source, $i, $textEnd - $i));
            }
            if ($lt === false) {
                break;
            }

            if (substr_compare($source, '<!--', $lt, 4) === 0) {
                $end = strpos($source, '-->', $lt + 4);
                if ($end === false) {
                    throw self::notWellFormed('unclosed comment');
                }
                $i = $end + 3;

                continue;
            }
            if (substr_compare($source, '<![CDATA[', $lt, 9) === 0) {
                $end = strpos($source, ']]>', $lt + 9);
                if ($end === false) {
                    throw self::notWellFormed('unclosed CDATA section');
                }
                $texts[$current] .= substr($source, $lt + 9, $end - $lt - 9);
                $i = $end + 3;

                continue;
            }
            if (substr_compare($source, '<?', $lt, 2) === 0) {
                $end = strpos($source, '?>', $lt + 2);
                if ($end === false) {
                    throw self::notWellFormed('unclosed processing instruction');
                }
                $i = $end + 2;

                continue;
            }
            if (substr_compare($source, '<!', $lt, 2) === 0) {
                // <!DOCTYPE ...>, <!ENTITY ...>: refused, so no entity expansion can happen.
                throw new CC5XmlException('The CMI response contains a DOCTYPE or ENTITY declaration, which is refused.');
            }

            $gt = strpos($source, '>', $lt + 1);
            if ($gt === false) {
                throw self::notWellFormed('unclosed tag');
            }
            $nextLt = strpos($source, '<', $lt + 1);
            if ($nextLt !== false && $nextLt < $gt) {
                throw self::notWellFormed('"<" inside a tag');
            }

            $start = $lt + 1;
            $end = $gt;
            while ($start < $end && self::isSpace($source[$start])) {
                $start++;
            }
            $closing = $start < $end && $source[$start] === '/';
            if ($closing) {
                $start++;
            }
            while ($start < $end && self::isSpace($source[$end - 1])) {
                $end--;
            }
            $selfClosing = !$closing && $end > $start && $source[$end - 1] === '/';
            if ($selfClosing) {
                $end--;
            }
            while ($start < $end && self::isSpace($source[$start])) {
                $start++;
            }
            $nameEnd = $start;
            while ($nameEnd < $end && !self::isSpace($source[$nameEnd])) {
                $nameEnd++;
            }
            $name = substr($source, $start, $nameEnd - $start); // attributes are ignored
            if (preg_match('/^[A-Za-z_][\w.:\-]*$/D', $name) !== 1) {
                throw self::notWellFormed('invalid tag <' . substr($source, $lt + 1, min($gt, $lt + 40) - $lt - 1) . '>');
            }
            if ($closing && $nameEnd < $end) {
                throw self::notWellFormed("unexpected text in </{$name}>");
            }

            if ($closing) {
                if ($names[$current] !== $name || count($stack) === 1) {
                    throw self::notWellFormed("unexpected </{$name}>");
                }
                array_pop($stack);
            } else {
                if (count($names) > self::MAX_ELEMENTS) {
                    throw new CC5XmlException('The CMI response has too many elements.');
                }
                if (!$selfClosing && count($stack) > self::MAX_DEPTH) {
                    throw new CC5XmlException('The CMI response is nested too deeply.');
                }
                $index = count($names);
                $names[] = $name;
                $texts[] = '';
                $children[] = [];
                $children[$current][] = $index;
                if (!$selfClosing) {
                    $stack[] = $index;
                }
            }
            $i = $gt + 1;
        }

        if (count($stack) !== 1) {
            throw self::notWellFormed('<' . $names[$stack[count($stack) - 1]] . '> is not closed');
        }
        $top = $children[0];
        if (count($top) !== 1 || Values::trim($texts[0]) !== '') {
            throw new CC5XmlException('The CMI response must have exactly one root element.');
        }
        $root = $top[0];
        if ($names[$root] !== 'CC5Response') {
            throw new CC5XmlException("Expected a <CC5Response>, got <{$names[$root]}>.");
        }

        $fields = [];
        $extra = [];
        foreach ($children[$root] as $child) {
            if ($names[$child] === 'Extra') {
                foreach ($children[$child] as $item) {
                    $extra[$names[$item]] = self::trimValue($texts[$item]);
                }
            } else {
                $fields[$names[$child]] = self::trimValue($texts[$child]);
            }
        }

        return ['fields' => $fields, 'extra' => $extra];
    }

    private static function decodeEntities(string $text): string
    {
        if (!str_contains($text, '&')) {
            return $text;
        }

        return (string) preg_replace_callback(
            '/&(#x[0-9a-fA-F]+|#[0-9]+|lt|gt|amp|quot|apos);/',
            static function (array $match): string {
                $entity = $match[1];
                $named = ['lt' => '<', 'gt' => '>', 'amp' => '&', 'quot' => '"', 'apos' => "'"];
                if (isset($named[$entity])) {
                    return $named[$entity];
                }
                $code = $entity[1] === 'x' ? hexdec(substr($entity, 2)) : (int) substr($entity, 1);
                if (!is_int($code) || $code > 0x10FFFF || ($code >= 0xD800 && $code <= 0xDFFF)) {
                    throw new CC5XmlException('Invalid character reference in the CMI response.');
                }

                return mb_chr($code, 'UTF-8');
            },
            $text,
        );
    }

    private static function isSpace(string $char): bool
    {
        return $char === ' ' || $char === "\t" || $char === "\n" || $char === "\r";
    }

    /** Trims spaces and line breaks around a value, but keeps tabs: TRXn lines are tab-separated. */
    private static function trimValue(string $text): string
    {
        return trim($text, " \n\r");
    }

    private static function notWellFormed(string $detail): CC5XmlException
    {
        return new CC5XmlException("The CMI response is not well-formed XML ({$detail}).");
    }
}
