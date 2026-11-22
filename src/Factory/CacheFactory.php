<?php

declare(strict_types=1);

namespace Waffle\Commons\Cache\Factory;

use InvalidArgumentException;
use Predis\Client as PredisClient;
use Predis\Connection\Parameters;
use Waffle\Commons\Cache\Adapter\ArrayCache;
use Waffle\Commons\Cache\Adapter\FileCache;
use Waffle\Commons\Cache\Adapter\RedisCache;
use Waffle\Commons\Cache\Exception\CacheBackendUnavailableException;
use Waffle\Commons\Contracts\Cache\CacheInterface;
use Waffle\Commons\Contracts\Cache\Constant;
use Waffle\Commons\Contracts\Data\Connection\ConnectionTrackerInterface;

/**
 * Builds a concrete PSR-16 cache adapter from a backend identifier and a flat options array.
 *
 * Kept parameter-driven (no `ConfigInterface` dependency) so the `cache` component remains
 * agnostic to how the host application stores configuration. The framework's
 * AppKernelFactory reads the YAML config and forwards an `array<string, scalar|array|null>`.
 *
 * Adapter selection follows {@see Constant::BACKEND_ARRAY}, {@see Constant::BACKEND_FILE},
 * and {@see Constant::BACKEND_REDIS}. Any other identifier yields an
 * `InvalidArgumentException` listing the supported names.
 */
final readonly class CacheFactory
{
    /**
     * RFC-023 §3.2: on its own, Predis waits 5 s to connect and PHP's
     * `default_socket_timeout` (60 s) to read, so the cache's `/readyz` check could
     * outlast the readiness probe. Both default to 1 s here; a DSN that sets its own
     * (`?timeout=…&read_write_timeout=…`) keeps them.
     */
    public const float REDIS_TIMEOUT = 1.0;

    /**
     * @param ?ConnectionTrackerInterface $tracker DIAG-03 tracer forwarded to the Redis
     *        adapter so its worker-resident connection is surfaced (dev only; null = off).
     */
    public function __construct(
        private ?ConnectionTrackerInterface $tracker = null,
    ) {}

    /**
     * `$options` is a `#[\SensitiveParameter]`: the Redis DSN routinely carries a password, so no
     * stack trace shows the argument.
     *
     * @param array<string, scalar|array|null> $options Adapter-specific configuration.
     *   - array  : `default_ttl?: int`
     *   - file   : `directory: string` (required), `default_ttl?: int`
     *   - redis  : `dsn?: string` (defaults to redis://localhost:6379; connect and
     *              read/write time out after 1 s unless the DSN sets them),
     *              `prefix?: string`, `default_ttl?: int`
     *
     * @throws CacheBackendUnavailableException When a backend cannot be instantiated
     *                                          (e.g. missing required option, unreachable storage).
     * @throws InvalidArgumentException         When `$adapter` is not a supported identifier.
     */
    public function create(string $adapter, #[\SensitiveParameter] array $options = []): CacheInterface
    {
        return match ($adapter) {
            Constant::BACKEND_ARRAY => new ArrayCache(defaultTtl: $this->intOrNull($options, 'default_ttl')),
            Constant::BACKEND_FILE => $this->createFile($options),
            Constant::BACKEND_REDIS => $this->createRedis($options),
            default => throw new InvalidArgumentException(sprintf(
                'Unknown cache adapter "%s". Supported: "%s", "%s", "%s".',
                $adapter,
                Constant::BACKEND_ARRAY,
                Constant::BACKEND_FILE,
                Constant::BACKEND_REDIS,
            )),
        };
    }

    /** @param array<string, scalar|array|null> $options */
    private function createFile(array $options): FileCache
    {
        $directory = $options['directory'] ?? null;
        if (!is_string($directory) || $directory === '') {
            throw new CacheBackendUnavailableException(
                backend: Constant::BACKEND_FILE,
                message: 'File cache adapter requires a non-empty "directory" option.',
            );
        }

        return new FileCache(baseDir: $directory, defaultTtl: $this->intOrNull($options, 'default_ttl'));
    }

    /** @param array<string, scalar|array|null> $options */
    private function createRedis(#[\SensitiveParameter] array $options): RedisCache
    {
        $dsn = $options['dsn'] ?? null;
        $parameters = (is_string($dsn) && $dsn !== '' ? self::parseDsn($dsn) : [])
        + [
            'timeout' => self::REDIS_TIMEOUT,
            'read_write_timeout' => self::REDIS_TIMEOUT,
        ];
        $prefixOption = $options['prefix'] ?? null;
        $prefix = is_string($prefixOption) && $prefixOption !== '' ? $prefixOption : 'waffle:cache:';

        return new RedisCache(
            client: new PredisClient($parameters),
            prefix: $prefix,
            defaultTtl: $this->intOrNull($options, 'default_ttl'),
            tracker: $this->tracker,
        );
    }

    /**
     * Predis's own refusal quotes the URI, password included, so it is replaced, not chained:
     * the message names no part of the DSN and the trace starts here, where the DSN is a
     * sensitive argument.
     *
     * @return array<string, scalar|null|array<array-key, scalar|null>> the connection parameters, with their nested
     *         options (TLS: `ssl[cafile]`) one level deep, as Predis parsed them.
     * @throws InvalidArgumentException When Predis cannot parse the DSN.
     */
    private static function parseDsn(#[\SensitiveParameter] string $dsn): array
    {
        try {
            $parsed = Parameters::parse($dsn);
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException(
                'Invalid Redis DSN for the cache: Predis cannot parse it (the DSN is not shown, it may carry a password).',
            );
        }
        $parameters = [];
        foreach (is_array($parsed) ? $parsed : [] as $name => $value) {
            if (!is_string($name)) {
                continue;
            }
            if (is_scalar($value) || $value === null) {
                $parameters[$name] = $value;
            } elseif (is_array($value)) {
                $options = [];
                foreach ($value as $key => $option) {
                    if (is_scalar($option) || $option === null) {
                        $options[$key] = $option;
                    }
                }
                $parameters[$name] = $options;
            }
        }

        return $parameters;
    }

    /** @param array<string, scalar|array|null> $options */
    private function intOrNull(array $options, string $key): ?int
    {
        $value = $options[$key] ?? null;
        return is_int($value) ? $value : null;
    }
}
