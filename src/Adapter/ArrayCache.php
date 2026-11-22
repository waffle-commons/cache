<?php

declare(strict_types=1);

namespace Waffle\Commons\Cache\Adapter;

use DateInterval;
use Waffle\Commons\Cache\Internal\EntryCodec;
use Waffle\Commons\Cache\Internal\Expiry;
use Waffle\Commons\Cache\Internal\KeyValuePairs;
use Waffle\Commons\Cache\KeyValidator;
use Waffle\Commons\Contracts\Cache\CacheInterface;
use Waffle\Commons\Contracts\Service\ResettableInterface;

/**
 * In-memory, worker-scoped PSR-16 cache (RFC-013 §3.1).
 *
 * Lifecycle: lives for one FrankenPHP worker iteration. Fast (an array lookup,
 * then the JSON decode every adapter does) but useless across requests/workers. Pair with a persistent
 * adapter (File/Redis) via a layered cache strategy if cross-worker visibility
 * is required.
 *
 * Entries go through the same JSON codec as FileCache and RedisCache, so a value
 * comes back from this adapter exactly as it would from the others: an object as
 * an associative array, a value JSON cannot encode refused (`set()` returns false).
 *
 * Not stampede-protected: single-worker memory has no concurrent contention.
 */
final class ArrayCache implements CacheInterface, ResettableInterface
{
    /**
     * @var array<string, array{payload: string, expires: int|null}>
     */
    private array $store = [];

    /**
     * @param int|null $defaultTtl Default TTL in seconds when callers omit one.
     *                             `null` means "never expires for this worker".
     */
    public function __construct(
        private readonly ?int $defaultTtl = null,
    ) {}

    #[\Override]
    public function get(string $key, mixed $default = null): mixed
    {
        if (!$this->has($key)) {
            return $default;
        }
        $entry = EntryCodec::decode($this->store[$key]['payload']);

        return $entry === null ? $default : $entry['value'];
    }

    #[\Override]
    public function set(string $key, mixed $value, int|DateInterval|null $ttl = null): bool
    {
        KeyValidator::assertValid($key);

        $now = time();
        $expires = Expiry::at($ttl, $this->defaultTtl, $now);
        if (Expiry::isPast($expires, $now)) {
            unset($this->store[$key]);
            return true;
        }
        $payload = EntryCodec::encode(['value' => $value, 'expires' => $expires, 'delta' => 0.0]);
        if ($payload === null) {
            return false;
        }
        $this->store[$key] = ['payload' => $payload, 'expires' => $expires];

        return true;
    }

    #[\Override]
    public function delete(string $key): bool
    {
        KeyValidator::assertValid($key);

        unset($this->store[$key]);
        return true;
    }

    #[\Override]
    public function clear(): bool
    {
        $this->store = [];
        return true;
    }

    /**
     * Clears the worker-scoped store between requests (RFC-013 §3.1), so cached
     * values from one request never leak into the next worker iteration.
     */
    #[\Override]
    public function reset(): void
    {
        $this->store = [];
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

    #[\Override]
    public function deleteMultiple(iterable $keys): bool
    {
        foreach (KeyValidator::assertValidAll($keys) as $key) {
            unset($this->store[$key]);
        }
        return true;
    }

    #[\Override]
    public function has(string $key): bool
    {
        KeyValidator::assertValid($key);

        if (!array_key_exists($key, $this->store)) {
            return false;
        }
        if (Expiry::isPast($this->store[$key]['expires'], time())) {
            unset($this->store[$key]);
            return false;
        }
        return true;
    }
}
