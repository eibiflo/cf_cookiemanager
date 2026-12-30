<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Tests\Unit\Utility;

use CodingFreaks\CfCookiemanager\Utility\AssetFileUtility;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * Test case for the writer of files that the web server delivers itself.
 */
final class AssetFileUtilityTest extends UnitTestCase
{
    private string $directory;

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = Environment::getPublicPath() . '/typo3temp/assets/cf-asset-file-' . bin2hex(random_bytes(4));
        $this->path = $this->directory . '/cookieconfig0.js';
    }

    protected function tearDown(): void
    {
        GeneralUtility::rmdir($this->directory, true);

        parent::tearDown();
    }

    #[Test]
    public function writeCreatesTheFileAndItsDirectory(): void
    {
        self::assertTrue(AssetFileUtility::write($this->path, 'var a = 1;'));
        self::assertSame('var a = 1;', rtrim((string)file_get_contents($this->path)));
        self::assertSame(['cookieconfig0.js'], $this->filesInDirectory());
    }

    /**
     * The handle stands for the web server that is delivering the file. Written in place, it reads
     * the new and shorter content here instead of the one it opened.
     */
    #[Test]
    public function writeKeepsTheOldContentForAReaderThatHasTheFileOpen(): void
    {
        $old = str_repeat("var old = 'consent text';\n", 2500);
        AssetFileUtility::write($this->path, $old);
        $reader = fopen($this->path, 'rb');
        self::assertIsResource($reader);

        self::assertTrue(AssetFileUtility::write($this->path, 'var b = 2;'));

        self::assertSame($old, rtrim((string)stream_get_contents($reader), ' '));
        fclose($reader);
        self::assertSame('var b = 2;', rtrim((string)file_get_contents($this->path)));
        self::assertSame(['cookieconfig0.js'], $this->filesInDirectory());
    }

    /**
     * Apache reads the size before it opens the file. The two sizes are those of the configuration
     * built on two pages with addresses of different length.
     */
    #[Test]
    public function writeKeepsTheFileSizeWhenTheContentChangesSlightly(): void
    {
        AssetFileUtility::write($this->path, str_repeat('a', 95564));
        clearstatcache();
        $size = filesize($this->path);

        AssetFileUtility::write($this->path, str_repeat('b', 95684));
        clearstatcache();

        self::assertSame($size, filesize($this->path));
        self::assertSame(str_repeat('b', 95684), rtrim((string)file_get_contents($this->path)));
    }

    #[Test]
    public function writeDoesNotTouchAFileThatAlreadyHasTheContent(): void
    {
        AssetFileUtility::write($this->path, 'var a = 1;');
        touch($this->path, 1700000000);
        clearstatcache();
        $inode = fileinode($this->path);

        self::assertTrue(AssetFileUtility::write($this->path, 'var a = 1;'));

        clearstatcache();
        self::assertSame(1700000000, filemtime($this->path));
        self::assertSame($inode, fileinode($this->path));
    }

    /**
     * A directory in place of the file lets rename() fail for every user, also for root.
     */
    #[Test]
    public function writeReportsAFailedReplacementAndLeavesNoTemporaryFile(): void
    {
        GeneralUtility::mkdir_deep($this->path);

        self::assertFalse(@AssetFileUtility::write($this->path, 'var a = 1;'));
        self::assertSame(['cookieconfig0.js'], $this->filesInDirectory());
    }

    /**
     * @return list<string>
     */
    private function filesInDirectory(): array
    {
        return array_values(array_diff((array)scandir($this->directory), ['.', '..']));
    }
}
