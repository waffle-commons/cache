# Changelog — waffle-commons/cache

All notable changes to this component are documented in this file.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and the project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).
Released in lockstep with the Waffle Commons umbrella tag.

## [Unreleased]

### Security
- S-W1-02 (MEDIUM, cache).
- S-B1-02 (MEDIUM, queue).
- S-B1-07 (LOW, queue).
- S-B1-08 (LOW, queue).
- S-A03-04 (LOW, cache).
- Second audit, S-A03-01 (MEDIUM, skeleton).

### Fixed
- M-kernel-13: `RedisCache` deletes the key on a TTL of zero or less, as PSR-16 requires and the other adapters already did (a negative int, a past `DateInterval`, an expired PSR-6 item, `compute(..., ttl: 0)`); it stored the entry with no expiry.
- M-kernel-15: `RedisCache::setMultiple()` validates each key as the other adapters do, and all three adapters check every key before they write any value.
- M-kernel-16: `ArrayCache::has()` no longer reads a stored `'__waffle_cache_miss__'` string as a miss.
- M-kernel-14: `FileCache::clear()` returns false when a file or directory could not be removed, an unreadable directory included (it threw `UnexpectedValueException`).
- M-kernel-13 follow-up: `RedisCache` follows Redis's own TTL only: `get()`, `getMultiple()` and `compute()` no longer compare the whole-second expiry stored in the entry with the host clock, so an `EXPIRE` from another writer is honoured and a reader whose clock runs ahead no longer misses an entry that `has()` finds. `compute()` reads the entry and its remaining TTL (`PTTL`) in one atomic script. A new optional `clock` constructor argument (PSR-20) turns a `DateInterval` TTL into seconds.
- M-kernel-17: with a DIAG-03 tracker wired, `RedisCache` closes the tracker's entry for the connection when each command returns (the socket itself stays open, shared), so the orphaned-connection listener no longer reports it at the end of every request.
- M-kernel-05: `CacheFactory::create()` marks its `$options` `#[\SensitiveParameter]`, so a stack trace's arguments never carry the Redis DSN and its password; a DSN Predis refuses raises an `InvalidArgumentException` whose message names no part of it (Predis's own, which quoted the URI and its password, is not chained). The DSN's nested options (TLS: `ssl[cafile]`, `ssl[verify_peer]`) still reach the client.

