<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Cache\Adapter;

use DateInterval;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Predis\Client as PredisClient;
use Predis\Response\ServerException;
use Waffle\Commons\Cache\Adapter\ArrayCache;
use Waffle\Commons\Cache\Adapter\FileCache;
use Waffle\Commons\Cache\Adapter\RedisCache;
use Waffle\Commons\Cache\Exception\InvalidCacheKeyException;
use Waffle\Commons\Cache\Internal\EntryCodec;
use Waffle\Commons\Cache\Internal\Expiry;
use Waffle\Commons\Cache\Internal\FileEntryStore;
use Waffle\Commons\Cache\Internal\KeyValuePairs;
use Waffle\Commons\Cache\Internal\RedisEntryStore;
use Waffle\Commons\Cache\Pool\CacheItem;
use Waffle\Commons\Cache\Pool\CachePool;
use Waffle\Commons\Contracts\Cache\CacheInterface;
use Waffle\Commons\Contracts\Cache\StampedeProtectionInterface;
use WaffleTests\Commons\Cache\AbstractTestCase;

/**
 * The three adapters answer the same PSR-16 call the same way.
 *
 * RedisCache runs against an in-memory Redis that keeps Redis's own rules: a key
 * written with SETEX expires on the server clock, and SETEX refuses a TTL that is
 * not positive ("ERR invalid expire time"), as the real server does.
 */
