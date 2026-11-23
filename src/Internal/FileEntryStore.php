<?php

declare(strict_types=1);

namespace Waffle\Commons\Cache\Internal;

use Waffle\Commons\Cache\Exception\CacheBackendUnavailableException;
use Waffle\Commons\Contracts\Cache\Constant;
use Waffle\Commons\Utils\Error\ErrorCapture;
use Waffle\Commons\Utils\File\AtomicFile;

/**
 * FileCache's storage: one file per key under `$baseDir/{sha256[0..2]}/{sha256[2..]}.cache`.
 *
 * Directories are created `0700` and files written `0600` through utils' {@see AtomicFile}
 * (whole or not at all, under an exclusive lock). Filesystem warnings are kept quiet through utils'
 * {@see ErrorCapture}, WITHOUT the `@` operator (POLICY-05): a failure still reaches the caller
 * through the returned bool, and a directory that cannot be created says why in its exception.
 *
 * @internal Not part of the public API; it may change without notice.
 */
final readonly class FileEntryStore
{
    /** @throws CacheBackendUnavailableException When the directory cannot be created or written. */
    public function __construct(
        private string $baseDir,
    ) {
        if (!is_dir($baseDir)) {
            [$created, $error] = ErrorCapture::run(static fn(): bool => mkdir($baseDir, 0o700, true));
            if (!$created && !is_dir($baseDir)) {
                // mkdir()'s own warning ("mkdir(): Permission denied") names the cause, never the path.
                throw new CacheBackendUnavailableException(backend: Constant::BACKEND_FILE, message: sprintf(
                    'Cache directory "%s" cannot be created%s.',
                    $baseDir,
                    $error === null ? '' : ': ' . $error->message,
                ));
            }
        }
        if (!is_writable($baseDir)) {
            throw new CacheBackendUnavailableException(backend: Constant::BACKEND_FILE, message: sprintf(
                'Cache directory "%s" is not writable.',
                $baseDir,
            ));
        }
    }

    /** @return array{value: scalar|array|null, expires: int|null, delta: float}|null null on a miss or a corrupt file. */
    public function read(string $key): ?array
    {
        $path = $this->pathFor($key);
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }

        [$contents] = ErrorCapture::run(static fn(): string|false => file_get_contents($path));

        return $contents === false ? null : EntryCodec::decode($contents);
    }

    public function write(string $key, string $payload): bool
    {
        $path = $this->pathFor($key);
        $dir = dirname($path);
        if (!is_dir($dir) && !self::attempt(static fn(): bool => mkdir($dir, 0o700, true)) && !is_dir($dir)) {
            return false;
        }

        try {
            return AtomicFile::write($path, $payload, mode: 0o600, lock: true);
        } catch (\Random\RandomException) {
            return false;
        }
    }

    public function remove(string $key): bool
    {
        $path = $this->pathFor($key);

        return !is_file($path) || self::attempt(static fn(): bool => unlink($path));
    }

    /**
     * False when any file or directory under the base directory could not be removed, an
     * unreadable one included: the walk skips a directory it cannot open and clears everything
     * else, then reports false while anything is left under the base directory. It never throws.
     */
    public function clear(): bool
    {
        if (!is_dir($this->baseDir)) {
            return true;
        }
        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->baseDir, \RecursiveDirectoryIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
                \RecursiveIteratorIterator::CATCH_GET_CHILD,
            );
            $ok = true;
            foreach ($iterator as $entry) {
                if (!$entry instanceof \SplFileInfo) {
                    continue;
                }
                $path = $entry->getPathname();
                $removed = $entry->isDir()
                    ? self::attempt(static fn(): bool => rmdir($path))
                    : self::attempt(static fn(): bool => unlink($path));
                $ok = $removed && $ok;
            }

            // A directory the walk could not open was skipped, not removed: it is still here.
            return $ok && !new \FilesystemIterator($this->baseDir)->valid();
        } catch (\UnexpectedValueException) {
            return false;
        }
    }

    private function pathFor(string $key): string
    {
        $hash = hash('sha256', $key);

        return (
            $this->baseDir
            . DIRECTORY_SEPARATOR
            . substr($hash, 0, 2)
            . DIRECTORY_SEPARATOR
            . substr($hash, 2)
            . '.cache'
        );
    }

    /**
     * Run a filesystem primitive with its PHP warning kept quiet (utils' {@see ErrorCapture},
     * POLICY-05, no `@`); the returned bool still carries the failure.
     *
     * @param \Closure(): bool $op
     */
    private static function attempt(\Closure $op): bool
    {
        return ErrorCapture::run($op)[0];
    }
}
