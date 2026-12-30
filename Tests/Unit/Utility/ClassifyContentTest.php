<?php
declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Tests\Functional;

use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;
use CodingFreaks\CfCookiemanager\Utility\RenderUtility;
use Psr\EventDispatcher\EventDispatcherInterface;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\View\ViewFactoryInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;


/**
 * ClassifyContentTest
 *
 * This class contains unit tests for the ClassifyContent method of the RenderUtility class.
 */
#[AllowMockObjectsWithoutExpectations]
final class ClassifyContentTest extends UnitTestCase
{

    private $renderUtility;
    private $eventDispatcher;
    private $connectionPool;
    private $queryBuilder;
    private $dbalResultMock;

    /**
     * Set up the test environment before each test case.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $this->connectionPool = $this->createMock(ConnectionPool::class);
        $this->queryBuilder = $this->createMock(QueryBuilder::class);
        $viewFactory = $this->createStub(ViewFactoryInterface::class);
        $this->renderUtility = new RenderUtility($this->eventDispatcher, $viewFactory);
        $this->dbalResultMock = $this->createMock(\Doctrine\DBAL\Result::class);

        // Mock GeneralUtility::makeInstance to return our mock ConnectionPool
        GeneralUtility::addInstance(ConnectionPool::class, $this->connectionPool);
    }

    /**
     * Test the ClassifyContent method with database result.
     *
     * @dataProvider domainDataProvider
     *
     * @param string $testDomain The domain to be tested.
     * @param string|false $expectedResult The expected result for the given domain.
     */
    #[DataProvider('domainDataProvider')]
    #[Test]
    public function testClassifyContentWithDbResult(string $testDomain, string|false $expectedResult): void
    {
        // Mock database query
        $this->connectionPool->expects($this->once())
            ->method('getQueryBuilderForTable')
            ->willReturn($this->queryBuilder);

        // Mock DBAL Result
        $this->dbalResultMock->method('fetchAllAssociative')
            ->willReturn([
                [
                    'provider' => 'test.com,google.com,youtube.com',
                    'identifier' => 'serviceIdentifierDB'
                ]
            ]);

        $this->queryBuilder->expects($this->once())
            ->method('executeQuery')
            ->willReturn($this->dbalResultMock);

        // Call classifyContent
        $result = $this->renderUtility->classifyContent($testDomain,["uid" => 1]);
        $this->assertSame($expectedResult, $result);
    }

    /**
     * Data provider for testClassifyContentWithDbResult.
     * Provides test data consisting of test domains and their expected results.
     *
     * @return array The test data.
     */
    public static function domainDataProvider(): array
    {
        return [
            ['https://analytics.google.com/', 'serviceIdentifierDB'],
            ['https://tagmanager.google.com?test', 'serviceIdentifierDB'],
            ['//google.com', 'serviceIdentifierDB'],
            // Without a scheme the browser loads it from the page's own host
            ['analytics.google.com', false],
            ['https://www.notgoogle.com/', false],
        ];
    }

    /**
     * Clean up the test environment after each test case.
     */
    protected function tearDown(): void
    {
        GeneralUtility::purgeInstances();
        parent::tearDown();
    }
}
