<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Event;

/**
 * Dispatched for every form of a page while the content blocker is switched on, after the
 * built-in captcha detection (FormServiceDetector) made its proposal.
 *
 * A listener can name the service the whole form waits for (a captcha or form service of its
 * own), change the proposal, or clear it with null so the form stays as it is. The form is held
 * back only if the banner knows the service and the visitor can decline it. The markup of the
 * form must not be changed here, it is read only.
 */
final class ClassifyFormEvent
{
    /**
     * @param string $formHtml The form, from its opening tag to its closing tag
     * @param list<string> $markers The captcha markers found in the form, e.g. "g-recaptcha"
     * @param string|null $serviceIdentifier The service proposed by the detection, null if none
     * @param int $rootPageId The root page of the site
     */
    public function __construct(
        private readonly string $formHtml,
        private readonly array $markers,
        private ?string $serviceIdentifier,
        private readonly int $rootPageId,
    ) {}

    public function getFormHtml(): string
    {
        return $this->formHtml;
    }

    /**
     * @return list<string>
     */
    public function getMarkers(): array
    {
        return $this->markers;
    }

    public function getServiceIdentifier(): ?string
    {
        return $this->serviceIdentifier;
    }

    /**
     * The service the whole form waits for, null to leave the form as it is.
     */
    public function setServiceIdentifier(?string $serviceIdentifier): void
    {
        $this->serviceIdentifier = $serviceIdentifier === '' ? null : $serviceIdentifier;
    }

    public function getRootPageId(): int
    {
        return $this->rootPageId;
    }
}
