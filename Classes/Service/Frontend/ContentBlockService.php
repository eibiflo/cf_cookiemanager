<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Service\Frontend;

use CodingFreaks\CfCookiemanager\Utility\HtmlTagWalker;

/**
 * Turns markup into the inert state of the content blocker's markup contract, the one the
 * banner library (contentblocker.js, contract 3) and iframemanager.js release after consent:
 *
 *   <div data-cf-block="content" data-service="googlerecaptcha" hidden> ... </div>
 *   <iframe data-cf-block="iframe" data-service="youtube" hidden data-cf-src="https://..."></iframe>
 *   <img data-cf-block="image" data-service="gravatar" src="data:..." data-cf-src="https://...">
 *
 * An integrator writes data-cf-block and data-service, the middleware calls this class and the
 * page never carries a live vendor address before consent. Every method is idempotent: running
 * it on its own output changes nothing, so the page cache, a second middleware pass or markup
 * that is already inert are safe.
 *
 * Pure string work on byte offsets (HtmlTagWalker), no database: which service an address
 * belongs to is asked through the closure the caller hands in.
 */
final class ContentBlockService
{
    public const BLOCK_ATTRIBUTE = 'data-cf-block';

    public const BLOCK_TYPES = ['iframe', 'image', 'content'];

    /**
     * TYPO3 addition to the library contract: on a content block, the classes the block carries
     * while it is blocked, instead of hidden. The content stays visible (a note, a greyed out
     * submit button), everything inside stays inert exactly as with hidden. iframemanager.js
     * removes the classes once the service is accepted and sets them again on withdrawal.
     */
    public const BLOCKED_CLASS_ATTRIBUTE = 'data-cf-blocked-class';

    /**
     * A transparent 1x1 GIF, the src of a blocked image, so the browser loads nothing and the
     * img stays valid. The library keeps it as the image's blocked src.
     */
    public const PIXEL = 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

    /**
     * The rel values of a <link> the banner releases from data-cf-href: a stylesheet loads from
     * the vendor, and each resource hint contacts it too. Equal to LINK_RELS of the library.
     */
    private const LINK_RELS = ['stylesheet', 'preload', 'prefetch', 'preconnect', 'dns-prefetch', 'modulepreload'];

    /**
     * Script types that hold data and never run or load anything, they stay as written. Every
     * other type is held back, an unknown one too (fail closed). text/plain is already inert.
     */
    private const DATA_SCRIPT_TYPES = ['text/plain', 'application/json', 'text/json', 'importmap', 'text/html'];

    /**
     * The markup wrapped as a content block of the service and made inert.
     *
     * @param \Closure(string): ?string|null $otherService see makeInert()
     */
    public function wrap(string $html, string $serviceIdentifier, ?\Closure $otherService = null, string $blockedClass = ''): string
    {
        $classes = self::blockedClasses($blockedClass);
        $state = $classes === []
            ? ' hidden'
            : ' ' . self::BLOCKED_CLASS_ATTRIBUTE . '="' . $this->escape(implode(' ', $classes)) . '" class="' . $this->escape(implode(' ', $classes)) . '"';

        return '<div data-cf-block="content" data-service="' . $this->escape($serviceIdentifier) . '"' . $state . '>'
            . $this->makeInert($html, $serviceIdentifier, $otherService)
            . '</div>';
    }

    /**
     * The valid class names of a data-cf-blocked-class value, an empty list means hidden.
     *
     * @return list<string>
     */
    public static function blockedClasses(?string $value): array
    {
        $classes = [];
        foreach (preg_split('/\s+/', trim((string)$value)) ?: [] as $class) {
            if (preg_match('/^-?[A-Za-z_][A-Za-z0-9_-]*$/', $class) === 1 && !in_array($class, $classes, true)) {
                $classes[] = $class;
            }
        }

        return $classes;
    }

