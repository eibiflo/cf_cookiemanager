<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Utility;

/**
 * Finds elements and opening tags in an HTML string by their byte offsets, without a DOM parser.
 *
 * A DOM parser rewrites the whole document (doctype, closing tags it adds, SVG, attribute
 * quoting), so the middleware only replaces the byte ranges found here and leaves every other
 * byte as the page wrote it. Searching is stripos() based, a tag is parsed only where a search
 * hit is.
 *
 * The text of script, style, textarea, title, xmp, noembed and noframes elements and every
 * comment is not markup: a "<form" or a "data-cf-block" inside an inline script is skipped.
 * These ranges are computed once per document (rawTextRanges()) and handed to the finders.
 *
 * Opening tags are matched quote aware, so a ">" inside an attribute value does not end the tag.
 * A tag with an unbalanced quote is not a tag here.
 */
final class HtmlTagWalker
{
    /**
     * Elements whose content is text for the browser, never markup.
     */
    public const RAW_TEXT_ELEMENTS = ['script', 'style', 'textarea', 'title', 'xmp', 'noembed', 'noframes'];

    /**
     * Elements without a closing tag.
     */
    public const VOID_ELEMENTS = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr'];

    /**
     * One opening tag from its "<" to its ">", quote aware. Group 1 is the tag name, group 2
     * the attribute part. Possessive quantifiers keep it linear on long tags.
     */
    private const OPENING_TAG = '/\G<([a-zA-Z][a-zA-Z0-9:._-]*+)(?=[\s\/>])((?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+)>/';

