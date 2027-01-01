# Changelog — waffle-commons/telemetry

All notable changes to this component are documented in this file.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and the project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).
Released in lockstep with the Waffle Commons umbrella tag.

## [Unreleased]

### Added
- `MetricsMiddleware` takes an optional logger, `ClientIpResolverInterface` and metrics registry, its last parameters: a refused bearer token is logged with the client and the TCP peer, and counted as `waffle_metrics_auth_denials_total`.

### Security
- S-B1-02 (MEDIUM, queue).
- S-B1-07 (LOW, queue).
- S-B1-08 (LOW, queue).
- S-A01-08 (MEDIUM, telemetry).
- S-A03-04 (LOW, telemetry).
- S-A04-04 (LOW, telemetry).
- Second audit, S-W1-01 (MEDIUM, skeleton).
- Second audit, S-A09-05 (INFO, telemetry).
- Second audit, S-A03-01 (MEDIUM, skeleton).

### Fixed
- M-api-async-05: `TracingMiddleware` records a method outside the standard set (RFC 9110 plus PATCH) as `_OTHER`, in the metric label and the span attribute (the original token goes to `http.request.method_original`), so a client-sent method can no longer create metric series without bound.
- M-api-async-04: `ApcuMetricStore` writes atomically across workers: a value is kept as its float's bit pattern and `add()` is a compare-and-swap loop, and a new series takes a slot once instead of rewriting a shared key list, so no increment and no series is lost and an update no longer rescans the index. A new optional `maxSeries` argument (default `ApcuMetricStore::DEFAULT_MAX_SERIES`, 10 000) bounds the number of series a store creates.
- M-api-async-06: `MetricsRegistry` encodes a series key without JSON: each part is percent-encoded and joined by delimiters, so a name or label that is not valid UTF-8 no longer collapses every such series into one empty key that the export drops; invalid sequences are recorded as U+FFFD.
- M-api-async-04 (follow-up): `ApcuMetricStore` heals a partial eviction on the next write of a series (an evicted slot entry is restored in place, an evicted index or slot counter never overwrites an occupied slot), counts the series bound by the slots in use, and counts each write dropped at that bound; it now also implements `MetricsCollectorInterface`, exporting the count as `waffle_metrics_series_dropped_total`.
- M-api-async-06 (follow-up): `MetricsRegistry` accepts a numeric label name (`['123' => …]`, which PHP stores as an int key) instead of throwing a `TypeError`.
- M-api-async-08: `TracingMiddleware` and `ProfilerHeadersMiddleware` measure the request duration with the monotonic clock (`hrtime`), so a wall-clock step no longer skews `waffle_http_request_duration_seconds`, `X-Waffle-Time` or `Server-Timing`.

### Deprecated
- M-api-async-01: `Support\Coerce`, whose helpers take `mixed`; each helper carries the native `#[\Deprecated]` attribute, and the class is removed in 1.0.0-RC1. The package no longer uses it: each untyped value is narrowed in place.

