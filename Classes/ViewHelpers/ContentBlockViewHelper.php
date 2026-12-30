<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\ViewHelpers;

use CodingFreaks\CfCookiemanager\Utility\HtmlTagWalker;
use TYPO3Fluid\Fluid\Core\ViewHelper\AbstractTagBasedViewHelper;

/**
 * Marks its content as a content block of one service: it stays hidden and inert until the
 * visitor agrees to that service, a placeholder offers "Load" in the meantime.
 *
 * Writes only the markup of the integrator contract,
 *
 *   <div data-cf-block="content" data-service="googlemaps">...</div>
 *
 * the middleware of the extension does the rest on every delivery (hidden, src and href held
 * back, scripts as type="text/plain"), the same way as for markup written by hand. Needs the
 * site setting content_blocker_enabled, without it the content is delivered as it is.
 *
 * Usage, the namespace cf is global (or declare
 * xmlns:cf="http://typo3.org/ns/CodingFreaks/CfCookiemanager/ViewHelpers"):
 *
 *   <cf:contentBlock service="googlemaps">
 *       <iframe src="https://www.google.com/maps/embed?pb=..."></iframe>
 *   </cf:contentBlock>
 *
 *   <cf:contentBlock service="googlerecaptcha" tag="section" class="contact">...</cf:contentBlock>
 *
 *   <cf:contentBlock service="googlerecaptcha" blockedClass="consent-pending">...</cf:contentBlock>
 *
 * blockedClass (data-cf-blocked-class, a TYPO3 addition to the library contract): the content
 * stays visible with these classes while the service is not accepted, instead of hidden, so a
 * note or a greyed out submit button can show. Scripts and frames inside stay inert all the same.
 *
 * service is the identifier of the service in the banner. A service the banner does not know
 * stays blocked without placeholder and is logged, a service the visitor cannot decline is
 * delivered as it is.
 */
final class ContentBlockViewHelper extends AbstractTagBasedViewHelper
{
    protected $tagName = 'div';

    public function initializeArguments(): void
    {
        parent::initializeArguments();
        $this->registerArgument('service', 'string', 'Identifier of the service in the banner, e.g. "googlemaps"', true);
        $this->registerArgument('tag', 'string', 'Tag name of the wrapper', false, 'div');
        $this->registerArgument('blockedClass', 'string', 'Classes while blocked instead of hidden, the content stays visible (data-cf-blocked-class)', false, '');
    }

    public function render(): string
    {
        $tagName = strtolower(trim((string)$this->arguments['tag']));
        if (preg_match('/^[a-z][a-z0-9-]*$/', $tagName) !== 1
            || in_array($tagName, HtmlTagWalker::VOID_ELEMENTS, true)
            || in_array($tagName, HtmlTagWalker::RAW_TEXT_ELEMENTS, true)
            || in_array($tagName, ['iframe', 'object', 'template', 'html', 'head', 'body'], true)
        ) {
            throw new \InvalidArgumentException(
                'cf:contentBlock: tag="' . $this->arguments['tag'] . '" cannot wrap content, use an element such as div or section.',
                1796030401
            );
        }

        $this->tag->setTagName($tagName);
        $this->tag->addAttribute('data-cf-block', 'content');
        $this->tag->addAttribute('data-service', trim((string)$this->arguments['service']));
        $blockedClass = trim((string)$this->arguments['blockedClass']);
        if ($blockedClass !== '') {
            $this->tag->addAttribute('data-cf-blocked-class', $blockedClass);
        }
        $this->tag->setContent((string)$this->renderChildren());
        $this->tag->forceClosingTag(true);

        return $this->tag->render();
    }
}