    /**
     * Makes the inside of a content block inert until consent.
     *
     * Hidden alone is not enough: iframes, images and stylesheets in a hidden element load, and
     * scripts run. So:
     *
     * - src and srcset of iframes and images, and srcset of picture sources, move to data-cf-src
     *   and data-cf-srcset (an inline data: image stays),
     * - href and imagesrcset of a stylesheet or resource hint move to data-cf-href and
     *   data-cf-imagesrcset,
     * - every script that may run becomes type="text/plain" with a data-service, its own type
     *   goes to data-type (a module stays a module once revived). A data-service the script
     *   already carries stays.
     *
     * An element whose address belongs to another service the banner knows (and the visitor
     * can decline) gets that service, so it waits for its own consent. A nested content block
     * keeps its own service for everything inside it.
     *
     * Not covered, as in the library's contract: video and audio sources, embed, object, a video
     * poster, iframe srcdoc, url() in a style, and SVG image href.
     *
     * @param \Closure(string): ?string|null $otherService the identifier of another optional
     *        service of the banner an address belongs to, null if none
     */
    public function makeInert(string $html, string $serviceIdentifier, ?\Closure $otherService = null): string
    {
        if (!str_contains($html, '<')) {
            return $html;
        }

        $nested = $this->nestedBlocks($html);
        $replacements = [];

        foreach (HtmlTagWalker::openingTags($html) as $tag) {
            $block = $this->innermostBlock($tag['start'], $nested);

            if ($block !== null && $block['start'] === $tag['start'] && in_array($block['type'], self::BLOCK_TYPES, true)) {
                // The opening tag of a nested block: blocked as a block of its own service
                $new = $this->blockOpeningTag($tag['raw'], $block['type'], $block['service'] !== '' ? $block['service'] : $serviceIdentifier);
            } else {
                $service = $block !== null && $block['service'] !== '' ? $block['service'] : $serviceIdentifier;
                $new = $this->inertTag($tag['name'], $tag['raw'], $service, $otherService);
            }

            if ($new !== $tag['raw']) {
                $replacements[] = [$tag['start'], $tag['end'], $new];
            }
        }

        return HtmlTagWalker::replaceRanges($html, $replacements);
    }

    /**
     * One element with data-cf-block, from its opening tag to its closing tag (or the opening
     * tag alone for a void element), blocked as its type asks.
     *
     * - content: hidden, the inside made inert (makeInert()),
     * - iframe: src moves to data-cf-src, hidden, every other attribute stays,
     * - image: src moves to data-cf-src and becomes the 1x1 pixel, srcset to data-cf-srcset.
     *
     * @param \Closure(string): ?string|null $otherService see makeInert()
     */
    public function blockElement(string $element, string $serviceIdentifier, ?\Closure $otherService = null): string
    {
        $tag = HtmlTagWalker::openingTagAt($element, 0);
        if ($tag === null) {
            return $element;
        }

        $type = strtolower(trim((string)HtmlTagWalker::attributeValue(HtmlTagWalker::parseAttributes($tag['raw']), self::BLOCK_ATTRIBUTE)));
        $rest = substr($element, strlen($tag['raw']));

        if ($type === 'iframe' && $tag['name'] === 'iframe' && HtmlTagWalker::attribute(HtmlTagWalker::parseAttributes($tag['raw']), 'src') !== null) {
            return $this->blockIframeTag($element, $serviceIdentifier);
        }

        $opening = $this->blockOpeningTag($tag['raw'], $type, $serviceIdentifier);
        if ($type !== 'content' || $rest === '') {
            return $opening . $rest;
        }

        $closeStart = strrpos($rest, '</');
        if ($closeStart === false) {
            return $opening . $this->makeInert($rest, $serviceIdentifier, $otherService);
        }

        return $opening
            . $this->makeInert(substr($rest, 0, $closeStart), $serviceIdentifier, $otherService)
            . substr($rest, $closeStart);
    }

    /**
     * A block of a service the visitor cannot decline: the block attributes go and an address
     * held back in data-cf-src or data-cf-srcset comes back, the inside stays as written.
     */
    public function releaseElement(string $element): string
    {
        $tag = HtmlTagWalker::openingTagAt($element, 0);
        if ($tag === null) {
            return $element;
        }

        $attributes = HtmlTagWalker::parseAttributes($tag['raw']);
        $set = [];
        $remove = [self::BLOCK_ATTRIBUTE, 'hidden', self::BLOCKED_CLASS_ATTRIBUTE];

        $blockedClasses = self::blockedClasses(HtmlTagWalker::attributeValue($attributes, self::BLOCKED_CLASS_ATTRIBUTE));
        $class = HtmlTagWalker::attribute($attributes, 'class');
        if ($blockedClasses !== [] && $class !== null) {
            $kept = array_diff(preg_split('/\s+/', trim(html_entity_decode($class['value'], ENT_QUOTES | ENT_HTML5, 'UTF-8'))) ?: [], $blockedClasses);
            if ($kept === []) {
                $remove[] = 'class';
            } else {
                $set['class'] = ['value' => $this->escape(implode(' ', $kept)), 'quote' => '"'];
            }
        }

        foreach (['src' => 'data-cf-src', 'srcset' => 'data-cf-srcset'] as $live => $held) {
            $heldAttribute = HtmlTagWalker::attribute($attributes, $held);
            if ($heldAttribute === null) {
                continue;
            }
            $current = HtmlTagWalker::attributeValue($attributes, $live);
            if ($current === null || $current === '' || $current === self::PIXEL) {
                $set[$live] = ['value' => $heldAttribute['value'], 'quote' => $heldAttribute['quote']];
            }
            $remove[] = $held;
        }

        return HtmlTagWalker::modifyTag($tag['raw'], $set, $remove) . substr($element, strlen($tag['raw']));
    }