### Changed
- `MetricsMiddleware` hands a `/waffle-metrics` request without a valid token or an allowed address to the application, instead of answering a 404 itself: the path then answers like any other path the application does not know (the router's 404, a catch-all route's page, the authentication's 401 on a refused token), so nothing tells the endpoint apart. A test that expected the 404 compares the answer with an unknown path's instead.
- `MeteredCache` implements `ResettableInterface`: `reset()` forwards to the cache it decorates, so an `array` cache behind it is emptied at the end of each request, as it is without the decorator. Data that must outlive a request belongs in the `file` or `redis` adapter.
- `PoolUtilizationCollector` reads `PoolStatsInterface::idleConnections()`, the 0.1.0-beta8 name of `idle()` (D-163).
- `MetricsMiddleware` refuses a bearer token that the framework's key-material rule refuses (`KeyMaterial::isStrong()` from `waffle-commons/utils`, with `MetricsMiddleware::MIN_TOKEN_BYTES`, 32): fewer than 32 bytes of key material once hex or base64 is decoded, fewer than 10 distinct bytes, a repeated 8-byte sequence or a `changeme` placeholder, the empty token included. `Exception\InvalidMetricsTokenException` stops the construction with a message that states the rule, never the token, so a weak metrics token fails at boot: `openssl rand -hex 32` passes, 32 hex characters (16 bytes) do not. No token (`null`, the default) is still accepted (S-A04-04).
- Requires `waffle-commons/utils`, for that rule: the one dependency besides contracts the perimeter permits.
- **Breaking:** requires PHP `^8.5.14` (was `^8.5`), the security release of December 2026.
- CI: TruffleHog v3.100.1 (pinned with its `version:` input), igor-php 0.11.0 (pinned for every step of the igor job), Composer 2.11.2 and the Codecov CLI v11.3.2, each a fixed release.
- Development dependencies: PHPUnit 12.5.45, psalm 6.21.4, igor-php `^0.11.0` and mago `^1.61`. `phpunit.xml` drops `cacheResult`, the PHPUnit 12.5 default.
- `composer igor` runs `scripts/igor-pinned.sh`: igor-php 0.11.0, the release pinned there, kept in `vendor/` after its first download.
- `composer mago` runs `scripts/mago-pinned.sh`: Mago 1.61.0, the release pinned there, checked against its SHA-256 before it runs, kept in `vendor/` after its first download.
- `igor.json`: `Psr\` is back among the safe namespaces, which igor's own defaults include.

## [0.1.0-beta7] — 2026-11

**Theme: dev profiler headers (DXP-01).**

### Added
- **Dev profiler headers (DXP-01, RFC-018 §3.2):** `Middleware\ProfilerHeadersMiddleware` adds `X-Waffle-Time` (ms), `X-Waffle-Memory` (current usage in MiB, never the process-wide peak `/waffle-metrics` reports) and `Server-Timing: app;dur=…` to every response, plus `X-Waffle-Queries` when given a `Profiler\QueryCountingTracer`. That tracer decorates the registered `TracerInterface` and counts the `waffle.db.query` spans the data layer opens per query; it implements `ResettableInterface`, so the count is per request. Raw PDO on a pooled connection opens no span and is not counted. Debug only: the headers disclose internals (RFC-018 §4).

## [0.1.0-beta6] — 2026-09

**Theme: documentation.**

### Changed
- `composer.json` gains a `suggest` entry for `ext-apcu`, the extension `ApcuMetricStore` needs. It was previously an undeclared runtime requirement.

### Fixed
- README corrected: the dependency perimeter is contracts-only — no `utils` requirement exists in `composer.json`, `mago.toml` or any import.

### Documentation
- The README now links into the central Diátaxis documentation tree (DOC-02).

## [0.1.0-beta5] — 2026-07-08

**Theme: enterprise telemetry & worker metrics (AXE 5 / RFC-005).**

### Added
- `Metric\MetricsRegistry` (counters / gauges / histograms) over `Metric\ApcuMetricStore`, keeping all metric
  state in APCu shared memory rather than on the resettable worker heap; falls back to the contract
  `NullMetricsRegistry` when APCu is unavailable (OBS-02).
- Stateless collectors: `Collector\MemoryCollector`, `Collector\GcCollector`, `Collector\PoolUtilizationCollector` (OBS-02).
- `Exporter\PrometheusExporter` (text exposition format) and the fail-closed `Middleware\MetricsMiddleware`
  serving `/waffle-metrics` — 404 unless a bearer token or allow-listed client IP matches, so the endpoint is
  never disclosed to unauthorized callers (OBS-02).
- `Middleware\TracingMiddleware` opens the per-request server span (extracting an inbound W3C `traceparent`) and
  records request count + duration; defaults to the contract no-ops so it is safe to install unconditionally (OBS-01).
- Decorators `Cache\MeteredCache` (cache hit / miss counters) and `Repository\TracingRepositoryDecorator`
  (optional client spans for non-core repositories; core `data/` emits DB spans natively).
- `Support\Coerce` mixed-narrowing helpers (no casts, no suppressions) for APCu / `json_decode` returns.

### Notes
- Depends only on `waffle-commons/contracts`; counters live in shared memory (`wfl igor` 0 KO).
