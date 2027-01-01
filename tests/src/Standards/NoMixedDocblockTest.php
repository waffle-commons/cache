<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Cache\Standards;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * M-kernel-03: no docblock in the component's source spells `mixed`. The native `mixed`
 * left in the code is the one PSR-6, PSR-16 and the stampede contract declare, which an
 * implementation cannot narrow (a parameter type may only widen).
 */
#[CoversNothing]
final class NoMixedDocblockTest extends TestCase
{
    public function testNoDocblockInSourceSpellsMixed(): void
    {
        $offenders = [];
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/src', FilesystemIterator::SKIP_DOTS),
        );
        foreach ($files as $file) {
            if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            static::assertIsString($source);
            foreach (token_get_all($source) as $token) {
                if (is_array($token) && $token[0] === T_DOC_COMMENT && preg_match('/\bmixed\b/', $token[1]) === 1) {
                    $offenders[] = $file->getFilename() . ' (line ' . $token[2] . ')';
                }
            }
        }

        static::assertSame([], $offenders);
    }
}