    /**
     * One iframe of a service, held back in place until the visitor agrees to it.
     *
     * The iframe stays the page's own element with every attribute (title, allow, width, height,
     * allowfullscreen, loading, referrerpolicy, style), only src moves to data-cf-src:
     *
     *   <iframe data-cf-block="iframe" data-service="youtube" hidden data-cf-src="https://..." ...></iframe>
     *
     * Only the opening tag is rewritten, the src value keeps its original quoting and entities. A
     * data-service or hidden already on the iframe is replaced, so each attribute exists once.
     * Kept as written, a known gap of the contract: srcdoc.
     *
     * @param string $iframe The iframe, from its opening tag to its closing tag
     */
    public function blockIframeTag(string $iframe, string $serviceIdentifier): string
    {
        $tag = HtmlTagWalker::openingTagAt($iframe, 0);
        if ($tag === null || $tag['name'] !== 'iframe') {
            return $iframe;
        }

        $attributes = HtmlTagWalker::parseAttributes($tag['raw']);
        $src = HtmlTagWalker::attribute($attributes, 'src');
        if ($src === null) {
            return $iframe;
        }

        $replaced = ['src', 'data-cf-src', 'data-cf-block', 'data-service', 'hidden'];
        $kept = '';
        foreach ($attributes as $attribute) {
            if (!in_array(strtolower($attribute['name']), $replaced, true)) {
                $kept .= ' ' . $attribute['raw'];
            }
        }

        // An unquoted value cannot hold a quote, a quoted one keeps its own quotes
        $srcValue = $src['quote'] === '' ? '"' . $src['value'] . '"' : $src['quote'] . $src['value'] . $src['quote'];

        return '<iframe data-cf-block="iframe"'
            . ' data-service="' . $this->escape($serviceIdentifier) . '"'
            . ' hidden'
            . ' data-cf-src=' . $srcValue
            . $kept
            . '>'
            . substr($iframe, strlen($tag['raw']));
    }

    /**
     * The opening tag of a block, blocked as its type asks (see blockElement()). An unknown
     * type is left as written.
     */
    private function blockOpeningTag(string $openingTag, string $type, string $serviceIdentifier): string
    {
        $attributes = HtmlTagWalker::parseAttributes($openingTag);

        if ($type === 'image') {
            $set = [];
            $src = HtmlTagWalker::attribute($attributes, 'src');
            $srcValue = HtmlTagWalker::attributeValue($attributes, 'src');
            if ($src !== null && $srcValue !== null && trim($srcValue) !== '' && !str_starts_with(trim($srcValue), 'data:')
                && HtmlTagWalker::attribute($attributes, 'data-cf-src') === null) {
                $set['data-cf-src'] = ['value' => $src['value'], 'quote' => $src['quote']];
                $set['src'] = ['value' => self::PIXEL, 'quote' => '"'];
            }
            $srcset = HtmlTagWalker::attribute($attributes, 'srcset');
            $remove = [];
            if ($srcset !== null && trim($srcset['value']) !== '' && HtmlTagWalker::attribute($attributes, 'data-cf-srcset') === null) {
                $set['data-cf-srcset'] = ['value' => $srcset['value'], 'quote' => $srcset['quote']];
                $remove[] = 'srcset';
            }

            return $set === [] && $remove === [] ? $openingTag : HtmlTagWalker::modifyTag($openingTag, $set, $remove);
        }

        if ($type === 'content') {
            $classes = self::blockedClasses(HtmlTagWalker::attributeValue($attributes, self::BLOCKED_CLASS_ATTRIBUTE));
            if ($classes !== []) {
                // Blocked by class: the content stays visible, the classes mark the state
                $class = HtmlTagWalker::attributeValue($attributes, 'class');
                $current = preg_split('/\s+/', trim((string)$class)) ?: [];
                $missing = array_diff($classes, $current);
                if ($missing === []) {
                    return $openingTag;
                }
                $value = trim(implode(' ', array_filter($current, static fn(string $c): bool => $c !== '')) . ' ' . implode(' ', $missing));
                return HtmlTagWalker::modifyTag($openingTag, ['class' => ['value' => $this->escape($value), 'quote' => '"']]);
            }
        }

        if ($type === 'iframe' || $type === 'content') {
            $set = HtmlTagWalker::attribute($attributes, 'hidden') === null ? ['hidden' => true] : [];
            $remove = [];
            $src = HtmlTagWalker::attribute($attributes, 'src');
            if ($type === 'iframe' && $src !== null) {
                $set['data-cf-src'] = ['value' => $src['value'], 'quote' => $src['quote']];
                $remove[] = 'src';
            }

            return $set === [] && $remove === [] ? $openingTag : HtmlTagWalker::modifyTag($openingTag, $set, $remove);
        }

        return $openingTag;
    }

