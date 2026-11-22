<?php

declare(strict_types=1);

namespace Waffle\Commons\Cache\Adapter;

use DateInterval;
use IgorPhp\IgorBundle\Attribute\WorkerSafe;
use Waffle\Commons\Cache\Exception\CacheBackendUnavailableException;
use Waffle\Commons\Cache\Internal\EntryCodec;
use Waffle\Commons\Cache\Internal\Expiry;
use Waffle\Commons\Cache\Internal\FileEntryStore;
use Waffle\Commons\Cache\Internal\KeyValuePairs;
use Waffle\Commons\Cache\KeyValidator;
use Waffle\Commons\Cache\Trait\StampedeAwareTrait;
use Waffle\Commons\Contracts\Cache\CacheInterface;
use Waffle\Commons\Contracts\Cache\Constant;
use Waffle\Commons\Contracts\Cache\StampedeProtectionInterface;

/**
 * Filesystem-backed PSR-16 cache (RFC-013 §3.1).
 *
 * Each key is stored as a separate file under `$baseDir/{sha256(key)[0..2]}/{sha256(key)[2..]}.cache`,
 * keeping any one directory small.
 *
 * Security: directories created with `0700`, files with `0600` — addresses the
 * `/tmp` RCE risk RFC-013 calls out. Writes are atomic via tempfile + `rename`.
 * Payloads use JSON (no PHP object deserialization) — eliminates the Beta-0
 * audit's insecure-deserialization vector (OWASP A08). Trade-off: a value comes
 * back as `json_decode(..., associative: true)` gives it (an object as an
 * associative array), and a value JSON cannot encode is refused (`set()` returns
 * false), the same as from ArrayCache and RedisCache.
 *
 * Stampede protection: implemented via {@see StampedeAwareTrait} (XFetch).
 *
 * @implements StampedeProtectionInterface<scalar|array|null>
 */
final readonly class FileCache implements CacheInterface, StampedeProtectionInterface
{
    use StampedeAwareTrait;

    private FileEntryStore $store;

    /** @throws CacheBackendUnavailableException When the directory cannot be created or written. */
    public function __construct(
        string $baseDir,
        private ?int $defaultTtl = null,
    ) {
        $this->store = new FileEntryStore($baseDir);
    }

    #[WorkerSafe(
        reason: 'the store removes files on disk; it holds only the readonly base directory, so no worker memory changes',
    )]
    #[\Override]
    public function get(string $key, mixed $default = null): mixed
    {
        KeyValidator::assertValid($key);

        $entry = $this->store->read($key);
        if ($entry === null) {
            return $default;
        }
        if (Expiry::isPast($entry['expires'], time())) {
            $this->store->remove($key);
            return $default;
        }
        return $entry['value'];
    }

    #[WorkerSafe(
        reason: 'the store removes files on disk; it holds only the readonly base directory, so no worker memory changes',
    )]
    #[\Override]
    public function set(string $key, mixed $value, int|DateInterval|null $ttl = null): bool
    {
        KeyValidator::assertValid($key);

        $now = time();
        $expires = Expiry::at($ttl, $this->defaultTtl, $now);
        if (Expiry::isPast($expires, $now)) {
            return $this->store->remove($key);
        }
        $payload = EntryCodec::encode(['value' => $value, 'expires' => $expires, 'delta' => 0.0]);

        return $payload !== null && $this->store->write($key, $payload);
    }

    #[WorkerSafe(
        reason: 'the store removes files on disk; it holds only the readonly base directory, so no worker memory changes',
    )]
    #[\Override]
    public function delete(string $key): bool
    {
        KeyValidator::assertValid($key);

        return $this->store->remove($key);
    }

    #[WorkerSafe(
        reason: 'the store removes files on disk; it holds only the readonly base directory, so no worker memory changes',
    )]
    #[\Override]
    public function clear(): bool
    {
        return $this->store->clear();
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
        foreach (KeyValuePairs::validated($values) as [$key, $value]) {
            $ok = $this->set($key, $value, $ttl) && $ok;
        }
        return $ok;
    }

    #[WorkerSafe(
        reason: 'the store removes files on disk; it holds only the readonly base directory, so no worker memory changes',
    )]
    #[\Override]
    public function deleteMultiple(iterable $keys): bool
    {
        $ok = true;
        foreach (KeyValidator::assertValidAll($keys) as $key) {
            $ok = $this->store->remove($key) && $ok;
        }
        return $ok;
    }

    #[\Override]
    public function has(string $key): bool
    {
        KeyValidator::assertValid($key);

        $entry = $this->store->read($key);
        return $entry !== null && !Expiry::isPast($entry['expires'], time());
    }

    #[WorkerSafe(
        reason: 'the store removes files on disk; it holds only the readonly base directory, so no worker memory changes',
    )]
    #[\Override]
    public function compute(string $key, callable $callback, int $ttl, float $beta = Constant::DEFAULT_BETA): mixed
    {
        KeyValidator::assertValid($key);

        $entry = $this->store->read($key);
        $now = time();
        if (
            $entry !== null
            && !Expiry::isPast($entry['expires'], $now)
            && !$this->xfetchShouldRecompute($entry['expires'] ?? PHP_INT_MAX, $entry['delta'], $beta)
        ) {
            return $entry['value'];
        }

        $start = microtime(true);
        $value = $callback();
        $duration = microtime(true) - $start;

        $expires = $now + $ttl;
        $payload = EntryCodec::encode(['value' => $value, 'expires' => $expires, 'delta' => $duration]);
        if (Expiry::isPast($expires, $now) || $payload === null) {
            $this->store->remove($key);
        } else {
            $this->store->write($key, $payload);
        }

        return $value;
    }
}
