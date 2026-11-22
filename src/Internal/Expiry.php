<?php

declare(strict_types=1);

namespace Waffle\Commons\Cache\Internal;

use DateInterval;
use DateTimeImmutable;

/**
 * One reading of a PSR-16 TTL for every adapter.
 *
 * A TTL becomes an absolute Unix timestamp (`null` = never expires). PSR-16 says a TTL of zero
 * or less deletes the item: {@see self::isPast()} is how every adapter tells, so ArrayCache,
 * FileCache and RedisCache agree on what "expired" means.
 *
 * @internal Not part of the public API; it may change without notice.
 */
final class Expiry
{
    /** The absolute expiry of a TTL given now; the adapter's default applies when the caller gives none. */
    public static function at(int|DateInterval|null $ttl, ?int $defaultTtl, int $now): ?int
    {
        $ttl ??= $defaultTtl;
        if ($ttl === null) {
            return null;
        }
        if (is_int($ttl)) {
            return $now + $ttl;
        }

        return new DateTimeImmutable()
            ->setTimestamp($now)
            ->add($ttl)
            ->getTimestamp();
    }

    /** True when an entry that expires at `$expiresAt` is no longer valid at `$now`. */
    public static function isPast(?int $expiresAt, int $now): bool
    {
        return $expiresAt !== null && $expiresAt <= $now;
    }
}