#[CoversClass(ArrayCache::class)]
#[CoversClass(EntryCodec::class)]
#[CoversClass(Expiry::class)]
#[CoversClass(KeyValuePairs::class)]
#[CoversClass(FileEntryStore::class)]
#[CoversClass(RedisEntryStore::class)]
#[CoversClass(FileCache::class)]
#[CoversClass(RedisCache::class)]
final class AdapterParityTest extends AbstractTestCase
{
    /** @var list<string> */
    private array $dirs = [];

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->dirs as $dir) {
            self::removeTree($dir);
        }
        $this->dirs = [];
        parent::tearDown();
    }

    /** @return iterable<string, array{string}> */
    public static function adapters(): iterable
    {
        yield 'array' => ['array'];
        yield 'file' => ['file'];
        yield 'redis' => ['redis'];
    }

    /** @return iterable<string, array{string}> */
    public static function stampedeAdapters(): iterable
    {
        yield 'file' => ['file'];
        yield 'redis' => ['redis'];
    }

    /** @return iterable<string, array{string, int|DateInterval}> */
    public static function expiredTtls(): iterable
    {
        $past = DateInterval::createFromDateString('-60 seconds');
        foreach (['array', 'file', 'redis'] as $adapter) {
            yield $adapter . ' / zero' => [$adapter, 0];
            yield $adapter . ' / negative' => [$adapter, -5];
            yield $adapter . ' / past interval' => [$adapter, $past];
        }
    }

    #[DataProvider('expiredTtls')]
    public function testANonPositiveTtlDeletesTheEntry(string $adapter, int|DateInterval $ttl): void
    {
        $cache = $this->cache($adapter);
        $cache->set('k', 'old');

        static::assertTrue($cache->set('k', 'new', $ttl));
        static::assertFalse($cache->has('k'));
        static::assertSame('gone', $cache->get('k', 'gone'));
    }

    #[DataProvider('expiredTtls')]
    public function testANonPositiveTtlInSetMultipleDeletesTheEntries(string $adapter, int|DateInterval $ttl): void
    {
        $cache = $this->cache($adapter);
        $cache->set('a', 'old');

        static::assertTrue($cache->setMultiple(['a' => 'new', 'b' => 'new'], $ttl));
        static::assertFalse($cache->has('a'));
        static::assertFalse($cache->has('b'));
    }

    #[DataProvider('adapters')]
    public function testAZeroDefaultTtlDeletesTheEntry(string $adapter): void
    {
        $cache = $this->cache($adapter, defaultTtl: 0);

        static::assertTrue($cache->set('k', 'v'));
        static::assertFalse($cache->has('k'));
    }

    #[DataProvider('adapters')]
    public function testAPositiveTtlKeepsTheEntry(string $adapter): void
    {
        $cache = $this->cache($adapter);

        static::assertTrue($cache->set('k', 'v', 60));
        static::assertTrue($cache->has('k'));
        static::assertSame('v', $cache->get('k'));
    }

    /** @return iterable<string, array{string, array<array-key, string>}> */
    public static function invalidBatches(): iterable
    {
        foreach (['array', 'file', 'redis'] as $adapter) {
            yield $adapter . ' / reserved character' => [$adapter, ['ok' => 'v', 'bad:key' => 'v']];
            yield $adapter . ' / too long' => [$adapter, ['ok' => 'v', str_repeat('x', 65) => 'v']];
            yield $adapter . ' / not a string' => [$adapter, ['ok' => 'v', 42 => 'v']];
        }
    }

    /** @param array<array-key, string> $values */
    #[DataProvider('invalidBatches')]
    public function testSetMultipleRejectsAnInvalidKeyBeforeWritingAny(string $adapter, array $values): void
    {
        $cache = $this->cache($adapter);

        $thrown = null;
        try {
            $cache->setMultiple($values);
        } catch (InvalidCacheKeyException $e) {
            $thrown = $e;
        }

        static::assertInstanceOf(InvalidCacheKeyException::class, $thrown);
        static::assertFalse($cache->has('ok'));
    }

    #[DataProvider('adapters')]
    public function testAnObjectComesBackAsTheSameArrayEverywhere(string $adapter): void
    {
        $cache = $this->cache($adapter);
        $object = new \stdClass();
        $object->a = 1;

        static::assertTrue($cache->set('k', $object));
        static::assertSame(['a' => 1], $cache->get('k'));
    }

    #[DataProvider('adapters')]
    public function testAFloatKeepsItsType(string $adapter): void
    {
        $cache = $this->cache($adapter);

        $cache->set('k', 1.0);
        static::assertSame(1.0, $cache->get('k'));
    }

    #[DataProvider('adapters')]
    public function testAValueThatCannotBeEncodedIsRefusedEverywhere(string $adapter): void
    {
        $cache = $this->cache($adapter);

        static::assertFalse($cache->set('k', NAN));
        static::assertFalse($cache->has('k'));
    }

    #[DataProvider('adapters')]
    public function testHasSeesEveryStoredString(string $adapter): void
    {
        $cache = $this->cache($adapter);

        $cache->set('k', '__waffle_cache_miss__');
        static::assertTrue($cache->has('k'));
    }

    #[DataProvider('adapters')]
    public function testAPsr6ItemThatHasAlreadyExpiredIsNotKept(string $adapter): void
    {
        $pool = new CachePool($this->cache($adapter));
        $item = new CacheItem('k')->set('v')->expiresAt(new \DateTimeImmutable('-1 minute'));

        static::assertTrue($pool->save($item));
        static::assertFalse($pool->hasItem('k'));
    }

    #[DataProvider('stampedeAdapters')]
    public function testComputeWithANonPositiveTtlReturnsTheValueAndKeepsNothing(string $adapter): void
    {
        $cache = $this->cache($adapter);
        static::assertInstanceOf(StampedeProtectionInterface::class, $cache);

        static::assertSame('v', $cache->compute('k', static fn(): string => 'v', ttl: 0));
        static::assertFalse($cache->has('k'));
    }

    #[DataProvider('stampedeAdapters')]
    public function testComputeReusesAnEntryWrittenWithoutExpiry(string $adapter): void
    {
        $cache = $this->cache($adapter);
        static::assertInstanceOf(StampedeProtectionInterface::class, $cache);
        $cache->set('k', 'cached');

        static::assertSame('cached', $cache->compute('k', static fn(): string => 'fresh', ttl: 60, beta: 0.0));
    }

    private function cache(string $adapter, ?int $defaultTtl = null): CacheInterface
    {
        return match ($adapter) {
            'array' => new ArrayCache(defaultTtl: $defaultTtl),
            'file' => new FileCache($this->directory(), defaultTtl: $defaultTtl),
            default => new RedisCache(self::inMemoryRedis(), defaultTtl: $defaultTtl),
        };
    }

    private function directory(): string
    {
        $dir = sys_get_temp_dir() . '/waffle_cache_parity_' . bin2hex(random_bytes(6));
        $this->dirs[] = $dir;

        return $dir;
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            if ($entry instanceof \SplFileInfo) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
        }
        rmdir($dir);
    }

    /** An in-memory Redis: values with an optional expiry, SETEX refusing a TTL that is not positive. */
    private static function inMemoryRedis(): PredisClient
    {
        return new class extends PredisClient {
            /** @var array<string, array{0: string, 1: int|null}> */
            private array $data = [];

            public function __construct()
            {
                // Never open a connection.
            }

            #[\Override]
            public function __call($commandID, $arguments)
            {
                $this->fakeExpire();

                return match (strtolower($commandID)) {
                    'get' => $this->data[$this->fakeStr($arguments[0])][0] ?? null,
                    'mget' => array_map(
                        fn(string $k): ?string => $this->data[$k][0] ?? null,
                        $this->fakeList($arguments[0]),
                    ),
                    'set' => $this->fakeWrite($this->fakeStr($arguments[0]), $this->fakeStr($arguments[1]), null),
                    'setex' => $this->fakeSetex($arguments[0], $arguments[1], $arguments[2]),
                    'exists' => array_key_exists($this->fakeStr($arguments[0]), $this->data) ? 1 : 0,
                    'ttl' => $this->fakeTtl($this->fakeStr($arguments[0])),
                    // RedisEntryStore's one script: GET then PTTL, an empty reply on a miss.
                    'eval' => $this->fakeReadWithTtl($this->fakeStr($arguments[2])),
                    'del' => $this->fakeDel($this->fakeList($arguments[0])),
                    'scan' => [0, array_values(array_filter(array_keys($this->data), fn(string $k): bool => fnmatch(
                        $this->fakeStr($arguments[1]['MATCH'] ?? '*'),
                        $k,
                    )))],
                    default => throw new ServerException('ERR unknown command ' . $commandID),
                };
            }

            private function fakeSetex(string $key, int $seconds, string $value): string
            {
                if ($seconds <= 0) {
                    throw new ServerException("ERR invalid expire time in 'setex' command");
                }

                return $this->fakeWrite($key, $value, time() + $seconds);
            }

            private function fakeWrite(string $key, string $value, ?int $expiresAt): string
            {
                $this->data[$key] = [$value, $expiresAt];

                return 'OK';
            }

            private function fakeTtl(string $key): int
            {
                if (!array_key_exists($key, $this->data)) {
                    return -2;
                }
                $expiresAt = $this->data[$key][1];

                return $expiresAt === null ? -1 : $expiresAt - time();
            }

            /** @return list<string|int> */
            private function fakeReadWithTtl(string $key): array
            {
                if (!array_key_exists($key, $this->data)) {
                    return [];
                }
                $ttl = $this->fakeTtl($key);

                return [$this->data[$key][0], $ttl < 0 ? $ttl : $ttl * 1000];
            }

            /** @param list<string> $keys */
            private function fakeDel(array $keys): int
            {
                $removed = 0;
                foreach ($keys as $key) {
                    if (array_key_exists($key, $this->data)) {
                        unset($this->data[$key]);
                        $removed++;
                    }
                }

                return $removed;
            }

            private function fakeExpire(): void
            {
                foreach ($this->data as $key => [, $expiresAt]) {
                    if ($expiresAt !== null && $expiresAt <= time()) {
                        unset($this->data[$key]);
                    }
                }
            }

            private function fakeStr(string|int|float|null $value): string
            {
                return (string) $value;
            }

            /**
             * @param string|list<string> $value
             * @return list<string>
             */
            private function fakeList(string|array $value): array
            {
                return is_array($value) ? $value : [$value];
            }
        };
    }
}
