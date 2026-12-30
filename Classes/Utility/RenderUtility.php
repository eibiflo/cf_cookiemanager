<?php


namespace CodingFreaks\CfCookiemanager\Utility;

use CodingFreaks\CfCookiemanager\Service\Frontend\ContentBlockService;
use CodingFreaks\CfCookiemanager\Service\Frontend\FormServiceDetector;
use CodingFreaks\CfCookiemanager\Service\Frontend\ServiceClassifier;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;
use TYPO3\CMS\Core\View\ViewFactoryData;
use TYPO3\CMS\Core\View\ViewFactoryInterface;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use Psr\EventDispatcher\EventDispatcherInterface;
use CodingFreaks\CfCookiemanager\Event\ClassifyContentEvent;

/**
 * Holds back what the visitor has not agreed to, in the HTML of every frontend response
 * (ModifyHtmlContent middleware).
 *
 * Every pass replaces byte ranges it found (HtmlTagWalker::replaceRanges()) and leaves every
 * other byte as the page wrote it. The service lookup is read once per request and root page
 * (ServiceClassifier).
 *
 * The site setting content_blocker_enabled switches the content blocker on: forms with a
 * captcha, data-cf-block markup and the iframe kept in place (data-cf-src). Off, the default
 * for an installation updated from an earlier version, every iframe of a service becomes the
 * div of the iframemanager as before, byte for byte.
 */
