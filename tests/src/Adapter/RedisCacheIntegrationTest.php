<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Cache\Adapter;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use Predis\Client as PredisClient;
use Predis\Connection\ConnectionException;
use Psr\Clock\ClockInterface;
use Waffle\Commons\Cache\Adapter\RedisCache;
use Waffle\Commons\Cache\Internal\EntryCodec;
use Waffle\Commons\Cache\Internal\Expiry;
use Waffle\Commons\Cache\Internal\KeyValuePairs;
use Waffle\Commons\Cache\Internal\RedisEntryStore;
use WaffleTests\Commons\Cache\AbstractTestCase;

/**
 * RedisCache against a real Redis (`WAFFLE_TEST_REDIS_HOST`, the dev stack's
 * `waffle-redis` by default). Each test works under its own key prefix and removes
 * its keys; without a reachable Redis the tests are skipped.
 *
 * The point of these tests is that Redis's own TTL is the only expiry a Redis entry
 * has: `get()`, `has()` and `compute()` must agree with it, whoever set it and
 * whatever the reader's clock says.
 */
#[CoversClass(RedisCache::class)]
#[CoversClass(EntryCodec::class)]
#[CoversClass(Expiry::class)]
#[CoversClass(KeyValuePairs::class)]
#[CoversClass(RedisEntryStore::class)]
final class RedisCacheIntegrationTest extends AbstractTestCase
{
    private string $prefix = '';

    private ?PredisClient $client = null;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->prefix = 'waffle:test:cache:' . bin2hex(random_bytes(6)) . ':';
        $host = getenv('WAFFLE_TEST_REDIS_HOST');
        $client = new PredisClient([
            'host' => is_string($host) && $host !== '' ? $host : 'waffle-redis',
            'port' => 6379,
            'timeout' => 1.5,
        ]);

