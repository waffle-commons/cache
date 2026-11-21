<?php

declare(strict_types=1);

namespace Waffle\Commons\Cache\Adapter;

use DateInterval;
use DateTimeImmutable;
use Waffle\Commons\Cache\Exception\CacheBackendUnavailableException;
use Waffle\Commons\Cache\KeyValidator;
use Waffle\Commons\Cache\Trait\StampedeAwareTrait;
use Waffle\Commons\Contracts\Cache\CacheInterface;
use Waffle\Commons\Contracts\Cache\Constant;
use Waffle\Commons\Contracts\Cache\StampedeProtectionInterface;
use Waffle\Commons\Utils\File\AtomicFile;

/**
 * Filesystem-backed PSR-16 cache (RFC-013 §3.1).
 *
 * Each key is stored as a separate file under `$baseDir/{sha256(key)[0..2]}/{sha256(key)[2..]}.cache`,
 * keeping any one directory small.
 *
 * Security: directories created with `0700`, files with `0600` — addresses the
 * `/tmp` RCE risk RFC-013 calls out. Writes are atomic via tempfile + `rename`.
 * Payloads use JSON (no PHP object deserialization) — eliminates the Beta-0
 * audit's insecure-deserialization vector (OWASP A08). Trade-off: only
 * JSON-encodable values (scalars, arrays, stdClass) round-trip.
 *
 * Stampede protection: implemented via {@see StampedeAwareTrait} (XFetch).
 *
 * @implements StampedeProtectionInterface<mixed>
 */
