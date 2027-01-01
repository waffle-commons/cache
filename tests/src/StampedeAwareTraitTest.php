<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Cache;

use PHPUnit\Framework\Attributes\CoversTrait;
use Waffle\Commons\Cache\Trait\StampedeAwareTrait;

/**
 * The compute callback guard both stampede-protected adapters run before they touch an entry: a callback
 * result outside the cache's values (StampedeProtectionInterface's T) is refused, so it can never be stored
 * and come back later as the array JSON would turn it into.
 */
#[CoversTrait(StampedeAwareTrait::class)]
final class StampedeAwareTraitTest extends AbstractTestCase
{
    public function testACacheValueComesBackWithItsComputeTime(): void
    {
        $result = self::probe()->run('k', static fn(): array => ['a' => 1]);

        static::assertSame(['a' => 1], $result['value']);
        static::assertGreaterThanOrEqual(0.0, $result['delta']);
    }

    public function testNullIsACacheValue(): void
    {
        static::assertNull(self::probe()->run('k', static fn(): null => null)['value']);
    }

    public function testAnObjectIsRefused(): void
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('The compute() callback for "k" returned stdClass');

        self::probe()->run('k', static fn(): object => new \stdClass());
    }

    private static function probe(): StampedeProbe
    {
        return new StampedeProbe();
    }
}

/** Exposes the trait's private guard to the test. */
final class StampedeProbe
{
    use StampedeAwareTrait;

    /** @return array{value: string|int|float|bool|array|null, delta: float} */
    public function run(string $key, callable $callback): array
    {
        return $this->runComputeCallback($key, $callback);
    }
}