        try {
            $client->connect();
        } catch (ConnectionException) {
            self::markTestSkipped('No reachable Redis instance for the integration test.');
        }
        $this->client = $client;
    }

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->client !== null) {
            $keys = array_values(array_filter($this->client->keys($this->prefix . '*'), is_string(...)));
            if ($keys !== []) {
                $this->client->del($keys);
            }
            $this->client->disconnect();
        }

        parent::tearDown();
    }

    public function testAnExpiryExtendedByAnotherWriterKeepsTheEntryReadable(): void
    {
        $cache = $this->cache();
        $cache->set('k', 'v', 1);
        // Another writer extends the key's life past the TTL the entry was written with.
        $this->redis()->expire($this->prefix . 'k', 60);
        usleep(1_100_000);

        static::assertTrue($cache->has('k'));
        static::assertSame('v', $cache->get('k', 'fb'));
        static::assertSame(['k' => 'v'], $this->multiple($cache, ['k']));
        static::assertSame('v', $cache->compute('k', static fn(): string => 'recomputed', 60, beta: 0.0));
    }

    public function testAnExpiryShortenedByAnotherWriterIsHonoured(): void
    {
        $cache = $this->cache();
        $cache->set('k', 'v', 60);
        $this->redis()->pexpire($this->prefix . 'k', 1);
        usleep(20_000);

        static::assertFalse($cache->has('k'));
        static::assertSame('fb', $cache->get('k', 'fb'));
        static::assertSame('recomputed', $cache->compute('k', static fn(): string => 'recomputed', 60, beta: 0.0));
    }

    /** A writer whose clock lags the reader's wrote an expiry already past for the reader. */
    public function testAReaderWhoseClockRunsAheadOfTheWritersStillHits(): void
    {
        $payload = json_encode(['value' => 'v', 'expires' => time() - 30, 'delta' => 0.0], JSON_THROW_ON_ERROR);
        $this->redis()->setex($this->prefix . 'k', 60, $payload);
        $cache = $this->cache();

        static::assertTrue($cache->has('k'));
        static::assertSame('v', $cache->get('k', 'fb'));
        static::assertSame(['k' => 'v'], $this->multiple($cache, ['k']));
        static::assertSame('v', $cache->compute('k', static fn(): string => 'recomputed', 60, beta: 0.0));
    }

    public function testAReaderWithASkewedClockAgreesWithRedis(): void
    {
        $this->cache()->set('k', 'v', 60);
        $ahead = $this->cache(new FixedClock(new DateTimeImmutable('+30 seconds')));
        $behind = $this->cache(new FixedClock(new DateTimeImmutable('-30 seconds')));

        foreach ([$ahead, $behind] as $reader) {
            static::assertTrue($reader->has('k'));
            static::assertSame('v', $reader->get('k', 'fb'));
            static::assertSame('v', $reader->compute('k', static fn(): string => 'recomputed', 60, beta: 0.0));
        }

        // A skewed writer still gives the key the TTL it asked for.
        $ahead->set('ahead', 'a', 60);
        $ttl = $this->redis()->ttl($this->prefix . 'ahead');
        static::assertGreaterThanOrEqual(59, $ttl);
        static::assertLessThanOrEqual(60, $ttl);
    }

    /** Near the end of a TTL, a get() never misses while the key still exists. */
    public function testGetAndHasAgreeUpToTheTtlBoundary(): void
    {
        $cache = $this->cache();
        $cache->set('k', 'v', 1);
        $deadline = microtime(true) + 1.5;
        $samples = 0;
        $disagreements = 0;
        while (microtime(true) < $deadline) {
            // get() first: a key that has() still finds afterwards existed when get() ran.
            $value = $cache->get('k', 'fb');
            $exists = $cache->has('k');
            $samples++;
            if ($value === 'fb' && $exists) {
                $disagreements++;
            }
            if (!$exists) {
                break;
            }
            usleep(5_000);
        }

        static::assertGreaterThan(10, $samples);
        static::assertSame(
            0,
            $disagreements,
            "{$disagreements} of {$samples} samples missed on get() while has() hit.",
        );
        static::assertFalse($cache->has('k'));
    }

    public function testComputeRecomputesEarlyFromTheRemainingTtl(): void
    {
        // A recorded cost far above the 5 s left: XFetch recomputes now (P(keep) ~ e^-200).
        $payload = json_encode(['value' => 'old', 'expires' => null, 'delta' => 1000.0], JSON_THROW_ON_ERROR);
        $this->redis()->setex($this->prefix . 'k', 5, $payload);

        static::assertSame('new', $this->cache()->compute('k', static fn(): string => 'new', 60));
        static::assertSame('new', $this->cache()->get('k'));
    }

    public function testACorruptPayloadReadsAsAMissAndIsRecomputed(): void
    {
        $this->redis()->setex($this->prefix . 'k', 60, 'not-a-json-entry');
        $cache = $this->cache();

        static::assertSame('fb', $cache->get('k', 'fb'));
        static::assertSame('new', $cache->compute('k', static fn(): string => 'new', 60, beta: 0.0));
        static::assertSame('new', $cache->get('k'));
    }

    public function testComputeKeepsAnEntryWithoutExpiry(): void
    {
        $payload = json_encode(['value' => 'kept', 'expires' => null, 'delta' => 1000.0], JSON_THROW_ON_ERROR);
        $this->redis()->set($this->prefix . 'k', $payload);

        static::assertSame('kept', $this->cache()->compute('k', static fn(): string => 'new', 60));
    }

    public function testComputeStoresWithTheRequestedTtlAndDeletesOnANonPositiveOne(): void
    {
        $cache = $this->cache();
        static::assertSame('v', $cache->compute('k', static fn(): string => 'v', 60));
        $pttl = $this->redis()->pttl($this->prefix . 'k');
        static::assertGreaterThan(59_000, $pttl);
        static::assertLessThanOrEqual(60_000, $pttl);

        static::assertSame('w', $cache->compute('gone', static fn(): string => 'w', 0));
        static::assertSame(0, $this->redis()->exists($this->prefix . 'gone'));
        $cache->set('k', 'v', 0);
        static::assertSame(0, $this->redis()->exists($this->prefix . 'k'));
    }

    private function cache(?ClockInterface $clock = null): RedisCache
    {
        return new RedisCache($this->redis(), $this->prefix, clock: $clock);
    }

    private function redis(): PredisClient
    {
        $client = $this->client;
        static::assertNotNull($client);

        return $client;
    }

    /**
     * @param list<string> $keys
     * @return array<array-key, scalar|array|null>
     */
    private function multiple(RedisCache $cache, array $keys): array
    {
        $result = [];
        foreach ($cache->getMultiple($keys, 'fb') as $key => $value) {
            $result[$key] = is_scalar($value) || is_array($value) ? $value : null;
        }

        return $result;
    }
}

/** A clock frozen at a given instant, to stand for a host whose clock drifts. */
final readonly class FixedClock implements ClockInterface
{
    public function __construct(
        private DateTimeImmutable $now,
    ) {}

    #[\Override]
    public function now(): DateTimeImmutable
    {
        return $this->now;
    }
}