final readonly class FileCache implements CacheInterface, StampedeProtectionInterface
{
    use StampedeAwareTrait;

    public function __construct(
        private string $baseDir,
        private ?int $defaultTtl = null,
    ) {
        if (
            !is_dir($this->baseDir)
            && !$this->attempt(fn(): bool => mkdir($this->baseDir, 0o700, true))
            && !is_dir($this->baseDir)
        ) {
            throw new CacheBackendUnavailableException(backend: Constant::BACKEND_FILE, message: sprintf(
                'Cache directory "%s" cannot be created.',
                $this->baseDir,
            ));
        }
        if (!is_writable($this->baseDir)) {
            throw new CacheBackendUnavailableException(backend: Constant::BACKEND_FILE, message: sprintf(
                'Cache directory "%s" is not writable.',
                $this->baseDir,
            ));
        }
    }

    #[\Override]
    public function get(string $key, mixed $default = null): mixed
    {
        KeyValidator::assertValid($key);

        $entry = $this->readEntry($key);
        if ($entry === null) {
            return $default;
        }
        if ($entry['expires'] !== null && $entry['expires'] <= time()) {
            $this->delete($key);
            return $default;
        }
        return $entry['value'];
    }

    #[\Override]
    public function set(string $key, mixed $value, int|DateInterval|null $ttl = null): bool
    {
        KeyValidator::assertValid($key);

        return $this->writeEntry($key, [
            'value' => $value,
            'expires' => $this->resolveExpiry($ttl),
            'delta' => 0.0,
        ]);
    }

    #[\Override]
    public function delete(string $key): bool
    {
        KeyValidator::assertValid($key);

        $path = $this->pathFor($key);
        if (!is_file($path)) {
            return true;
        }

        return $this->attempt(fn(): bool => unlink($path));
    }

    #[\Override]
    public function clear(): bool
    {
        if (!is_dir($this->baseDir)) {
            return true;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->baseDir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            if (!$entry instanceof \SplFileInfo) {
                continue;
            }
            $path = $entry->getPathname();
            $entry->isDir() ? $this->attempt(fn(): bool => rmdir($path)) : $this->attempt(fn(): bool => unlink($path));
        }
        return true;
    }

    #[\Override]
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $result = [];
        foreach (KeyValidator::assertValidAll($keys) as $key) {
            $result[$key] = $this->get($key, $default);
        }
        return $result;
    }

    #[\Override]
    public function setMultiple(iterable $values, int|DateInterval|null $ttl = null): bool
    {
        $ok = true;
        foreach ($values as $key => $value) {
            if (!is_string($key)) {
                throw new \Waffle\Commons\Cache\Exception\InvalidCacheKeyException(key: '', message: sprintf(
                    'Cache key must be a string, got %s.',
                    get_debug_type($key),
                ));
            }
            $ok = $this->set($key, $value, $ttl) && $ok;
        }
        return $ok;
    }

    #[\Override]
    public function deleteMultiple(iterable $keys): bool
    {
        $ok = true;
        foreach (KeyValidator::assertValidAll($keys) as $key) {
            $ok = $this->delete($key) && $ok;
        }
        return $ok;
    }

    #[\Override]
    public function has(string $key): bool
    {
        KeyValidator::assertValid($key);
        $entry = $this->readEntry($key);
        if ($entry === null) {
            return false;
        }
        return $entry['expires'] === null || $entry['expires'] > time();
    }

    #[\Override]
    public function compute(string $key, callable $callback, int $ttl, float $beta = Constant::DEFAULT_BETA): mixed
    {
        KeyValidator::assertValid($key);

        $entry = $this->readEntry($key);
        $now = time();

        $cached = $entry !== null && ($entry['expires'] === null || $entry['expires'] > $now);
        if ($cached) {
            $expiresAt = $entry['expires'] ?? PHP_INT_MAX;
            $delta = $entry['delta'];
            if (!$this->xfetchShouldRecompute($expiresAt, $delta, $beta)) {
                return $entry['value'];
            }
        }

        $start = microtime(true);
        $value = $callback();
        $duration = microtime(true) - $start;

        $this->writeEntry($key, [
            'value' => $value,
            'expires' => $now + $ttl,
            'delta' => $duration,
        ]);

        return $value;
    }

    /** @return array{value: mixed, expires: int|null, delta: float}|null */
    private function readEntry(string $key): ?array
    {
        $path = $this->pathFor($key);
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }

        $contents = $this->readFile($path);
        if ($contents === false) {
            return null;
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($contents, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($decoded) || !array_key_exists('value', $decoded)) {
            return null;
        }

        $expires = array_key_exists('expires', $decoded) ? $decoded['expires'] : null;
        $delta = array_key_exists('delta', $decoded) ? $decoded['delta'] : null;
        return [
            'value' => $decoded['value'],
            'expires' => is_int($expires) ? $expires : null,
            'delta' => is_numeric($delta) ? (float) $delta : 0.0,
        ];
    }

    /** @param array{value: mixed, expires: int|null, delta: float} $entry */
    private function writeEntry(string $key, array $entry): bool
    {
        $path = $this->pathFor($key);
        $dir = dirname($path);
        if (!is_dir($dir) && !$this->attempt(fn(): bool => mkdir($dir, 0o700, true)) && !is_dir($dir)) {
            return false;
        }

        try {
            $payload = json_encode($entry, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }

        // Whole or not at all, owner-only, under an exclusive lock (utils' AtomicFile: an unpredictable temporary
        // name, removed on failure, the mode set before the file appears).
        try {
            return AtomicFile::write($path, $payload, mode: 0o600, lock: true);
        } catch (\Random\RandomException) {
            return false;
        }
    }

    /**
     * Run a filesystem primitive with PHP warnings neutralised WITHOUT the `@`
     * operator (POLICY-05 / zero-baseline): a scoped handler swallows the native
     * warning while failure still surfaces through the returned bool.
     *
     * @param callable(): bool $op
     */
    private function attempt(callable $op): bool
    {
        set_error_handler(static fn(): bool => true);

        try {
            return $op();
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Read a file with warnings neutralised WITHOUT the `@` operator (POLICY-05);
     * returns false on failure exactly as file_get_contents() does.
     */
    private function readFile(string $path): string|false
    {
        set_error_handler(static fn(): bool => true);

        try {
            return file_get_contents($path);
        } finally {
            restore_error_handler();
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

    private function resolveExpiry(int|DateInterval|null $ttl): ?int
    {
        if ($ttl === null) {
            return $this->defaultTtl === null ? null : time() + $this->defaultTtl;
        }
        if (is_int($ttl)) {
            return time() + $ttl;
        }
        return new DateTimeImmutable()->add($ttl)->getTimestamp();
    }
}
