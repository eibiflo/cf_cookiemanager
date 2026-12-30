<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Tests\Unit\Service\Frontend;

use CodingFreaks\CfCookiemanager\Service\Frontend\ServiceClassifier;
use Doctrine\DBAL\Result;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Expression\ExpressionBuilder;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

#[AllowMockObjectsWithoutExpectations]
final class ServiceClassifierTest extends UnitTestCase
{
    protected function tearDown(): void
    {
        GeneralUtility::purgeInstances();
        parent::tearDown();
    }

    /**
     * A ConnectionPool for the next makeInstance() call that answers each query with the next
     * row set and counts the queries.
     *
     * @param list<list<array<string, mixed>>> $rowSets
     */
    private function queueConnectionPool(array $rowSets, int &$queries): void
    {
        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('select')->willReturnSelf();
        $queryBuilder->method('from')->willReturnSelf();
        $queryBuilder->method('innerJoin')->willReturnSelf();
        $queryBuilder->method('where')->willReturnSelf();
        $queryBuilder->method('expr')->willReturn($this->createMock(ExpressionBuilder::class));
        $queryBuilder->method('createNamedParameter')->willReturn(':p');
        $queryBuilder->method('executeQuery')->willReturnCallback(function () use (&$rowSets, &$queries): Result {
            $queries++;
            $result = $this->createMock(Result::class);
            $result->method('fetchAllAssociative')->willReturn(array_shift($rowSets) ?? []);
            return $result;
        });

        $pool = $this->createMock(ConnectionPool::class);
        $pool->method('getQueryBuilderForTable')->willReturn($queryBuilder);
        GeneralUtility::addInstance(ConnectionPool::class, $pool);
    }

    #[Test]
    public function readsTheServicesOncePerRootPage(): void
    {
        $queries = 0;
        $this->queueConnectionPool([[
            ['identifier' => 'youtube', 'provider' => '.youtube.com,.ytimg.com'],
            ['identifier' => 'googlerecaptcha', 'provider' => '.google.com/recaptcha,gstatic.com/recaptcha'],
            ['identifier' => 'laravel', 'provider' => ''],
        ]], $queries);
        $subject = new ServiceClassifier();

        self::assertSame('youtube', $subject->classifyByProvider('https://www.youtube.com/embed/x', 1));
        self::assertSame('googlerecaptcha', $subject->classifyByProvider('https://www.google.com/recaptcha/api.js', 1));
        self::assertFalse($subject->classifyByProvider('https://example.org/', 1));
        self::assertTrue($subject->knows('laravel', 1));
        self::assertFalse($subject->knows('vimeo', 1));
        self::assertSame(1, $queries, 'one query for any number of questions');
    }

    #[Test]
    public function matchesTheHostAtALabelBoundary(): void
    {
        $queries = 0;
        $this->queueConnectionPool([[
            ['identifier' => 'twitter', 'provider' => 'x.com,twitter.com'],
            ['identifier' => 'panomax', 'provider' => 'panomax.com'],
        ]], $queries);
        $subject = new ServiceClassifier();

        self::assertSame('panomax', $subject->classifyByProvider('https://www.panomax.com/embed/acme', 1));
        self::assertSame('twitter', $subject->classifyByProvider('https://x.com/acme/status/1', 1));
        self::assertSame('twitter', $subject->classifyByProvider('//platform.twitter.com/widgets.js', 1));
        self::assertFalse($subject->classifyByProvider('https://app.box.com/embed/1', 1));
        self::assertFalse($subject->classifyByProvider('/typo3temp/assets/x.com.js', 1));
    }

    #[Test]
    public function anEmptyProviderEntryMatchesNothing(): void
    {
        $queries = 0;
        $this->queueConnectionPool([[
            ['identifier' => 'broken', 'provider' => 'a.test,'],
            ['identifier' => 'spaces', 'provider' => ' , '],
            ['identifier' => 'youtube', 'provider' => ' youtube.com , youtube-nocookie.com ,'],
        ]], $queries);
        $subject = new ServiceClassifier();

        self::assertFalse($subject->classifyByProvider('https://example.org/', 1));
        self::assertFalse($subject->classifyByProvider('/typo3conf/ext/cf_cookiemanager/Resources/Public/JavaScript/thirdparty/consent.js', 1));
        self::assertSame('youtube', $subject->classifyByProvider('https://www.youtube-nocookie.com/embed/x', 1));
        self::assertSame('broken', $subject->classifyByProvider('https://a.test/x', 1));
    }

