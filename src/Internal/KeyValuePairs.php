<?php

declare(strict_types=1);

namespace Waffle\Commons\Cache\Internal;

use Waffle\Commons\Cache\Exception\InvalidCacheKeyException;
use Waffle\Commons\Cache\KeyValidator;

/**
 * The `setMultiple()` key guard every adapter shares.
 *
 * Every key is checked (a string, then the PSR-16 rules of {@see KeyValidator::assertValid()})
 * before the adapter writes any value, so an invalid key leaves the cache as it was on every
 * backend.
 *
 * @internal Not part of the public API; it may change without notice.
 */
final class KeyValuePairs
{
    /**
     * @template V
     * @param iterable<V> $values
     * @return list<array{0: string, 1: V}>
     * @throws InvalidCacheKeyException When a key is not a string or breaks a PSR-16 rule.
     */
    public static function validated(iterable $values): array
    {
        $pairs = [];
        foreach ($values as $key => $value) {
            if (!is_string($key)) {
                throw new InvalidCacheKeyException(key: '', message: sprintf(
                    'Cache key must be a string, got %s.',
                    get_debug_type($key),
                ));
            }
            KeyValidator::assertValid($key);
            $pairs[] = [$key, $value];
        }

        return $pairs;
    }
}
