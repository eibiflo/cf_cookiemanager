<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Tests\Unit\Utility;

use CodingFreaks\CfCookiemanager\Utility\HtmlTagWalker;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class HtmlTagWalkerTest extends UnitTestCase
{
    #[Test]
    public function rawTextRangesCoverScriptStyleTextareaAndComments(): void
    {
        $html = '<p>a</p><script>if (a<b) { x = "<form>"; }</script><style>.x>.y{}</style><!-- <form> --><textarea><form></textarea><div>';

        $ranges = HtmlTagWalker::rawTextRanges($html);

        self::assertCount(4, $ranges);
        self::assertTrue(HtmlTagWalker::isInRanges(strpos($html, '<b)'), $ranges));
        self::assertTrue(HtmlTagWalker::isInRanges(strpos($html, '<!--'), $ranges));
        self::assertFalse(HtmlTagWalker::isInRanges(strpos($html, '<div>'), $ranges));
        self::assertFalse(HtmlTagWalker::isInRanges(strpos($html, '<script'), $ranges), 'the opening tag of a script is markup');
    }

    #[Test]
    public function findElementsSkipsTextAndCountsNestingWithItsOwnEnd(): void
    {
        $html = '<script>document.write("<form>")</script><form id="a"><div><form-like></form-like></div></form><!-- <form id="c"></form> --><FORM id="b">x</FORM>';

        $forms = HtmlTagWalker::findElements($html, 'form', HtmlTagWalker::rawTextRanges($html));

        self::assertCount(2, $forms);
        self::assertSame('<form id="a"><div><form-like></form-like></div></form>', substr($html, $forms[0]['start'], $forms[0]['end'] - $forms[0]['start']));
        self::assertSame('<FORM id="b">x</FORM>', substr($html, $forms[1]['start'], $forms[1]['end'] - $forms[1]['start']));
    }

    #[Test]
    public function elementEndCountsNestedElementsOfTheSameName(): void
    {
        $html = '<div data-cf-block="content" data-service="x"><div><div></div></div><script>"</div>"</script></div><p>after</p>';

        $elements = HtmlTagWalker::findElementsWithAttribute($html, 'data-cf-block', HtmlTagWalker::rawTextRanges($html));

        self::assertCount(1, $elements);
        self::assertSame(strpos($html, '<p>'), $elements[0]['end']);
    }

    #[Test]
    public function findElementsWithAttributeIgnoresTheNameInValuesTextAndScripts(): void
    {
        $html = '<p title="data-cf-block">data-cf-block</p><script>q("[data-cf-block]")</script><span title="<b>" data-x="1"></span>'
            . '<div title="a<b" data-cf-block="content" data-service="x">in</div><img data-cf-block="image" data-service="g" src="a.png">';

        $elements = HtmlTagWalker::findElementsWithAttribute($html, 'data-cf-block', HtmlTagWalker::rawTextRanges($html));

        self::assertCount(2, $elements);
        self::assertSame('div', $elements[0]['name']);
        self::assertSame('img', $elements[1]['name']);
        self::assertSame($elements[1]['openEnd'], $elements[1]['end'], 'a void element ends with its opening tag');
    }

    #[Test]
    public function aTagInsideAnEarlierAttributeValueDoesNotHideTheElement(): void
    {
        $html = '<p>x</p><div title="<b>" class="a" data-cf-block="content" data-service="y">z</div>';

        $elements = HtmlTagWalker::findElementsWithAttribute($html, 'data-cf-block', []);

        self::assertSame('div', $elements[0]['name']);
        self::assertSame(strlen($html), $elements[0]['end']);
    }

    #[Test]
    public function unclosedElementHasNoEnd(): void
    {
        $html = '<div data-cf-block="content" data-service="x"><p>never closed';

        $elements = HtmlTagWalker::findElementsWithAttribute($html, 'data-cf-block', []);

        self::assertNull($elements[0]['end']);
    }

    #[Test]
    public function openingTagsSkipCommentsAndScriptContent(): void
    {
        $html = '<div a="x > y"><!-- <img src=x> --><script src="s.js">var a = "<iframe>";</script><img src="i.png"/></div>';

        $names = array_column(HtmlTagWalker::openingTags($html), 'name');

        self::assertSame(['div', 'script', 'img'], $names);
    }

    #[Test]
    public function modifyTagKeepsOtherAttributesAsWrittenAndHandlesSelfClosing(): void
    {
        self::assertSame(
            "<img alt='a \"b\"' data-cf-src=\"https://x/a.png\" hidden />",
            HtmlTagWalker::modifyTag("<img src=\"https://x/a.png\" alt='a \"b\"' />", ['data-cf-src' => ['value' => 'https://x/a.png', 'quote' => '"'], 'hidden' => true], ['src'])
        );
        self::assertSame(
            '<script type="text/plain" src="a.js" data-service="x">',
            HtmlTagWalker::modifyTag('<script type="module" src="a.js">', ['type' => ['value' => 'text/plain', 'quote' => '"'], 'data-service' => ['value' => 'x', 'quote' => '"']])
        );
        self::assertSame(
            '<img src=https://x/ hidden>',
            HtmlTagWalker::modifyTag('<img src=https://x/>', ['hidden' => true]),
            'an unquoted value takes the slash, the tag is not self-closing'
        );
    }

    #[Test]
    public function replaceRangesReplacesAllAtOnce(): void
    {
        self::assertSame('aXcYe', HtmlTagWalker::replaceRanges('abcde', [[3, 4, 'Y'], [1, 2, 'X']]));
        self::assertSame('abcde', HtmlTagWalker::replaceRanges('abcde', []));
    }

    #[Test]
    public function hasClassMatchesWholeTokensOnly(): void
    {
        $attributes = HtmlTagWalker::parseAttributes('<div class="btn g-recaptcha-like  g-recaptcha">');

        self::assertTrue(HtmlTagWalker::hasClass($attributes, 'g-recaptcha'));
        self::assertFalse(HtmlTagWalker::hasClass(HtmlTagWalker::parseAttributes('<div class="g-recaptcha-like">'), 'g-recaptcha'));
    }
}
