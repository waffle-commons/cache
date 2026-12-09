<?php

declare(strict_types=1);

namespace Waffle\Commons\Cache\Internal;

use IgorPhp\IgorBundle\Attribute\WorkerSafe;
use Predis\Client as PredisClient;
use Predis\PredisException;
use Waffle\Commons\Cache\Exception\CacheBackendUnavailableException;
use Waffle\Commons\Contracts\Cache\Constant;
use Waffle\Commons\Contracts\Data\Connection\ConnectionKind;
use Waffle\Commons\Contracts\Data\Connection\ConnectionTrackerInterface;

/**
 * RedisCache's storage: prefixed keys on one shared Predis client.
 *
 * Every command runs through {@see self::run()}, which turns a Predis failure into a
 * {@see CacheBackendUnavailableException} and, when a DIAG-03 tracker is wired, pairs the
 * connection's open with its close the way the data pools pair a lease with its release: the
 * shared client is in use only while a command runs, so it is never still open at request end.
 *
 * @internal Not part of the public API; it may change without notice.
 */
final readonly class RedisEntryStore
{
    /**
     * GET and PTTL in one atomic round trip. A missing key returns an empty list (a Lua nil
     * ends the reply), so a payload never comes back without the TTL it had at that instant.
     */
    private const string READ_WITH_TTL = <<<'LUA'
        local payload = redis.call('GET', KEYS[1])
        if not payload then
            return {}
        end
        return {payload, redis.call('PTTL', KEYS[1])}
        LUA;

    public function __construct(
        #[WorkerSafe(
            reason: 'shared Redis connection: set()/setex() write through it to the backend; the property is readonly',
        )]
        private PredisClient $client,
        private string $prefix,
        private ?ConnectionTrackerInterface $tracker = null,
    ) {}

    public function read(string $key): ?string
    {
        $raw = $this->run(fn() => $this->client->get($this->prefix . $key));

        return is_string($raw) ? $raw : null;
    }

    /**
     * The payload and the milliseconds Redis still gives it (null = the key has no expiry),
     * or null on a miss. Redis's TTL is the entry's only expiry, so no host clock is read.
     *
     * @return array{payload: string, ttlMs: int|null}|null
     */
    public function readWithTtl(string $key): ?array
    {
        $reply = $this->run(fn() => $this->client->eval(self::READ_WITH_TTL, 1, $this->prefix . $key));
        if (!is_array($reply)) {
            return null;
        }
        $payload = $reply[0] ?? null;
        $ttlMs = $reply[1] ?? null;
        if (!is_string($payload) || !is_int($ttlMs) || $ttlMs === -2) {
            return null;
        }

        return ['payload' => $payload, 'ttlMs' => $ttlMs < 0 ? null : $ttlMs];
    }

    /**
     * @param list<string> $keys
     * @return list<string|null> one payload (or null) per key, in order.
     */
    public function readMany(array $keys): array
    {
        $values = $this->run(fn() => $this->client->mget($this->prefixed($keys)));
        $result = [];
        foreach (array_keys($keys) as $i) {
            $raw = is_array($values) ? $values[$i] ?? null : null;
            $result[] = is_string($raw) ? $raw : null;
        }

        return $result;
    }

    /**
     * Stores `$payload` until `$expiresAt` (null = no expiry). An expiry already past deletes
     * the key instead: Redis's SETEX refuses a TTL that is not positive, and PSR-16 says such a
     * TTL removes the item.
     */
    #[WorkerSafe(
        reason: 'writes the entry through the shared Redis connection to the backend; no worker memory is mutated',
    )]
    public function write(string $key, string $payload, ?int $expiresAt, int $now): void
    {
        if (Expiry::isPast($expiresAt, $now)) {
            $this->remove([$key]);

            return;
        }
        $this->run(fn() => $expiresAt === null
            ? $this->client->set($this->prefix . $key, $payload)
            : $this->client->setex($this->prefix . $key, $expiresAt - $now, $payload));
    }

    /** @param list<string> $keys */
    public function remove(array $keys): void
    {
        if ($keys === []) {
            return;
        }
        $this->run(fn() => $this->client->del($this->prefixed($keys)));
    }

    public function exists(string $key): bool
    {
        $count = $this->run(fn() => $this->client->exists($this->prefix . $key));

        return is_int($count) && $count > 0;
    }

    /** Deletes every key under the prefix, SCAN by SCAN (never KEYS). */
    public function clear(): void
    {
        $this->run(function (): bool {
            $cursor = 0;
            do {
                /** @var array{0: string|int, 1: array<int, string>} $batch */
                $batch = $this->client->scan($cursor, ['MATCH' => $this->prefix . '*', 'COUNT' => 500]);
                $cursor = (int) $batch[0];
                if ($batch[1] !== []) {
                    $this->client->del($batch[1]);
                }
            } while ($cursor !== 0);

            return true;
        });
    }

    /**
     * @param list<string> $keys
     * @return list<string>
     */
    private function prefixed(array $keys): array
    {
        return array_map(fn(string $k): string => $this->prefix . $k, $keys);
    }

    /**
     * @template T
     * @param callable(): T $command
     * @return T
     * @throws CacheBackendUnavailableException When Predis fails.
     */
    private function run(callable $command)
    {
        $id = 'redis:' . spl_object_id($this->client);
        $this->tracker?->trackOpen($id, ConnectionKind::Redis);

        try {
            return $command();
        } catch (PredisException $e) {
            throw new CacheBackendUnavailableException(
                backend: Constant::BACKEND_REDIS,
                message: 'Redis backend unavailable: ' . $e->getMessage(),
                previous: $e,
            );
        } finally {
            $this->tracker?->trackClose($id);
        }
    }
}
