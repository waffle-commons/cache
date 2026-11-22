<?php

declare(strict_types=1);

namespace Waffle\Commons\Cache\Adapter;

use DateInterval;
use Predis\Client as PredisClient;
use Waffle\Commons\Cache\Exception\CacheBackendUnavailableException;
use Waffle\Commons\Cache\Internal\EntryCodec;
use Waffle\Commons\Cache\Internal\Expiry;
use Waffle\Commons\Cache\Internal\KeyValuePairs;
use Waffle\Commons\Cache\Internal\RedisEntryStore;
use Waffle\Commons\Cache\KeyValidator;
use Waffle\Commons\Cache\Trait\StampedeAwareTrait;
use Waffle\Commons\Contracts\Cache\CacheInterface;
use Waffle\Commons\Contracts\Cache\Constant;
use Waffle\Commons\Contracts\Cache\StampedeProtectionInterface;
use Waffle\Commons\Contracts\Data\Connection\ConnectionTrackerInterface;

/**
 * Redis-backed PSR-16 cache (RFC-013 §3.1).
 *
 * Production-grade adapter for distributed deployments (Sentinel target). Uses
 * Predis (pure-PHP, no ext-redis dependency). Payloads are JSON-encoded — no
 * PHP object deserialization, eliminating the Beta-0 audit's RCE vector
 * (OWASP A08). Trade-off: a value comes back as `json_decode(..., associative: true)`
 * gives it (an object as an associative array), and a value JSON cannot encode is
 * refused (`set()` returns false), the same as from ArrayCache and FileCache.
 *
 * A TTL of zero or less deletes the key (PSR-16), as the other adapters do; a
 * positive one becomes the key's Redis expiry (SETEX).
 *
 * Key prefix lets multiple Waffle apps share the same Redis instance without
 * collisions: e.g. `app:cache:user:42`.
 *
 * Stampede protection: implemented via {@see StampedeAwareTrait} (XFetch).
 *
 * DIAG-03: when a connection tracker is wired (dev only), each command marks the
 * shared connection open and closes it when the command returns.
 *
 * @implements StampedeProtectionInterface<mixed>
 */
final readonly class RedisCache implements CacheInterface, StampedeProtectionInterface
{
    use StampedeAwareTrait;

    private RedisEntryStore $store;

    public function __construct(
        PredisClient $client,
        string $prefix = 'waffle:cache:',
        private ?int $defaultTtl = null,
        ?ConnectionTrackerInterface $tracker = null,
    ) {
        $this->store = new RedisEntryStore($client, $prefix, $tracker);
    }

    /** @throws CacheBackendUnavailableException When Redis cannot be reached. */
    #[\Override]
    public function get(string $key, mixed $default = null): mixed
    {
        KeyValidator::assertValid($key);

        $raw = $this->store->read($key);
        $entry = $raw === null ? null : EntryCodec::decode($raw);

        return $entry === null || Expiry::isPast($entry['expires'], time()) ? $default : $entry['value'];
    }

    /** @throws CacheBackendUnavailableException When Redis cannot be reached. */
    #[\Override]
    public function set(string $key, mixed $value, int|DateInterval|null $ttl = null): bool
    {
        KeyValidator::assertValid($key);

        $now = time();
        $expires = Expiry::at($ttl, $this->defaultTtl, $now);
        $payload = EntryCodec::encode(['value' => $value, 'expires' => $expires, 'delta' => 0.0]);
        if ($payload === null && !Expiry::isPast($expires, $now)) {
            return false;
        }
        $this->store->write($key, $payload ?? '', $expires, $now);

        return true;
    }

    /** @throws CacheBackendUnavailableException When Redis cannot be reached. */
    #[\Override]
    public function delete(string $key): bool
    {
        KeyValidator::assertValid($key);

        $this->store->remove([$key]);
        return true;
    }

    /** @throws CacheBackendUnavailableException When Redis cannot be reached. */
    #[\Override]
    public function clear(): bool
    {
        $this->store->clear();
        return true;
    }

    /** @throws CacheBackendUnavailableException When Redis cannot be reached. */
    #[\Override]
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $validated = KeyValidator::assertValidAll($keys);
        if ($validated === []) {
            return [];
        }

        $now = time();
        $result = [];
        $payloads = $this->store->readMany($validated);
        foreach ($validated as $i => $key) {
            $raw = $payloads[$i] ?? null;
            $entry = $raw === null ? null : EntryCodec::decode($raw);
            $result[$key] = $entry === null || Expiry::isPast($entry['expires'], $now) ? $default : $entry['value'];
        }
        return $result;
    }

    /** @throws CacheBackendUnavailableException When Redis cannot be reached. */
    #[\Override]
    public function setMultiple(iterable $values, int|DateInterval|null $ttl = null): bool
    {
        $ok = true;
        foreach (KeyValuePairs::validated($values) as [$key, $value]) {
            $ok = $this->set($key, $value, $ttl) && $ok;
        }
        return $ok;
    }

    /** @throws CacheBackendUnavailableException When Redis cannot be reached. */
    #[\Override]
    public function deleteMultiple(iterable $keys): bool
    {
        $this->store->remove(KeyValidator::assertValidAll($keys));
        return true;
    }

    /** @throws CacheBackendUnavailableException When Redis cannot be reached. */
    #[\Override]
    public function has(string $key): bool
    {
        KeyValidator::assertValid($key);

        return $this->store->exists($key);
    }

    /** @throws CacheBackendUnavailableException When Redis cannot be reached. */
    #[\Override]
    public function compute(string $key, callable $callback, int $ttl, float $beta = Constant::DEFAULT_BETA): mixed
    {
        KeyValidator::assertValid($key);

        $raw = $this->store->read($key);
        $entry = $raw === null ? null : EntryCodec::decode($raw);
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
        if ($payload === null) {
            $this->store->remove([$key]);
        } else {
            $this->store->write($key, $payload, $expires, $now);
        }

        return $value;
    }
}
