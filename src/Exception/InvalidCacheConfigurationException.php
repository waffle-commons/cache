<?php

declare(strict_types=1);

namespace Waffle\Commons\Cache\Exception;

use InvalidArgumentException;
use Waffle\Commons\Contracts\Cache\Constant;
use Waffle\Commons\Contracts\Cache\Exception\CacheExceptionInterface;

/**
 * The cache cannot be built as configured. It extends `InvalidArgumentException`, the type `CacheFactory` threw
 * before 0.1.0-beta8, so an existing catch keeps working.
 */
final class InvalidCacheConfigurationException extends InvalidArgumentException implements CacheExceptionInterface
{
    public static function unknownAdapter(string $adapter): self
    {
        return new self(sprintf(
            'Unknown cache adapter "%s". Supported: "%s", "%s", "%s".',
            $adapter,
            Constant::BACKEND_ARRAY,
            Constant::BACKEND_FILE,
            Constant::BACKEND_REDIS,
        ));
    }

    /** The message names no part of the DSN, which may carry a password. */
    public static function unreadableDsn(): self
    {
        return new self(
            'Invalid Redis DSN for the cache: Predis cannot parse it (the DSN is not shown, it may carry a password).',
        );
    }
}
