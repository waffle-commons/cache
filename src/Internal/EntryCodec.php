<?php

declare(strict_types=1);

namespace Waffle\Commons\Cache\Internal;

/**
 * The one JSON codec every adapter stores its entries with.
 *
 * JSON, never `unserialize()`: no PHP object is ever rebuilt from cache data (OWASP A08). The
 * value contract follows: what comes back is what `json_decode(..., associative: true)` gives,
 * so an object (`stdClass`, a `JsonSerializable`, a DTO's public properties) comes back as an
 * associative array, from every adapter alike. A value JSON cannot encode (`NAN`, `INF`, a
 * resource, invalid UTF-8) is refused: the adapter's `set()` returns false and stores nothing.
 *
 * @internal Not part of the public API; it may change without notice.
 */
final class EntryCodec
{
    private const int FLAGS = JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION;

    /**
     * @template V
     * @param array{value: V, expires: int|null, delta: float} $entry
     * @return string|null The payload, or null when the value cannot be encoded.
     */
    public static function encode(array $entry): ?string
    {
        try {
            $payload = json_encode($entry, self::FLAGS);
        } catch (\JsonException) {
            return null;
        }

        return is_string($payload) ? $payload : null;
    }

    /**
     * Fail-secure: a payload that is not an entry this codec wrote reads as a miss (null).
     *
     * @return array{value: scalar|array|null, expires: int|null, delta: float}|null
     */
    public static function decode(string $payload): ?array
    {
        try {
            $decoded = json_decode($payload, associative: true, flags: self::FLAGS);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($decoded) || !array_key_exists('value', $decoded)) {
            return null;
        }

        $value = $decoded['value'];
        $expires = $decoded['expires'] ?? null;
        $delta = $decoded['delta'] ?? null;

        return [
            'value' => is_scalar($value) || is_array($value) ? $value : null,
            'expires' => is_int($expires) ? $expires : null,
            'delta' => is_int($delta) || is_float($delta) ? (float) $delta : 0.0,
        ];
    }
}
