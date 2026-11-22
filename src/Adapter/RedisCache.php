<?php

declare(strict_types=1);

namespace Waffle\Commons\Cache\Adapter;

use DateInterval;
use Predis\Client as PredisClient;
use Psr\Clock\ClockInterface;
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
use Waffle\Commons\Utils\Clock\SystemClock;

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
 * positive one becomes the key's Redis expiry (SETEX). Redis's TTL is the only
 * expiry an entry has: `get()`, `getMultiple()`, `has()` and `compute()` all
 * follow it, so an EXPIRE from another writer is honoured and no host clock (the
 * writer's or the reader's) decides when an entry ends. The injected clock only
 * turns a `DateInterval` TTL into seconds.
 *
 * Key prefix lets multiple Waffle apps share the same Redis instance without
 * collisions: e.g. `app:cache:user:42`.
 *
 * Stampede protection: implemented via {@see StampedeAwareTrait} (XFetch).
 *
 * DIAG-03: when a connection tracker is wired (dev only), each command marks the
 * shared connection open and closes it when the command returns.
 *
 * @implements StampedeProtectionInterface<scalar|array|null>
 */
final readonly class RedisCache implements CacheInterface, StampedeProtectionInterface
{
    use StampedeAwareTrait;

    private RedisEntryStore $store;

    private ClockInterface $clock;

    public function __construct(
        PredisClient $client,
        string $prefix = 'waffle:cache:',
        private ?int $defaultTtl = null,
        ?ConnectionTrackerInterface $tracker = null,
        ?ClockInterface $clock = null,
    ) {
        $this->store = new RedisEntryStore($client, $prefix, $tracker);
        $this->clock = $clock ?? new SystemClock();
    }

    /** @throws CacheBackendUnavailableException When Redis cannot be reached. */
    #[\Override]
    public function get(string $key, mixed $default = null): mixed
    {
        KeyValidator::assertValid($key);

        $raw = $this->store->read($key);
        $entry = $raw === null ? null : EntryCodec::decode($raw);

        return $entry === null ? $default : $entry['value'];
    }

    /** @throws CacheBackendUnavailableException When Redis cannot be reached. */
    #[\Override]
    public function set(string $key, mixed $value, int|DateInterval|null $ttl = null): bool
    {
        KeyValidator::assertValid($key);

        $now = $this->clock->now()->getTimestamp();
        $expires = Expiry::at($ttl, $this->defaultTtl, $now);
        $payload = EntryCodec::encode(['value' => $value, 'expires' => null, 'delta' => 0.0]);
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

        $result = [];
        $payloads = $this->store->readMany($validated);
        foreach ($validated as $i => $key) {
            $raw = $payloads[$i] ?? null;
            $entry = $raw === null ? null : EntryCodec::decode($raw);
            $result[$key] = $entry === null ? $default : $entry['value'];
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

        $read = $this->store->readWithTtl($key);
        $entry = $read === null ? null : EntryCodec::decode($read['payload']);
        if ($read !== null && $entry !== null) {
            // The remaining TTL, measured by Redis, placed on this host's own clock: skew-free.
            $expiresAt = $read['ttlMs'] === null ? INF : microtime(true) + ($read['ttlMs'] / 1000);
            if (!$this->xfetchShouldRecompute($expiresAt, $entry['delta'], $beta)) {
                return $entry['value'];
            }
        }

        $start = microtime(true);
        $value = $callback();
        $duration = microtime(true) - $start;

        $payload = EntryCodec::encode(['value' => $value, 'expires' => null, 'delta' => $duration]);
        if ($payload === null) {
            $this->store->remove([$key]);
        } else {
            $now = $this->clock->now()->getTimestamp();
            $this->store->write($key, $payload, $now + $ttl, $now);
        }

        return $value;
    }
}