class RenderUtility implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    /** The site setting that switches the content blocker on. */
    public const CONTENT_BLOCKER_SETTING = 'content_blocker_enabled';

    private ServiceClassifier $serviceClassifier;

    private ContentBlockService $contentBlockService;

    private FormServiceDetector $formServiceDetector;

    /**
     * Warnings already logged in this request, so a page with ten blocks of an unknown service
     * logs it once.
     *
     * @var array<string, true>
     */
    private array $loggedWarnings = [];

    public function __construct(
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly ViewFactoryInterface $viewFactory,
        ?ServiceClassifier $serviceClassifier = null,
        ?ContentBlockService $contentBlockService = null,
        ?FormServiceDetector $formServiceDetector = null,
    ) {
        $this->serviceClassifier = $serviceClassifier ?? new ServiceClassifier();
        $this->contentBlockService = $contentBlockService ?? new ContentBlockService();
        $this->formServiceDetector = $formServiceDetector ?? new FormServiceDetector($eventDispatcher);
    }

    /**
     * Whether the site setting content_blocker_enabled is on. Site settings deliver a bool,
     * TypoScript constants "1" or "0".
     *
     * @param array<string, mixed> $constantConfig
     */
    public static function isContentBlockerEnabled(array $constantConfig): bool
    {
        return filter_var($constantConfig[self::CONTENT_BLOCKER_SETTING] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * check if string contains valid html
     *
     * @param string $html
     * @return boolean
     */
    function isHTML($html)
    {
        // remove all scripts and iframes if found in HTML content
        if ($html != strip_tags($html) && (stripos($html, '<iframe') !== false || stripos($html, '<script') !== false)) {
            return true;  // if string is HTML
        } else {
            return false; // if string is not HTML
        }
    }

    /**
     * Classify Content by Searching for Iframes and Scripts get URLs and find the Service, if not Found Return false
     *
     * First ClassifyContentEvent, then the deprecated classifyContent hook, then the provider
     * entries of the banner's services (read once per request, ServiceClassifier).
     *
     * @param string $providerURL
     * @param array $rootLine
     * @return mixed
     */
    public function classifyContent($providerURL,$rootLine)
    {

        /** @var ClassifyContentEvent $event */
        $event = $this->eventDispatcher->dispatch(
            new ClassifyContentEvent($providerURL)
        );
        if ($event instanceof ClassifyContentEvent) {
            $serviceIdentifierFromPSR14 = $event->getServiceIdentifier();
            if (!empty($serviceIdentifierFromPSR14)) {
                return $serviceIdentifierFromPSR14;
            }
        }


        /* @deprecated Call the hook classifyContent */
        foreach ($GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['ext/cf-cookiemanager']['classifyContent'] ?? [] as $_funcRef) {
            $params = ["providerURL" => $providerURL];
            $test = GeneralUtility::callUserFunction($_funcRef, $params, $this);
            if (!empty($test)) {
                return $test;
            }
        }

        return $this->serviceClassifier->classifyByProvider((string)$providerURL, (int)($rootLine["uid"] ?? 0));
    }

    /**
     * This function renders the Scriptblocker template using Fluid StandaloneView and returns the HTML output.
     * @param array $variables An associative array of variables to be assigned to the template.
     * @return string The rendered HTML output.
     * @todo use this function to render the Consent Themes, check compatibility with the current implementation
     *
     */
    public function getTemplateHtml(array $variables = []): string
    {
        $extensionConfiguration = GeneralUtility::makeInstance(ExtensionConfiguration::class)
            ->get('cf_cookiemanager');

        $templatePathAndFilename = GeneralUtility::getFileAbsFileName(
            'EXT:cf_cookiemanager/Resources/Static/scriptblocker.html'
        );
        $override = $extensionConfiguration['CF_SCRIPTBLOCKER'] ?? '';
        if ($override !== '' && file_exists(ExtensionManagementUtility::resolvePackagePath($override))) {
            $templatePathAndFilename = ExtensionManagementUtility::resolvePackagePath($override);
        }

        $view = $this->viewFactory->create(new ViewFactoryData(
            templatePathAndFilename: $templatePathAndFilename,
            request: $GLOBALS['TYPO3_REQUEST'] ?? null,
        ));
        $view->assignMultiple($variables);
        return $view->render();
    }

    /**
     * Replaces iframes in the given content string with a div containing a template, based on certain conditions.
     *
     * @param string $original The DOM element to be replaced.
     * @param array $attributes An associative array of the DOM element's attributes.
     * @param string $content The content string in which the replacement should occur.
     * @return string The content string with the iframes replaced.
     */
    public function iframeBlockerRegex($original, $attributes, $content)
    {
        $replacement = $this->iframeBlockerReplacement($attributes);

        return $replacement === null ? $content : str_replace($original, $replacement, $content);
    }

    /**
     * Main Hook for render Function to Classify and Protect Output Content from CMS
     *
     * With the content blocker switched on: forms with a captcha first (wrapped as a content
     * block), then data-cf-block markup (made inert), then iframes and scripts. The later passes
     * skip what an earlier one held back already.
     *
     * @param string $content
     * @param array $constantConfig
     * @param array $rootLine
     * @return string
     */
    public function cfHook($content, $constantConfig,$rootLine): string
    {
        if (self::isContentBlockerEnabled($constantConfig)) {
            $content = $this->replaceForms($content, $rootLine);
            $content = $this->replaceContentBlocks($content, $rootLine);
        }
        $newContent = $this->replaceIframes($content, $constantConfig,$rootLine);
        $newContent = $this->replaceScript($newContent, $constantConfig,$rootLine);
        return $newContent;
    }

    /**
     * Extracts all attributes from a specified HTML element in a given content string.
     *
     * @param string $content The content string to search for the HTML element.
     * @param string $element The name of the HTML element to extract attributes from.
     * @return array An associative array where the keys are the attribute names and the values are the attribute values.
     */
    function getHtmlElementAttributes($content, $element) {
        // Regex pattern to match the HTML element
        $elementPattern = '/<' . $element . '[^>]*>/is';

        // Find all elements in the content
        preg_match_all($elementPattern, $content, $elementMatches);

        $attributes = [];
        // Loop through all element matches
        foreach ($elementMatches[0] as $elementMatch) {
            // Regex pattern to match attributes
            $attributePattern = '/([a-zA-Z-]+)=["\']([^"\']*)["\']/i';
            // Find all attributes in the element
            preg_match_all($attributePattern, $elementMatch, $attributeMatches, PREG_SET_ORDER);

            // Loop through all attribute matches
            foreach ($attributeMatches as $attributeMatch) {
                // Add the attribute to the array
                $attributes[$attributeMatch[1]] = $attributeMatch[2];
            }
        }

        return $attributes;
    }

    /**
     * Holds back the iframes of the banner's services.
     *
     * Content blocker on: the iframe stays in place (blockIframeTag()). Off: it becomes the div
     * of the iframemanager, exactly as in version 2.2 (legacyIframeReplacement()). Both replace
     * by offsets, one classification per distinct iframe.
     */
    public function replaceIframes($content, $constantConfig,$rootLine): string
    {
        if (!$this->isHTML($content)) {
            return $content;
        }

        if (!self::isContentBlockerEnabled((array)$constantConfig)) {
            // The pattern of version 2.2, kept so the output stays byte for byte the same
            $pattern = '/<iframe[^>]*>(.*?)<\/iframe>/is';
            $replace = fn(string $iframe): ?string => $this->legacyIframeReplacement($iframe, (array)$constantConfig, $rootLine);
        } else {
            // An iframe from its opening tag to its closing tag. The opening tag is matched quote
            // aware, so a ">" inside an attribute value (srcdoc, a title) does not end it early.
            $pattern = '/<iframe\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>(.*?)<\/iframe>/is';
            $replace = fn(string $iframe): ?string => $this->iframeReplacement($iframe, (array)$constantConfig, $rootLine);
        }

        return $this->replaceMatches($content, $pattern, $replace);
    }

    /**
     * One iframe with the content blocker on: kept in place with src in data-cf-src, or, of no
     * service and with script_blocking, the scriptblocker template. Null leaves it as it is.
     */
    private function iframeReplacement(string $iframe, array $constantConfig, $rootLine): ?string
    {
        $parsed = $this->parseOpeningTagAttributes($iframe, 'iframe');
        $src = HtmlTagWalker::attribute($parsed, 'src');

        if ($src === null || trim(html_entity_decode($src['value'], ENT_QUOTES | ENT_HTML5, 'UTF-8')) === '') {
            //Ignore iframes without Source
            return null;
        }

        // Already in the markup of the content blocker (written by hand or by another pass)
        if (HtmlTagWalker::attribute($parsed, ContentBlockService::BLOCK_ATTRIBUTE) !== null) {
            return null;
        }

        $attributes = $this->getHtmlElementAttributes($iframe, 'iframe');
        $decodedSrc = html_entity_decode($src['value'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $attributes['src'] = $decodedSrc;

        // if "unknown" as service, it will be a empty black box
        $serviceIdentifier = $this->classifyContent($decodedSrc, $rootLine);

        if (empty($serviceIdentifier)) {
            if (intval($constantConfig["script_blocking"] ?? 0) === 1) {
                //Script Blocking is enabled so Block all Scripts and Iframes
                return $this->iframeBlockerReplacement($attributes);
            }
            return null;
        }

        return $this->blockIframeTag($iframe, (string)$serviceIdentifier);
    }

    /**
     * One iframe with the content blocker off, as in version 2.2: the div of the iframemanager
     * with the iframe's size, or the scriptblocker template. Null leaves it as it is.
     */
    private function legacyIframeReplacement(string $iframe, array $constantConfig, $rootLine): ?string
    {
        $attributes = $this->getHtmlElementAttributes($iframe, 'iframe');
        if (empty($attributes["src"])) {
            //Ignore inline Scripts without Source
            return null;
        }

        // if "unknown" as service, it will be a empty black box
        $serviceIdentifier = $this->classifyContent($attributes["src"],$rootLine);

        if (empty($serviceIdentifier)) {
            if (intval($constantConfig["script_blocking"] ?? 0) === 1) {
                //Script Blocking is enabled so Block all Scripts and Iframes
                return $this->iframeBlockerReplacement($attributes);
            }
            return null;
        }

        $inlineStyle = '';
        if (isset($attributes["height"])) {
            $inlineStyle .= strpos($attributes["height"], 'px') !== false ? "height:{$attributes["height"]}; " : "height:{$attributes["height"]}px; ";
        }
        if (isset($attributes["width"])) {
            $inlineStyle .= strpos($attributes["width"], 'px') !== false ? "width:{$attributes["width"]}; " : "width:{$attributes["width"]}px; ";
        }
        if (isset($attributes["style"])) {
            $inlineStyle = htmlentities($attributes["style"], ENT_QUOTES, 'UTF-8') . self::styleSeparator($attributes["style"], $inlineStyle) . $inlineStyle;
        }

        // Create new div element with sanitized attributes
        $div = '<div';
        $div .= ' style="' . $inlineStyle . '"';
        $div .= ' data-service="' . htmlentities($serviceIdentifier, ENT_QUOTES, 'UTF-8') . '"';
        $div .= ' data-id="' . $attributes["src"] . '"';
        $div .= ' data-autoscale=""';
        $div .= '></div>';

        return $div;
    }

    /**
     * The ";" between the iframe's own style and the size declarations appended to it, empty
     * when nothing is appended or the style already ends with one. Without it
     * style="border:0" became "border:0height:450px", and the browser dropped both declarations.
     */
    public static function styleSeparator(string $style, string $appended): string
    {
        $style = rtrim($style);

        return $appended === '' || $style === '' || str_ends_with($style, ';') ? '' : ';';
    }

    /**
     * The scriptblocker template for an iframe of no service (script_blocking), null if the
     * iframe stays: no src, opted out with data-script-blocking-disabled="true", or own host.
     */
    private function iframeBlockerReplacement(array $attributes): ?string
    {
        if (empty($attributes["src"])) {
            return null;
        }

        $iframe_host = parse_url($attributes["src"], PHP_URL_HOST);
        if (!empty($attributes["data-script-blocking-disabled"]) && $attributes["data-script-blocking-disabled"] == "true") {
            return null; //Return the same content, because the script is enabled by data tag
        }

        $current_host = $_SERVER['HTTP_HOST'] ?? null;
        if ($iframe_host === $current_host) {
            return null;
        }

        return '<div>'.$this->getTemplateHtml(["host" => $iframe_host, "src" => $attributes["src"]]).'</div>';
    }

    /**
     * One iframe of a service, held back in place until the visitor agrees to it, see
     * ContentBlockService::blockIframeTag().
     *
     * @param string $iframe The iframe, from its opening tag to its closing tag
     * @param string $serviceIdentifier Identifier of the service in the banner
     */
    public function blockIframeTag(string $iframe, string $serviceIdentifier): string
    {
        return $this->contentBlockService->blockIframeTag($iframe, $serviceIdentifier);
    }

    /**
     * The attributes of the first opening tag of an element, in their order.
     *
     * Handles double, single and missing quotes and attributes without a value. value is the raw
     * text between the quotes (entities not decoded), raw the attribute as written.
     *
     * @return list<array{name: string, value: string, quote: string, raw: string}>
     */
    public function parseOpeningTagAttributes(string $html, string $element): array
    {
        if (preg_match('/<' . preg_quote($element, '/') . '\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/is', $html, $match) !== 1) {
            return [];
        }

        return HtmlTagWalker::parseAttributes($match[0]);
    }

    /**
     * Forms that carry a captcha of a service the visitor can decline, wrapped as a content block
     * of that service (FormServiceDetector, ClassifyFormEvent). The whole form waits, not only
     * the captcha: without it the form cannot be sent anyway. data-cf-blocked-class on the form
     * goes to the wrapper, which then stays visible with these classes instead of hidden. A form inside a data-cf-block
     * belongs to that block, a form with data-script-blocking-disabled="true" stays as it is.
     *
     * @param array $rootLine
     */
    public function replaceForms(string $content, $rootLine): string
    {
        if (stripos($content, '<form') === false) {
            return $content;
        }

        $rootPageId = (int)($rootLine['uid'] ?? 0);
        $rawText = HtmlTagWalker::rawTextRanges($content);
        $blocks = stripos($content, ContentBlockService::BLOCK_ATTRIBUTE) === false
            ? []
            : HtmlTagWalker::findElementsWithAttribute($content, ContentBlockService::BLOCK_ATTRIBUTE, $rawText);

        $classify = function (string $url) use ($rootLine): string|false {
            $found = $this->classifyContent($url, $rootLine);
            return is_string($found) && $found !== '' ? $found : false;
        };
        $isBlockable = fn(string $service): bool => $this->isBlockable($service, $rootPageId);

        $replacements = [];
        foreach (HtmlTagWalker::findElements($content, 'form', $rawText) as $form) {
            if ($form['end'] === null || $this->isInside($form['start'], $blocks)) {
                continue;
            }

            $attributes = HtmlTagWalker::parseAttributes($form['tag']);
            if (strtolower(trim((string)HtmlTagWalker::attributeValue($attributes, 'data-script-blocking-disabled'))) === 'true') {
                continue;
            }

            $formHtml = substr($content, $form['start'], $form['end'] - $form['start']);
            $service = $this->formServiceDetector->detect($formHtml, $rootPageId, $classify, $isBlockable);
            if ($service === null) {
                continue;
            }

            // data-cf-blocked-class on the form: the wrapper is blocked by class, not hidden
            $replacements[] = [
                $form['start'],
                $form['end'],
                $this->contentBlockService->wrap(
                    $formHtml,
                    $service,
                    $this->otherServiceLookup($service, $rootLine),
                    (string)HtmlTagWalker::attributeValue($attributes, ContentBlockService::BLOCKED_CLASS_ATTRIBUTE)
                ),
            ];
        }

        return HtmlTagWalker::replaceRanges($content, $replacements);
    }

    /**
     * Markup with data-cf-block and data-service (written by an integrator, by the ViewHelper
     * or by replaceForms()), made inert as the content blocker's markup contract asks.
     *
     * - A service the visitor cannot decline: the block attributes go, the content stays live.
     * - A service the banner does not know: blocked anyway (nobody can agree to it, so the
     *   browser shows no placeholder), one warning in the TYPO3 log.
     * - No data-service or an unknown type: left as written, one warning.
     * A nested block is handled together with its outer block, with its own service.
     *
     * @param array $rootLine
     */
    public function replaceContentBlocks(string $content, $rootLine): string
    {
        if (stripos($content, ContentBlockService::BLOCK_ATTRIBUTE) === false) {
            return $content;
        }

        $rootPageId = (int)($rootLine['uid'] ?? 0);
        $elements = HtmlTagWalker::findElementsWithAttribute($content, ContentBlockService::BLOCK_ATTRIBUTE, HtmlTagWalker::rawTextRanges($content));

        $replacements = [];
        $coveredUntil = -1;
        foreach ($elements as $element) {
            if ($element['start'] < $coveredUntil) {
                continue;
            }
            $end = $element['end'] ?? $element['openEnd'];
            $coveredUntil = $end;

            $attributes = HtmlTagWalker::parseAttributes($element['tag']);
            $type = strtolower(trim((string)HtmlTagWalker::attributeValue($attributes, ContentBlockService::BLOCK_ATTRIBUTE)));
            $service = trim((string)HtmlTagWalker::attributeValue($attributes, 'data-service'));

            if (!in_array($type, ContentBlockService::BLOCK_TYPES, true) || $service === '') {
                $this->warnOnce(
                    'invalid:' . $type . ':' . $service,
                    'cf_cookiemanager: data-cf-block="{type}" without a known type (content, iframe, image) or without data-service, left as written.',
                    ['type' => $type, 'service' => $service]
                );
                continue;
            }

            if ($element['end'] === null && $type === 'content') {
                $this->warnOnce(
                    'unclosed:' . $service,
                    'cf_cookiemanager: data-cf-block="content" of service "{service}" is never closed, only the wrapper is hidden.',
                    ['service' => $service]
                );
            }

            $html = substr($content, $element['start'], $end - $element['start']);

            if (!$this->serviceClassifier->knows($service, $rootPageId)) {
                $this->warnOnce(
                    'unknown:' . $service,
                    'cf_cookiemanager: data-cf-block with data-service="{service}", a service the banner does not know. It stays blocked without placeholder.',
                    ['service' => $service]
                );
                $new = $this->contentBlockService->blockElement($html, $service, $this->otherServiceLookup($service, $rootLine));
            } elseif ($this->serviceClassifier->isRequired($service, $rootPageId)) {
                $new = $this->contentBlockService->releaseElement($html);
            } else {
                $new = $this->contentBlockService->blockElement($html, $service, $this->otherServiceLookup($service, $rootLine));
            }

            if ($new !== $html) {
                $replacements[] = [$element['start'], $end, $new];
            }
        }

        return HtmlTagWalker::replaceRanges($content, $replacements);
    }

    /**
     * add Attribute in HTML Tag...
     *
     * for Ex:- $htmlStr = <a href="https://coding-freaks.com">https://coding-freaks.com/</a> , $tagName = a, $attributeName = target, $attributevalue = _blank
     * output will :- <a href="https://coding-freaks.com" target="_blank">coding-freaks.com</a>
     *
     * then above $htmlStr = #above output, $tagName = a, $attributeName = style, $attributevalue = color:red;
     * output will :- <a href="https://coding-freaks.com" target="_blank" style="color:red;">coding-freaks.com</a>
     *
     * @param string $htmlStr // html string
     * @param string $tagname // html tag name
     * @param string $attributeName // html tag attribute name like class, id, style etc...
     * @param string $attributeValue // value of attribute like, classname, idname, style-property etc...
     *
     * @return string
     */
    public function addHtmlAttribute_in_HTML_Tag($htmlStr, $tagname, $attributeName, $attributeValue): string
    {
        /** if html tag attribute does not exist then add it ... */
        if (!preg_match("~<$tagname\s.*?$attributeName=([\'\"])~i", $htmlStr)) {
            $htmlStr = preg_replace('/(<' . $tagname . '\b[^><]*)>/i', '$1 ' . $attributeName . '="' . $attributeValue . '">', $htmlStr, 1);
        } else {
            // If the attribute already exists, replace its value
            $htmlStr = preg_replace("~(<$tagname\s.*?$attributeName=)([\'\"])(.*?)([\'\"])~i", '$1$2' . $attributeValue . '$4', $htmlStr, 1);
        }
        return $htmlStr;
    }

    /**
     * Replaces script tags in the given content string based on certain conditions.
     *
     * A script that is already held back (type="text/plain" with a data-service of the banner)
     * stays as it is, and a data-service of a service the banner knows is not overwritten. A module keeps its
     * type in data-type, which the banner sets again when it revives the script.
     *
     * @param string $content The content string in which the replacement should occur.
     * @param array $constantConfig The configuration options for the extension.
     * @return string The content string with the script tags replaced.
     */
    public function replaceScript($content, $constantConfig,$rootLine): string
    {
        if (!$this->isHTML($content)) {
            return $content;
        }

        // Regex pattern to match scripts
        $pattern = '/<script[^>]*>(.*?)<\/script>/is';

        return $this->replaceMatches(
            $content,
            $pattern,
            fn(string $script): ?string => $this->scriptReplacement($script, (array)$constantConfig, $rootLine)
        );
    }

    /**
     * One script tag held back as type="text/plain" with its service, null if it stays.
     */
    private function scriptReplacement(string $script, array $constantConfig, $rootLine): ?string
    {
        $attributes = $this->getHtmlElementAttributes($script, 'script');

        if (empty($attributes["src"])) {
            return null;
        }

        $ownService = trim((string)($attributes['data-service'] ?? ''));
        $type = strtolower(trim((string)($attributes['type'] ?? '')));
        // A data-service the banner does not know would never be revived: it is replaced as
        // before, only a service of the banner stays
        if ($ownService !== '' && !$this->serviceClassifier->knows($ownService, (int)($rootLine['uid'] ?? 0))) {
            $ownService = '';
        }
        if ($ownService !== '' && $type === 'text/plain') {
            // Already held back, by the page or by another pass
            return null;
        }

        $serviceIdentifier = $this->classifyContent($attributes["src"],$rootLine);

        $urlEmbeded = $attributes["src"];
        // Parse the URL to ignore the GET parameters
        if (!empty(parse_url($attributes["src"], PHP_URL_HOST))) {
            $urlEmbeded = parse_url($attributes["src"], PHP_URL_HOST) . parse_url($attributes["src"], PHP_URL_PATH);
        }

        if (empty($serviceIdentifier)) {
            if (intval($constantConfig["script_blocking"] ?? 0) !== 1) {
                return null;
            }
            if (!empty($attributes['data-script-blocking-disabled']) && $attributes['data-script-blocking-disabled'] == "true") {
                //Script is not modified, return the same content because blocking is disabled by data tag
                return null;
            }
            $serviceIdentifier = 'unknown';
        } elseif (strpos($script, $urlEmbeded) === false) {
            return null;
        }

        $modifiedScriptTag = $this->addHtmlAttribute_in_HTML_Tag($script, 'script', 'type', 'text/plain');
        if ($ownService === '') {
            $modifiedScriptTag = $this->addHtmlAttribute_in_HTML_Tag($modifiedScriptTag, 'script', 'data-service', htmlentities((string)$serviceIdentifier, ENT_QUOTES, 'UTF-8'));
        }
        if ($type === 'module' && !isset($attributes['data-type'])) {
            $modifiedScriptTag = $this->addHtmlAttribute_in_HTML_Tag($modifiedScriptTag, 'script', 'data-type', 'module');
        }

        return $modifiedScriptTag;
    }

    /**
     * Replaces every match of a pattern by what $replace returns for it (null keeps it), all at
     * once by offset. A match that occurs several times is computed once.
     *
     * @param \Closure(string): ?string $replace
     */
    private function replaceMatches(string $content, string $pattern, \Closure $replace): string
    {
        if (preg_match_all($pattern, $content, $matches, PREG_OFFSET_CAPTURE) < 1) {
            return $content;
        }

        $computed = [];
        $replacements = [];
        foreach ($matches[0] as [$match, $offset]) {
            if (!array_key_exists($match, $computed)) {
                $computed[$match] = $replace($match);
            }
            if ($computed[$match] !== null && $computed[$match] !== $match) {
                $replacements[] = [$offset, $offset + strlen($match), $computed[$match]];
            }
        }

        return HtmlTagWalker::replaceRanges($content, $replacements);
    }

    /**
     * Whether the banner knows the service and the visitor can decline it.
     */
    private function isBlockable(string $service, int $rootPageId): bool
    {
        return $this->serviceClassifier->knows($service, $rootPageId)
            && !$this->serviceClassifier->isRequired($service, $rootPageId);
    }

    /**
     * The lookup ContentBlockService uses for an element inside a block: the service of its
     * address when that is another service the visitor can decline, else null.
     *
     * @param array $rootLine
     * @return \Closure(string): ?string
     */
    private function otherServiceLookup(string $blockService, $rootLine): \Closure
    {
        $rootPageId = (int)($rootLine['uid'] ?? 0);

        return function (string $url) use ($blockService, $rootLine, $rootPageId): ?string {
            $found = $this->classifyContent($url, $rootLine);
            if (!is_string($found) || $found === '' || $found === $blockService || !$this->isBlockable($found, $rootPageId)) {
                return null;
            }
            return $found;
        };
    }

    /**
     * @param list<array{start: int, end: int|null, openEnd: int}> $elements
     */
    private function isInside(int $offset, array $elements): bool
    {
        foreach ($elements as $element) {
            if ($offset > $element['start'] && $offset < ($element['end'] ?? $element['openEnd'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, string> $context
     */
    private function warnOnce(string $key, string $message, array $context): void
    {
        if (isset($this->loggedWarnings[$key])) {
            return;
        }
        $this->loggedWarnings[$key] = true;
        $this->logger?->warning($message, $context);
    }
}