    /**
     * One opening tag inside a content block, inert.
     *
     * @param \Closure(string): ?string|null $otherService
     */
    private function inertTag(string $name, string $openingTag, string $serviceIdentifier, ?\Closure $otherService): string
    {
        return match ($name) {
            'script' => $this->inertScript($openingTag, $serviceIdentifier, $otherService),
            'link' => $this->inertLink($openingTag, $serviceIdentifier, $otherService),
            'iframe', 'img', 'source' => $this->inertSources($name, $openingTag, $serviceIdentifier, $otherService),
            default => $openingTag,
        };
    }

    /**
     * @param \Closure(string): ?string|null $otherService
     */
    private function inertScript(string $openingTag, string $serviceIdentifier, ?\Closure $otherService): string
    {
        $attributes = HtmlTagWalker::parseAttributes($openingTag);
        $type = HtmlTagWalker::attribute($attributes, 'type');
        $typeValue = trim((string)HtmlTagWalker::attributeValue($attributes, 'type'));
        if ($this->isDataScriptType($typeValue)) {
            return $openingTag;
        }

        $set = ['type' => ['value' => 'text/plain', 'quote' => '"']];

        $ownService = trim((string)HtmlTagWalker::attributeValue($attributes, 'data-service'));
        if ($ownService === '') {
            $src = trim((string)HtmlTagWalker::attributeValue($attributes, 'src'));
            $service = ($src !== '' && $otherService !== null ? $otherService($src) : null) ?? $serviceIdentifier;
            $set['data-service'] = ['value' => $this->escape($service), 'quote' => '"'];
        }

        if ($type !== null && $typeValue !== '' && HtmlTagWalker::attribute($attributes, 'data-type') === null) {
            $set['data-type'] = ['value' => $type['value'], 'quote' => $type['quote']];
        }

        return HtmlTagWalker::modifyTag($openingTag, $set);
    }

    /**
     * @param \Closure(string): ?string|null $otherService
     */
    private function inertLink(string $openingTag, string $serviceIdentifier, ?\Closure $otherService): string
    {
        $attributes = HtmlTagWalker::parseAttributes($openingTag);
        $rel = strtolower(trim((string)HtmlTagWalker::attributeValue($attributes, 'rel')));
        if (array_intersect(preg_split('/\s+/', $rel) ?: [], self::LINK_RELS) === []) {
            return $openingTag;
        }
        if (HtmlTagWalker::attribute($attributes, 'data-cf-href') !== null || HtmlTagWalker::attribute($attributes, 'data-cf-imagesrcset') !== null) {
            return $openingTag;
        }

        $set = [];
        $remove = [];
        $address = '';
        foreach (['href' => 'data-cf-href', 'imagesrcset' => 'data-cf-imagesrcset'] as $live => $held) {
            $attribute = HtmlTagWalker::attribute($attributes, $live);
            if ($attribute === null || trim($attribute['value']) === '') {
                continue;
            }
            $set[$held] = ['value' => $attribute['value'], 'quote' => $attribute['quote']];
            $remove[] = $live;
            $address = $address !== '' ? $address : (string)strtok(html_entity_decode($attribute['value'], ENT_QUOTES | ENT_HTML5, 'UTF-8'), ' ,');
        }

        if ($set === []) {
            return $openingTag;
        }

        $this->markOtherService($attributes, $address, $otherService, $set);

        return HtmlTagWalker::modifyTag($openingTag, $set, $remove);
    }

