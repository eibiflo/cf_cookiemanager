<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Tests\Unit\Service\Frontend;

use CodingFreaks\CfCookiemanager\Service\Frontend\TrackingService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * The local consent log: one row per stored choice, with its event and the accepted services.
 */
final class TrackingServiceTest extends UnitTestCase
{
    private function request(array $body): ServerRequest
    {
        return (new ServerRequest('https://example.org/', 'POST'))
            ->withHeader('User-Agent', 'Test agent')
            ->withParsedBody($body);
    }

    #[Test]
    public function recordConsentWritesTheEventAndTheAcceptedServices(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('insert')
            ->with(
                'tx_cfcookiemanager_domain_model_tracking',
                self::callback(static function (array $row): bool {
                    return $row['pid'] === 5
                        && $row['consent_type'] === 'custom'
                        && $row['consent_event'] === 'load'
                        && $row['accepted_services'] === 'cfcookiemanager,youtube'
                        && $row['language_code'] === 'de-DE'
                        && $row['user_agent'] === 'Test agent'
                        && $row['navigator'] === 0;
                })
            );
        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getConnectionForTable')->willReturn($connection);

        $subject = new TrackingService($connectionPool, $this->createStub(LoggerInterface::class));

        self::assertTrue($subject->recordConsent($this->request([
            'languageCode' => 'de-DE',
            'referrer' => '',
            'navigator' => 'false',
            'consent_type' => 'custom',
            'consent_event' => 'load',
            'accepted_services' => 'cfcookiemanager,youtube',
        ]), 5));
    }

    #[Test]
    public function aRequestFromAnOlderTrackingScriptKeepsBothFieldsEmpty(): void
    {
        $subject = new TrackingService($this->createStub(ConnectionPool::class), $this->createStub(LoggerInterface::class));

        $data = $subject->parseConsentData(['consent_type' => 'all', 'languageCode' => 'en'], $this->request([]));

        self::assertSame('', $data['consentEvent']);
        self::assertSame('', $data['acceptedServices']);
        self::assertSame('all', $data['consentType']);
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function eventProvider(): array
    {
        return [
            'first choice' => ['first', 'first'],
            'changed choice' => ['change', 'change'],
            'placeholder' => ['load', 'load'],
            'unknown' => ['all', ''],
            'upper case' => ['LOAD', ''],
            'array' => [['load'], ''],
        ];
    }

    #[Test]
    #[DataProvider('eventProvider')]
    public function onlyKnownEventsAreWritten(mixed $event, string $expected): void
    {
        $subject = new TrackingService($this->createStub(ConnectionPool::class), $this->createStub(LoggerInterface::class));

        self::assertSame($expected, $subject->normalizeConsentEvent($event));
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function servicesProvider(): array
    {
        return [
            'list' => ['cfcookiemanager,youtube', 'cfcookiemanager,youtube'],
            'blanks and duplicates' => [' youtube , youtube,,vimeo ', 'youtube,vimeo'],
            'markup and spaces are dropped' => ['youtube,<script>,google maps,google-maps_2', 'youtube,google-maps_2'],
            'not a string' => [['youtube'], ''],
            'empty' => ['', ''],
        ];
    }

    #[Test]
    #[DataProvider('servicesProvider')]
    public function acceptedServicesKeepOnlyServiceIdentifiers(mixed $services, string $expected): void
    {
        $subject = new TrackingService($this->createStub(ConnectionPool::class), $this->createStub(LoggerInterface::class));

        self::assertSame($expected, $subject->normalizeAcceptedServices($services));
    }

    #[Test]
    public function aLongListIsCutAtAWholeIdentifier(): void
    {
        $subject = new TrackingService($this->createStub(ConnectionPool::class), $this->createStub(LoggerInterface::class));
        $identifiers = [];
        for ($i = 0; $i < 400; $i++) {
            $identifiers[] = 'service' . $i;
        }

        $list = $subject->normalizeAcceptedServices(implode(',', $identifiers));

        self::assertLessThanOrEqual(2000, strlen($list));
        self::assertStringStartsWith('service0,service1,', $list);
        self::assertContains(substr($list, (int)strrpos($list, ',') + 1), $identifiers);
    }

    #[Test]
    public function theTrackingScriptSendsTheEventAndTheAcceptedServices(): void
    {
        $script = (string)file_get_contents(dirname(__DIR__, 4) . '/Resources/Public/JavaScript/Tracking.js');

        self::assertStringContainsString('consent_event: consent_event,', $script);
        self::assertStringContainsString("accepted_services: (user_preferences.accepted_categories || []).join(','),", $script);
        self::assertStringContainsString('consent_type:  user_preferences.accept_type,', $script);
    }
}