    /**
     * The ranges [start, end) of the document that are text and not markup: the content of the
     * raw text elements and every comment, sorted by start.
     *
     * @return list<array{0: int, 1: int}>
     */
    public static function rawTextRanges(string $html): array
    {
        if (!str_contains($html, '<')) {
            return [];
        }

        // One pass over the document: a comment up to "-->", or a raw text element from its
        // opening tag to its closing tag (or the end of the document). Group 3 is the text.
        $names = implode('|', self::RAW_TEXT_ELEMENTS);
        $pattern = '/<!--.*?(?:-->|\z)|(<(' . $names . ')(?=[\s\/>])(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>)(.*?)(?=<\/\2|\z)/is';
        if (preg_match_all($pattern, $html, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
            return [];
        }

        $ranges = [];
        foreach ($matches as $match) {
            if (isset($match[3]) && $match[3][1] !== -1) {
                if ($match[3][0] !== '') {
                    $ranges[] = [$match[3][1], $match[3][1] + strlen($match[3][0])];
                }
                continue;
            }
            $ranges[] = [$match[0][1], $match[0][1] + strlen($match[0][0])];
        }

        return $ranges;
    }

    /**
     * Whether an offset lies inside one of the ranges of rawTextRanges().
     *
     * @param list<array{0: int, 1: int}> $ranges
     */
    public static function isInRanges(int $offset, array $ranges): bool
    {
        $low = 0;
        $high = count($ranges) - 1;
        while ($low <= $high) {
            $middle = intdiv($low + $high, 2);
            if ($offset < $ranges[$middle][0]) {
                $high = $middle - 1;
            } elseif ($offset >= $ranges[$middle][1]) {
                $low = $middle + 1;
            } else {
                return true;
            }
        }

        return false;
    }

    /**
     * The opening tag that starts exactly at this offset, or null if there is none.
     *
     * @return array{name: string, start: int, end: int, raw: string}|null name in lower case,
     *         end is the offset right after ">"
     */
    public static function openingTagAt(string $html, int $offset): ?array
    {
        if (preg_match(self::OPENING_TAG, $html, $match, 0, $offset) !== 1) {
            return null;
        }

        return [
            'name' => strtolower($match[1]),
            'start' => $offset,
            'end' => $offset + strlen($match[0]),
            'raw' => $match[0],
        ];
    }

    /**
     * Every element of one tag name outside raw text, in document order.
     *
     * @param list<array{0: int, 1: int}> $rawTextRanges see rawTextRanges()
     * @return list<array{name: string, start: int, openEnd: int, end: int|null, tag: string}>
     *         end is the offset right after the closing tag, null if the element is never closed
     */
    public static function findElements(string $html, string $tagName, array $rawTextRanges): array
    {
        $tagName = strtolower($tagName);
        $elements = [];
        $offset = 0;
        $needle = '<' . $tagName;

        while (($position = stripos($html, $needle, $offset)) !== false) {
            $offset = $position + 1;
            if (!self::endsTagName($html, $position + strlen($needle)) || self::isInRanges($position, $rawTextRanges)) {
                continue;
            }

            $tag = self::openingTagAt($html, $position);
            if ($tag === null) {
                continue;
            }

            $elements[] = [
                'name' => $tag['name'],
                'start' => $position,
                'openEnd' => $tag['end'],
                'end' => self::elementEnd($html, $tag['name'], $tag['end'], $rawTextRanges),
                'tag' => $tag['raw'],
            ];
            $offset = $tag['end'];
        }

        return $elements;
    }

    /**
     * Every element whose opening tag carries this attribute, outside raw text, in document order.
     *
     * @param list<array{0: int, 1: int}> $rawTextRanges see rawTextRanges()
     * @return list<array{name: string, start: int, openEnd: int, end: int|null, tag: string}>
     */
    public static function findElementsWithAttribute(string $html, string $attribute, array $rawTextRanges): array
    {
        $attribute = strtolower($attribute);
        $elements = [];
        $seen = [];
        $offset = 0;

        while (($position = stripos($html, $attribute, $offset)) !== false) {
            $offset = $position + 1;
            $before = $position > 0 ? $html[$position - 1] : '';
            if (!ctype_space($before) || !self::endsAttributeName($html, $position + strlen($attribute))) {
                continue;
            }
            if (self::isInRanges($position, $rawTextRanges)) {
                continue;
            }

            // The opening tag around the hit. An attribute value before it may hold a "<", so a few
            // "<" further back are tried too, and the earliest tag that spans the hit wins.
            $tag = null;
            $searchEnd = $position;
            for ($attempt = 0; $attempt < 5 && $searchEnd > 0; $attempt++) {
                $tagStart = strrpos($html, '<', $searchEnd - strlen($html) - 1);
                if ($tagStart === false) {
                    break;
                }
                $candidate = self::openingTagAt($html, $tagStart);
                if ($candidate !== null && $candidate['end'] > $position) {
                    $tag = $candidate;
                }
                $searchEnd = $tagStart;
            }

            if ($tag === null || isset($seen[$tag['start']]) || self::attribute(self::parseAttributes($tag['raw']), $attribute) === null) {
                continue;
            }
            $tagStart = $tag['start'];

            $seen[$tagStart] = true;
            $elements[] = [
                'name' => $tag['name'],
                'start' => $tagStart,
                'openEnd' => $tag['end'],
                'end' => self::elementEnd($html, $tag['name'], $tag['end'], $rawTextRanges),
                'tag' => $tag['raw'],
            ];
            $offset = $tag['end'];
        }

        return $elements;
    }

    /**
     * The offset right after the closing tag that belongs to an opening tag, counting nested
     * elements of the same name. A void element ends with its opening tag.
     *
     * @param list<array{0: int, 1: int}> $rawTextRanges
     * @return int|null null if the element is never closed
     */
    public static function elementEnd(string $html, string $tagName, int $openEnd, array $rawTextRanges): ?int
    {
        $tagName = strtolower($tagName);
        // In HTML only a void element ends with its opening tag, "<div />" opens a div
        if (in_array($tagName, self::VOID_ELEMENTS, true)) {
            return $openEnd;
        }

        if (in_array($tagName, self::RAW_TEXT_ELEMENTS, true)) {
            $close = stripos($html, '</' . $tagName, $openEnd);
            if ($close === false) {
                return null;
            }
            $gt = strpos($html, '>', $close);
            return $gt === false ? null : $gt + 1;
        }

        $depth = 1;
        $offset = $openEnd;
        $open = '<' . $tagName;
        $close = '</' . $tagName;

        while (true) {
            $nextOpen = stripos($html, $open, $offset);
            $nextClose = stripos($html, $close, $offset);
            if ($nextClose === false) {
                return null;
            }

            if ($nextOpen !== false && $nextOpen < $nextClose) {
                $offset = $nextOpen + 1;
                if (self::endsTagName($html, $nextOpen + strlen($open)) && !self::isInRanges($nextOpen, $rawTextRanges)) {
                    $tag = self::openingTagAt($html, $nextOpen);
                    if ($tag !== null) {
                        $offset = $tag['end'];
                        $depth++;
                    }
                }
                continue;
            }

            $offset = $nextClose + 1;
            if (!self::endsTagName($html, $nextClose + strlen($close)) || self::isInRanges($nextClose, $rawTextRanges)) {
                continue;
            }

            $depth--;
            if ($depth === 0) {
                $gt = strpos($html, '>', $nextClose);
                return $gt === false ? null : $gt + 1;
            }
        }
    }

    /**
     * Every opening tag of a fragment in document order. Comments and the content of raw text
     * elements are skipped, the opening tag of a raw text element (a script) is returned.
     *
     * @return list<array{name: string, start: int, end: int, raw: string}>
     */
    public static function openingTags(string $html): array
    {
        $tags = [];
        $offset = 0;
        $length = strlen($html);

        while ($offset < $length && ($lt = strpos($html, '<', $offset)) !== false) {
            if (substr_compare($html, '<!--', $lt, 4) === 0) {
                $end = strpos($html, '-->', $lt + 4);
                $offset = $end === false ? $length : $end + 3;
                continue;
            }

            $next = $html[$lt + 1] ?? '';
            if ($next === '!' || $next === '?' || $next === '/') {
                $gt = strpos($html, '>', $lt);
                $offset = $gt === false ? $length : $gt + 1;
                continue;
            }

            $tag = self::openingTagAt($html, $lt);
            if ($tag === null) {
                $offset = $lt + 1;
                continue;
            }

            $tags[] = $tag;
            $offset = $tag['end'];

            if (in_array($tag['name'], self::RAW_TEXT_ELEMENTS, true)) {
                $close = stripos($html, '</' . $tag['name'], $offset);
                $offset = $close === false ? $length : $close;
            }
        }

        return $tags;
    }

    /**
     * The attributes of an opening tag, in their order.
     *
     * Handles double, single and missing quotes and attributes without a value. value is the raw
     * text between the quotes (entities not decoded), raw the attribute as written.
     *
     * @return list<array{name: string, value: string, quote: string, raw: string}>
     */
    public static function parseAttributes(string $openingTag): array
    {
        if (preg_match('/^<[a-zA-Z][a-zA-Z0-9:._-]*+((?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+)>/s', $openingTag, $match) !== 1) {
            return [];
        }

        preg_match_all(
            '/([^\s"\'>\/=]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+)))?/s',
            $match[1],
            $tokens,
            PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL
        );

        $attributes = [];
        foreach ($tokens as $token) {
            $quote = '';
            $value = '';
            if (($token[2] ?? null) !== null) {
                $quote = '"';
                $value = $token[2];
            } elseif (($token[3] ?? null) !== null) {
                $quote = "'";
                $value = $token[3];
            } elseif (($token[4] ?? null) !== null) {
                $value = $token[4];
            }
            $attributes[] = ['name' => $token[1], 'value' => $value, 'quote' => $quote, 'raw' => $token[0]];
        }

        return $attributes;
    }

    /**
     * The first attribute of that name (case-insensitive), as parseAttributes() returns it.
     *
     * @param list<array{name: string, value: string, quote: string, raw: string}> $attributes
     * @return array{name: string, value: string, quote: string, raw: string}|null
     */
    public static function attribute(array $attributes, string $name): ?array
    {
        $name = strtolower($name);
        foreach ($attributes as $attribute) {
            if (strtolower($attribute['name']) === $name) {
                return $attribute;
            }
        }

        return null;
    }

    /**
     * The decoded value of an attribute, null if the tag does not carry it.
     *
     * @param list<array{name: string, value: string, quote: string, raw: string}> $attributes
     */
    public static function attributeValue(array $attributes, string $name): ?string
    {
        $attribute = self::attribute($attributes, $name);

        return $attribute === null ? null : html_entity_decode($attribute['value'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Whether the class attribute holds this class as one of its tokens.
     *
     * @param list<array{name: string, value: string, quote: string, raw: string}> $attributes
     */
    public static function hasClass(array $attributes, string $class): bool
    {
        $value = self::attributeValue($attributes, 'class');
        if ($value === null) {
            return false;
        }

        return in_array($class, preg_split('/\s+/', trim($value)) ?: [], true);
    }

    /**
     * Rewrites an opening tag: attributes in $remove go, attributes in $set get their value (in
     * place if the tag has them, else appended), every other attribute stays as written.
     *
     * A value in $set is the raw attribute text with its quote, as parseAttributes() returns
     * it, or true for an attribute without value. The caller escapes new values.
     *
     * @param array<string, array{value: string, quote: string}|true> $set attribute name => value
     * @param list<string> $remove attribute names
     */
    public static function modifyTag(string $openingTag, array $set, array $remove = []): string
    {
        if (preg_match('/^<([a-zA-Z][a-zA-Z0-9:._-]*+)/', $openingTag, $nameMatch) !== 1) {
            return $openingTag;
        }

        $attributes = self::parseAttributes($openingTag);
        $last = $attributes === [] ? null : $attributes[count($attributes) - 1];
        // "<img src=x/>": an unquoted value takes the slash, the tag is not self-closing
        $selfClosing = str_ends_with(rtrim(substr($openingTag, 0, -1)), '/')
            && !($last !== null && $last['quote'] === '' && str_ends_with($last['value'], '/'));
        $remove = array_map('strtolower', $remove);
        $setLower = [];
        foreach ($set as $name => $value) {
            $setLower[strtolower($name)] = [$name, $value];
        }

        $parts = [];
        $done = [];
        foreach ($attributes as $attribute) {
            $lower = strtolower($attribute['name']);
            if (in_array($lower, $remove, true) || isset($done[$lower])) {
                continue;
            }
            if (isset($setLower[$lower])) {
                $parts[] = self::renderAttribute($attribute['name'], $setLower[$lower][1]);
                $done[$lower] = true;
                continue;
            }
            $parts[] = $attribute['raw'];
        }

        foreach ($setLower as $lower => [$name, $value]) {
            if (!isset($done[$lower])) {
                $parts[] = self::renderAttribute($name, $value);
            }
        }

        return '<' . $nameMatch[1] . ($parts === [] ? '' : ' ' . implode(' ', $parts)) . ($selfClosing ? ' />' : '>');
    }

    /**
     * Replaces byte ranges of a string at once, so earlier replacements never shift later offsets.
     *
     * @param list<array{0: int, 1: int, 2: string}> $replacements start, end (exclusive), new text,
     *        ranges must not overlap
     */
    public static function replaceRanges(string $html, array $replacements): string
    {
        if ($replacements === []) {
            return $html;
        }

        usort($replacements, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

        $result = '';
        $offset = 0;
        foreach ($replacements as [$start, $end, $text]) {
            if ($start < $offset) {
                continue;
            }
            $result .= substr($html, $offset, $start - $offset) . $text;
            $offset = $end;
        }

        return $result . substr($html, $offset);
    }

    /**
     * @param array{value: string, quote: string}|true $value
     */
    private static function renderAttribute(string $name, array|bool $value): string
    {
        if ($value === true) {
            return $name;
        }

        $quote = $value['quote'] === "'" ? "'" : '"';

        return $name . '=' . $quote . $value['value'] . $quote;
    }

    /**
     * Whether the character at this offset ends a tag name (or the string ends there).
     */
    private static function endsTagName(string $html, int $offset): bool
    {
        $char = $html[$offset] ?? '';

        return $char === '' || $char === '>' || $char === '/' || ctype_space($char);
    }

    /**
     * Whether the character at this offset ends an attribute name.
     */
    private static function endsAttributeName(string $html, int $offset): bool
    {
        $char = $html[$offset] ?? '';

        return $char === '' || $char === '=' || $char === '>' || $char === '/' || ctype_space($char);
    }
}
