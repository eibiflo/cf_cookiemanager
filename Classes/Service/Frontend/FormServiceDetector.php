<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Service\Frontend;

use CodingFreaks\CfCookiemanager\Event\ClassifyFormEvent;
use CodingFreaks\CfCookiemanager\Utility\HtmlTagWalker;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Which service a form waits for: the captcha it carries.
 *
 * A form with a captcha cannot be sent without the captcha, and the captcha contacts its vendor
 * as soon as its script runs. So the whole form is held back as one content block until the
 * visitor agrees (operator decision of 30.11.2026), not only the captcha.
 *
 * Markers, all inside the <form>, matched against the original markup of the common TYPO3
 * integrations (fixtures in Tests/Unit/Fixtures/Forms/):
 *
 * - an element with data-sitekey and the class g-recaptcha (evoweb/recaptcha for EXT:form,
 *   visible and invisible on the submit button, in2code/powermailrecaptcha,
 *   traw/powermailcaptcha v2), h-captcha, cf-turnstile or frc-captcha (traw/powermailcaptcha),
 * - the element #powermail-gRecaptcha or a field named g-recaptcha-response (reCAPTCHA v3 of
 *   traw/powermailcaptcha),
 * - a script of one of the captcha services the banner knows.
 *
 * A marker only counts for a service the banner knows and the visitor can decline. hCaptcha,
 * Turnstile and Friendly Captcha are not in the CodingFreaks catalogue yet, their identifiers
 * here are the ones a catalogue entry is expected to get. ClassifyFormEvent lets a listener name
 * the service of any other form.
 *
 * Not found: widgets that JavaScript creates later, markers outside the <form>, forms loaded by
 * AJAX, recaptcha.net as script host.
 */
final class FormServiceDetector
{
    /**
     * Marker => candidate service identifiers, the first one the banner knows wins.
     */
    public const MARKERS = [
        'g-recaptcha' => ['googlerecaptcha', 'googlerecaptchaenterprise'],
        'g-recaptcha-response' => ['googlerecaptcha', 'googlerecaptchaenterprise'],
        'powermail-gRecaptcha' => ['googlerecaptcha', 'googlerecaptchaenterprise'],
        'h-captcha' => ['hcaptcha'],
        'cf-turnstile' => ['cloudflareturnstile', 'turnstile'],
        'frc-captcha' => ['friendlycaptcha'],
    ];

    /**
     * The markers that are a class, they count together with data-sitekey on the same element.
     */
    private const CLASS_MARKERS = ['g-recaptcha', 'h-captcha', 'cf-turnstile', 'frc-captcha'];

    public function __construct(
        private readonly EventDispatcherInterface $eventDispatcher,
    ) {}

    /**
     * The service the form waits for, null if it stays as it is.
     *
     * @param string $formHtml The form, from its opening tag to its closing tag
     * @param \Closure(string): (string|false) $classify the service of an address, false if none
     * @param \Closure(string): bool $isBlockable whether the banner knows the service and the
     *        visitor can decline it
     */
    public function detect(string $formHtml, int $rootPageId, \Closure $classify, \Closure $isBlockable): ?string
    {
        $markers = [];
        $scriptServices = [];
        $captchaServices = array_unique(array_merge(...array_values(self::MARKERS)));

        foreach (HtmlTagWalker::openingTags($formHtml) as $tag) {
            $attributes = HtmlTagWalker::parseAttributes($tag['raw']);

            if (HtmlTagWalker::attribute($attributes, 'data-sitekey') !== null) {
                foreach (self::CLASS_MARKERS as $class) {
                    if (HtmlTagWalker::hasClass($attributes, $class)) {
                        $markers[] = $class;
                    }
                }
            }
            if (HtmlTagWalker::attributeValue($attributes, 'name') === 'g-recaptcha-response') {
                $markers[] = 'g-recaptcha-response';
            }
            if (HtmlTagWalker::attributeValue($attributes, 'id') === 'powermail-gRecaptcha') {
                $markers[] = 'powermail-gRecaptcha';
            }

            if ($tag['name'] === 'script') {
                $src = trim((string)HtmlTagWalker::attributeValue($attributes, 'src'));
                $service = $src !== '' ? $classify($src) : false;
                if (is_string($service) && in_array($service, $captchaServices, true)) {
                    $scriptServices[] = $service;
                }
            }
        }

        $markers = array_values(array_unique($markers));
        $proposal = $this->propose($markers, array_values(array_unique($scriptServices)), $isBlockable);

        $event = $this->eventDispatcher->dispatch(new ClassifyFormEvent($formHtml, $markers, $proposal, $rootPageId));
        $service = $event instanceof ClassifyFormEvent ? $event->getServiceIdentifier() : $proposal;

        return $service !== null && $isBlockable($service) ? $service : null;
    }

    /**
     * The first candidate of the markers the banner can hold back. A script in the form that
     * names one of the candidates (enterprise.js of reCAPTCHA Enterprise) goes first.
     *
     * @param list<string> $markers
     * @param list<string> $scriptServices
     * @param \Closure(string): bool $isBlockable
     */
    private function propose(array $markers, array $scriptServices, \Closure $isBlockable): ?string
    {
        foreach ($markers as $marker) {
            $candidates = self::MARKERS[$marker] ?? [];
            $ordered = array_merge(array_values(array_intersect($scriptServices, $candidates)), $candidates);
            foreach ($ordered as $candidate) {
                if ($isBlockable($candidate)) {
                    return $candidate;
                }
            }
        }

        foreach ($scriptServices as $service) {
            if ($isBlockable($service)) {
                return $service;
            }
        }

        return null;
    }
}