    /**
     * @return array<string, array{0: list<array<string, string>>}>
     */
    public static function bothOrdersProvider(): array
    {
        $rows = [
            ['identifier' => 'googlerecaptcha', 'provider' => '.google.com/recaptcha,gstatic.com/recaptcha'],
            ['identifier' => 'googlerecaptchaenterprise', 'provider' => 'www.google.com/recaptcha/enterprise,www.google.com/recaptcha/enterprise.js,gstatic.com/recaptcha'],
            ['identifier' => 'googletagmanager', 'provider' => '.googletagmanager.com'],
            ['identifier' => 'googleanalytics', 'provider' => 'google-analytics.com,www.googletagmanager.com/gtag/js'],
        ];

        return [
            'database order' => [$rows],
            'reversed' => [array_reverse($rows)],
        ];
    }

    #[Test]
    #[DataProvider('bothOrdersProvider')]
    public function theMostSpecificEntryWinsWhateverTheDatabaseOrder(array $rows): void
    {
        $queries = 0;
        $this->queueConnectionPool([$rows], $queries);
        $subject = new ServiceClassifier();

        self::assertSame('googlerecaptchaenterprise', $subject->classifyByProvider('https://www.google.com/recaptcha/enterprise.js?render=x', 1));
        self::assertSame('googlerecaptcha', $subject->classifyByProvider('https://www.google.com/recaptcha/api.js', 1));
        self::assertSame('googleanalytics', $subject->classifyByProvider('https://www.googletagmanager.com/gtag/js?id=G-1', 1));
        self::assertSame('googletagmanager', $subject->classifyByProvider('https://www.googletagmanager.com/gtm.js?id=GTM-1', 1));
        // Equal entries in two services: the alphabetically first identifier
        self::assertSame('googlerecaptcha', $subject->classifyByProvider('https://www.gstatic.com/recaptcha/releases/x/recaptcha__de.js', 1));
    }

    #[Test]
    public function logsAnEntryThatIsNoHostOncePerRequest(): void
    {
        $queries = 0;
        $this->queueConnectionPool([[
            ['identifier' => 'youtube', 'provider' => 'youtube,[server]'],
            ['identifier' => 'maps', 'provider' => 'maps.google'],
            ['identifier' => 'vimeo', 'provider' => '.vimeo.com'],
        ]], $queries);
        $messages = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function (string $message, array $context) use (&$messages): void {
            $messages[] = $context['entry'];
        });
        $subject = new ServiceClassifier();
        $subject->setLogger($logger);

        // Not shaped like a host: the text search of 2.x, so the block stays
        self::assertSame('youtube', $subject->classifyByProvider('https://www.youtube.com/embed/x', 1));
        self::assertSame('youtube', $subject->classifyByProvider('https://www.youtube-nocookie.com/embed/x', 1));
        // A run of labels inside the host still matches
        self::assertSame('maps', $subject->classifyByProvider('https://maps.google.com/maps?q=1', 1));
        self::assertSame('maps', $subject->classifyByProvider('https://maps.google.com/maps?q=2', 1));
        self::assertSame('vimeo', $subject->classifyByProvider('https://player.vimeo.com/video/1', 1));

        self::assertSame(['youtube', 'maps.google'], $messages, 'each entry once, no entry for a placeholder or a host');
    }

    #[Test]
    public function isRequiredForARequiredCategoryOrAReadOnlyService(): void
    {
        $queries = 0;
        $this->queueConnectionPool([[
            ['identifier' => 'cfcookiemanager', 'is_readonly' => 0, 'is_required' => 1],
            ['identifier' => 'fonts', 'is_readonly' => 1, 'is_required' => 0],
            ['identifier' => 'youtube', 'is_readonly' => 0, 'is_required' => 0],
            ['identifier' => 'youtube', 'is_readonly' => 0, 'is_required' => 0],
        ]], $queries);
        $subject = new ServiceClassifier();

        self::assertTrue($subject->isRequired('cfcookiemanager', 1));
        self::assertTrue($subject->isRequired('fonts', 1));
        self::assertFalse($subject->isRequired('youtube', 1));
        self::assertFalse($subject->isRequired('unknown', 1));
        self::assertSame(1, $queries);
    }
}
