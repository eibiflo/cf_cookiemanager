<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Utility;

use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Writes JavaScript files that the web server delivers itself, without PHP.
 */
final class AssetFileUtility
{
    /**
     * The size of a written file is a multiple of this, see write().
     */
    private const BLOCK_SIZE = 16384;

    /**
     * Replace a script in one step, so a request running at the same time gets the old or the new
     * content, never a part of it.
     *
     * file_put_contents() and GeneralUtility::writeFile() empty the target before they write. A
     * visitor who loads it in that moment gets an empty or cut script, and an Apache process that
     * has the file mapped into memory (EnableMMAP, on by default) dies with a bus error, together
     * with every other request it serves. So the content goes to a file next to the target, and
     * rename() puts it in place. A file that already has the content is not touched.
     *
     * rename() alone is not enough: Apache reads the size first and opens the file after that. If
     * the file is replaced in between, it delivers the new file with the old size, cut or beyond
     * its end. So the content is filled up with spaces to a multiple of BLOCK_SIZE: small changes
     * (the configuration contains addresses of the page it was built on) keep the size. A change
     * that needs another block still has that short window.
     *
     * @return bool False when the file could not be replaced: the old one is then still complete
     */
    public static function write(string $path, string $content): bool
    {
        $content = str_pad($content, (int)ceil(strlen($content) / self::BLOCK_SIZE) * self::BLOCK_SIZE);

        if (is_file($path) && file_get_contents($path) === $content) {
            return true;
        }

        GeneralUtility::mkdir_deep(dirname($path));

        $temporaryPath = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
        // The size, because writeFile() also reports success for a write that a full disk cut short
        if (GeneralUtility::writeFile($temporaryPath, $content)
            && filesize($temporaryPath) === strlen($content)
            && rename($temporaryPath, $path)
        ) {
            return true;
        }

        if (is_file($temporaryPath)) {
            unlink($temporaryPath);
        }

        return false;
    }
}