### Changed
- `CacheFactory` refuses an unknown adapter, and a Redis DSN that Predis cannot parse, with the new `Exception\InvalidCacheConfigurationException`. It extends `InvalidArgumentException`, which it threw before, and implements `CacheExceptionInterface`: an existing catch keeps working.
- **The 0.1.0-beta8 cache contract (FRZ-01).** `RedisCache::compute()` and `FileCache::compute()` return `string|int|float|bool|array|null`, as `StampedeProtectionInterface::compute()` now declares (D-043), and the class-level `@implements StampedeProtectionInterface<...>` is gone: the interface carries its template on `compute()`. A callback that returns anything else, such as an object, throws `TypeError` before the entry is touched, instead of being stored and coming back later as an array (M-kernel-03, cache's part). Through the contracts' markers, every cache exception is also a PSR-6 `Psr\Cache\CacheException`, and an invalid key also a PSR-6 `InvalidArgumentException`.
- M-kernel-27: the three adapters store values through one JSON codec. `ArrayCache` now returns an object as an associative array and refuses a value JSON cannot encode (`set()` returns false), as File and Redis did; a float keeps its type (`1.0` came back as `1` from File and Redis).
- M-http-17: `FileCache` keeps its filesystem warnings quiet through utils' `ErrorCapture` instead of its own scoped error handler, and a cache directory that cannot be created says why (`mkdir()`'s reason) in its `CacheBackendUnavailableException`.
- M-kernel-10: storage, codec, TTL and key-guard logic move into internal collaborators (`Waffle\Commons\Cache\Internal\*`, not public API); the adapters' public surface is unchanged. `RedisCache::compute()` reuses an entry stored without an expiry, as `FileCache` does.
- Depends on `waffle-commons/utils` (allowed by the perimeter): `FileCache` writes each entry through its `AtomicFile` (owner-only, locked, the mode set before the file appears).
- **Breaking:** requires `predis/predis` `^3.9.0` (was `^2.4`), the first release without the published advisories (GHSA-76pm-m236-89rf, a persistent connection reused with the unread replies of an interrupted request; GHSA-wq5p-q267-q2qv, string client options called as PHP functions; GHSA-694h-p8j6-pw4j, TLS settings not applied to discovered cluster and replication nodes; GHSA-wv76-v8xg-gx83, quadratic RESP3 set parsing). An application that pins `predis/predis` `^2` must move to `^3.9.0`. With `?persistent=1` in the DSN, which nothing here sets, a Redis ACL user needs the `ECHO` permission for its connections to be reused.
- **Breaking:** requires PHP `^8.5.14` (was `^8.5`), the security release of December 2026.
- CI: TruffleHog v3.100.1 (pinned with its `version:` input), igor-php 0.11.0 (pinned for every step of the igor job), Composer 2.11.2 and the Codecov CLI v11.3.2, each a fixed release.
- Development dependencies: PHPUnit 12.5.45, psalm 6.21.4, igor-php `^0.11.0` and mago `^1.61`. `phpunit.xml` drops `cacheResult`, the PHPUnit 12.5 default.
- `composer igor` runs `scripts/igor-pinned.sh`: igor-php 0.11.0, the release pinned there, kept in `vendor/` after its first download.
- `composer mago` runs `scripts/mago-pinned.sh`: Mago 1.61.0, the release pinned there, checked against its SHA-256 before it runs, kept in `vendor/` after its first download.
- `igor.json`: `Psr\` is back among the safe namespaces, which igor's own defaults include.
- No docblock spells `mixed` any more: the File and Redis adapters' `compute()` is typed for the values they store (`scalar|array|null`) and `CacheFactory::create()` documents its options as `array<string, scalar|array|null>`; the native `mixed` that PSR-6, PSR-16 and the stampede contract declare stays (M-kernel-03).
- `CacheFactory` is a `final readonly` class; its constructor and `create()` are unchanged (M-kernel-06).
- `RedisCache::compute()` reads through a Lua script (EVAL), so the Redis ACL must allow scripting for the cache's user; an entry another writer made permanent (PERSIST) is reused until it is deleted.

## [0.1.0-beta7] — 2026-11

**Theme: readiness probe (OPS-01).**

### Added
- `Health\CacheHealthCheck` (OPS-01, RFC-023 §3.3) — the `/readyz` probe for a cache backend: one `has()` on a fixed key, a single read round trip and never a write. A Redis-backed cache that cannot reach Redis is reported down with the reason, never thrown. Not critical by default; an application that cannot serve without its cache makes it critical or lists it in `waffle.health.required`.

### Changed
- **The Redis adapter gives up after 1 s (RFC-023 §3.2).** `CacheFactory` gave Predis the DSN as is, so it waited 5 s to connect and PHP's `default_socket_timeout` (60 s) to read: the cache's `/readyz` check could outlast the readiness probe, and a stalled Redis held a worker. Predis now connects and reads within `CacheFactory::REDIS_TIMEOUT` (1 s) unless the DSN sets its own `timeout` or `read_write_timeout`. Measured against an address that never answers: 1.01 s, where `?timeout=5` (the previous behaviour) takes 5.01 s.

## [0.1.0-beta6] — 2026-09

**Theme: documentation.**

### Documentation
- The README now links into the central Diátaxis documentation tree (DOC-02).

## [0.1.0-beta5] — 2026-07-08

**Theme: zero-suppression filesystem handling.**

### Changed
- `Adapter\FileCache` no longer uses the `@` error-suppression operator anywhere — all 8 suppressed filesystem call sites (`mkdir` ×2, `unlink` ×2, `rmdir`, `file_get_contents`, `file_put_contents`, `chmod`, `rename`) now route through two scoped private helpers: `attempt()` (runs a `callable(): bool` primitive) and `readFile()` (mirrors `file_get_contents()`'s `string|false` return). Each installs a transient `set_error_handler()` that neutralises the native warning and is always torn down via `finally`/`restore_error_handler()`; failure still surfaces through the return value, so directory-creation and write paths keep their fail-secure behaviour (POLICY-05 / zero-baseline).
- Enabled the `cyclomatic-complexity` Mago lint rule with a `threshold = 50` (was disabled), tightening the static-analysis perimeter for this component.

## [0.1.0-beta4] — 2026-06-13

**Theme: worker-mode diagnostics.**

### Added
- Optional dev-only `?ConnectionTrackerInterface` hook in `Adapter\RedisCache` + `Factory\CacheFactory` — reports the Redis client (`ConnectionKind::Redis`) to the orphaned-connection tracer; `null` in production (zero-cost no-op) (DIAG-03).

### Changed
- Worker-safety migration to igor-php 0.7 (`#[WorkerSafe]`).

## [0.1.0-beta3] — 2026-06-07

**Theme: identity federation & stateless persistence (ecosystem wave).**

### Added
- `ArrayCache` and `CachePool` implement `ResettableInterface` and join the kernel reset chain between FrankenPHP worker requests: the in-memory store is cleared, and pending deferred writes are flushed (mirroring `__destruct`) then dropped so nothing bleeds into the next worker iteration.

### Changed
- `FileCache` / `RedisCache` TTL signatures normalised (`int|DateInterval|null`, PSR-16); `CacheItem` expiry plumbing aligned.
- Lockstep version bump; `composer.lock` refreshed with the beta-3 dependency wave.

## [0.1.0-beta2.1] — 2026-05-30

### Changed
- Lockstep re-tag of `0.1.0-beta2` (umbrella housekeeping patch) — no source changes in this component.

## [0.1.0-beta2] — 2026-05-29

### Changed
- Lockstep version bump only. No behavioural changes since `0.1.0-beta1`.
- `composer.lock` refreshed to align with the ecosystem-wide dependency wave.

## [0.1.0-beta1]

See the umbrella [CHANGELOG](../CHANGELOG.md#010-beta1) for the full Beta-1 narrative — JSON-only serialization (eliminating the insecure-deserialization RCE vector, OWASP A08), atomic temp-file writes, and PSR-6/16 surfaces landed in Beta-1.