    /**
     * @param \Closure(string): ?string|null $otherService
     */
    private function inertSources(string $name, string $openingTag, string $serviceIdentifier, ?\Closure $otherService): string
    {
        $attributes = HtmlTagWalker::parseAttributes($openingTag);
        if (HtmlTagWalker::attribute($attributes, 'data-cf-src') !== null || HtmlTagWalker::attribute($attributes, 'data-cf-srcset') !== null) {
            return $openingTag;
        }

        $set = [];
        $remove = [];
        $address = '';

        // A <source> of a video or audio element keeps its src, only a picture source has srcset
        $src = $name === 'source' ? null : HtmlTagWalker::attribute($attributes, 'src');
        $srcValue = $src === null ? '' : trim(html_entity_decode($src['value'], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($src !== null && $srcValue !== '' && !str_starts_with($srcValue, 'data:')) {
            $set['data-cf-src'] = ['value' => $src['value'], 'quote' => $src['quote']];
            $remove[] = 'src';
            $address = $srcValue;
        }

        $srcset = HtmlTagWalker::attribute($attributes, 'srcset');
        if ($srcset !== null && trim($srcset['value']) !== '') {
            $set['data-cf-srcset'] = ['value' => $srcset['value'], 'quote' => $srcset['quote']];
            $remove[] = 'srcset';
            $address = $address !== '' ? $address : (string)strtok(html_entity_decode($srcset['value'], ENT_QUOTES | ENT_HTML5, 'UTF-8'), ' ,');
        }

        if ($set === []) {
            return $openingTag;
        }

        $this->markOtherService($attributes, $address, $otherService, $set);

        return HtmlTagWalker::modifyTag($openingTag, $set, $remove);
    }

    /**
     * Gives an element the service of its address when the banner knows that as another
     * optional service, unless the element names a service itself.
     *
     * @param list<array{name: string, value: string, quote: string, raw: string}> $attributes
     * @param \Closure(string): ?string|null $otherService
     * @param array<string, array{value: string, quote: string}|true> $set
     */
    private function markOtherService(array $attributes, string $address, ?\Closure $otherService, array &$set): void
    {
        if ($otherService === null || $address === '' || trim((string)HtmlTagWalker::attributeValue($attributes, 'data-service')) !== '') {
            return;
        }

        $own = $otherService($address);
        if ($own !== null && $own !== '') {
            $set['data-service'] = ['value' => $this->escape($own), 'quote' => '"'];
        }
    }

    /**
     * Whether a script type holds data only, parameters ignored. JSON types with a suffix
     * (application/ld+json) and template types hold data as well.
     */
    private function isDataScriptType(string $type): bool
    {
        $essence = strtolower(trim(explode(';', $type, 2)[0]));
        if ($essence === '') {
            return false;
        }

        return in_array($essence, self::DATA_SCRIPT_TYPES, true)
            || str_ends_with($essence, '+json')
            || preg_match('/(template|tmpl|handlebars|mustache)/', $essence) === 1;
    }

    /**
     * The nested blocks of a fragment, with their range and service.
     *
     * @return list<array{start: int, end: int, type: string, service: string}>
     */
    private function nestedBlocks(string $html): array
    {
        if (stripos($html, self::BLOCK_ATTRIBUTE) === false) {
            return [];
        }

        $blocks = [];
        foreach (HtmlTagWalker::findElementsWithAttribute($html, self::BLOCK_ATTRIBUTE, HtmlTagWalker::rawTextRanges($html)) as $element) {
            $attributes = HtmlTagWalker::parseAttributes($element['tag']);
            $blocks[] = [
                'start' => $element['start'],
                'end' => $element['end'] ?? strlen($html),
                'type' => strtolower(trim((string)HtmlTagWalker::attributeValue($attributes, self::BLOCK_ATTRIBUTE))),
                'service' => trim((string)HtmlTagWalker::attributeValue($attributes, 'data-service')),
            ];
        }

        return $blocks;
    }

    /**
     * The innermost nested block that contains the offset, null if none.
     *
     * @param list<array{start: int, end: int, type: string, service: string}> $blocks
     * @return array{start: int, end: int, type: string, service: string}|null
     */
    private function innermostBlock(int $offset, array $blocks): ?array
    {
        $found = null;
        foreach ($blocks as $block) {
            if ($offset >= $block['start'] && $offset < $block['end'] && ($found === null || $block['start'] >= $found['start'])) {
                $found = $block;
            }
        }

        return $found;
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
