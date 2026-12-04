<?php

declare(strict_types=1);

namespace Waffle\Commons\Telemetry\Metric;

use Waffle\Commons\Contracts\Telemetry\Metrics\Enum\MetricType;
use Waffle\Commons\Contracts\Telemetry\Metrics\MetricSample;
use Waffle\Commons\Contracts\Telemetry\Metrics\MetricsCollectorInterface;

use function apcu_add;
use function apcu_cas;
use function apcu_delete;
use function apcu_enabled;
use function apcu_fetch;
use function apcu_inc;
use function apcu_store;
use function function_exists;
use function is_int;
use function is_string;
use function pack;
use function time;
use function unpack;

/**
 * APCu-backed metric store: counters live in the host's shared memory, never on
 * the resident worker heap, so `wfl igor` stays clean and one `/waffle-metrics`
 * scrape aggregates every worker on the instance.
 *
 * Every write is atomic across the workers that share the segment. A value is kept
 * as the integer bit pattern of its float, so {@see self::add()} is a compare-and-swap
 * loop that loses no increment and keeps the float exact. A new series claims a free
 * slot with `apcu_add()` (so an occupied slot is never overwritten) and records the
 * slot under its own index entry; {@see self::snapshot()} walks the slots, so no shared
 * list is ever rewritten and an update costs the same whatever the number of series.
 *
 * The store heals a partial eviction on the next write of a series: an evicted value
 * restarts at 0 in the same slot, an evicted slot entry is restored in place, an evicted
 * index or slot counter makes the series claim a free slot again. At most `$maxSeries`
 * slots exist: once they are all taken, a write to a new series looks for a freed slot
 * (at most once a second) and is otherwise dropped, while known series keep being
 * updated. Each dropped write is counted, and {@see self::collect()} exports the count
 * as `waffle_metrics_series_dropped_total`.
 *
 * Requires the `apcu` extension (with `apc.enable_cli` under the worker SAPI).
 * When APCu is unavailable the wiring falls back to the contracts `NullMetricsRegistry`
 * (no-op), so the endpoint still serves live gauges.
 *
 * Stateless from the worker's view — the instance fields are immutable configuration;
 * all mutable state is external (APCu).
 */
final readonly class ApcuMetricStore implements MetricStoreInterface, MetricsCollectorInterface
{
    /** The default bound on the number of distinct series one store creates. */
    public const int DEFAULT_MAX_SERIES = 10_000;

    /** The counter of writes dropped because every slot was taken. */
    public const string DROPPED_METRIC = 'waffle_metrics_series_dropped_total';

    private const string VALUE = 'v:';

    private const string SLOT = 's:';

    private const string INDEX = 'i:';

    private const string NEXT_SLOT = 'n';

    private const string SCANNED_AT = 'f';

    private const string DROPPED = 'd';

    /** The index of a series another worker is placing in a slot. */
    private const int PENDING = 0;

    /**
     * @param string $prefix    The namespace of this store's APCu entries.
     * @param int    $maxSeries The most distinct series this store creates (a cardinality bound).
     */
    public function __construct(
        private string $prefix = 'wfl_metric:',
        private int $maxSeries = self::DEFAULT_MAX_SERIES,
    ) {}

    /**
     * Whether this store can actually be used on the running host.
     *
     * `apcu_enabled()` is itself provided by ext-apcu, so calling it directly to
     * decide "is APCu available?" fatals on a host without the extension — the
     * documented {@see \Waffle\Commons\Contracts\Telemetry\Metrics\NullMetricsRegistry}
     * fallback could never be reached. Callers wiring a registry MUST gate on this
     * instead of on `apcu_enabled()`.
     */
    public static function isAvailable(): bool
    {
        return function_exists('apcu_enabled') && apcu_enabled();
    }

    #[\Override]
    public function add(string $key, float $delta): void
    {
        if (!$this->register($key)) {
            return;
        }

        $full = $this->prefix . self::VALUE . $key;
        do {
            // A step of 0 reads the current bits atomically (and re-creates an evicted
            // entry as 0.0); false means the entry holds a value this store did not write.
            $bits = apcu_inc($full, 0);
            if ($bits === false) {
                return;
            }
        } while (!apcu_cas($full, $bits, self::toBits(self::fromBits($bits) + $delta)));
    }

    #[\Override]
    public function set(string $key, float $value): void
    {
        if ($this->register($key)) {
            apcu_store($this->prefix . self::VALUE . $key, self::toBits($value));
        }
    }

    #[\Override]
    public function snapshot(): array
    {
        $out = [];
        for ($slot = 1; $slot <= $this->maxSeries; $slot++) {
            $key = $this->fetchString($this->slotEntry($slot));
            $bits = $key === null ? null : $this->fetchInt($this->prefix . self::VALUE . $key);
            if ($key === null || $bits === null) {
                continue;
            }

            $out[$key] = self::fromBits($bits);
        }

        return $out;
    }

    /** Exports the number of writes dropped at the series bound. */
    #[\Override]
    public function collect(): iterable
    {
        yield new MetricSample(
            self::DROPPED_METRIC,
            MetricType::Counter,
            (float) ($this->fetchInt($this->prefix . self::DROPPED) ?? 0),
            [],
            'Metric writes dropped because the metric store reached its series bound.',
        );
    }

    /**
     * Makes sure the series holds a slot, healing an evicted slot entry or index.
     *
     * @return bool Whether the series may be written (false: no slot is free; the write is counted as dropped).
     */
    private function register(string $series): bool
    {
        $index = $this->prefix . self::INDEX . $series;
        $slot = $this->fetchInt($index);
        if ($slot === self::PENDING) {
            return true;
        }

        // A slot entry that was evicted is restored in place, unless another series took it.
        if ($slot !== null && $slot >= 1 && $slot <= $this->maxSeries) {
            $entry = $this->slotEntry($slot);
            if ($this->fetchString($entry) === $series || apcu_add($entry, $series)) {
                return true;
            }
        }

        // Take the index (absent or stale) so one worker places the series; a worker
        // that loses this race leaves the placement to the winner.
        $taken = $slot === null ? apcu_add($index, self::PENDING) : apcu_cas($index, $slot, self::PENDING);

        return !$taken || $this->place($series, $index);
    }

    private function place(string $key, string $index): bool
    {
        $slot = $this->claim($key);
        if ($slot === null) {
            apcu_delete($index);
            apcu_inc($this->prefix . self::DROPPED, 1);

            return false;
        }

        apcu_store($index, $slot);

        return true;
    }

    /** Claims a free slot for the series: the next one, else (at most once a second) a freed one. */
    private function claim(string $key): ?int
    {
        $next = $this->prefix . self::NEXT_SLOT;
        while (($this->fetchInt($next) ?? 0) < $this->maxSeries) {
            // An evicted counter restarts at 1: the occupied slots are skipped, never overwritten.
            $slot = apcu_inc($next, 1);
            if ($slot === false || $slot > $this->maxSeries) {
                break;
            }

            if (apcu_add($this->slotEntry($slot), $key)) {
                return $slot;
            }
        }

        $scannedAt = $this->prefix . self::SCANNED_AT;
        $now = time();
        if (($this->fetchInt($scannedAt) ?? 0) >= $now) {
            return null;
        }

        for ($slot = 1; $slot <= $this->maxSeries; $slot++) {
            if (apcu_add($this->slotEntry($slot), $key)) {
                return $slot;
            }
        }

        apcu_store($scannedAt, $now);

        return null;
    }

    private function slotEntry(int $slot): string
    {
        return $this->prefix . self::SLOT . $slot;
    }

    private function fetchInt(string $full): ?int
    {
        // The fetched value is narrowed in place, in its array slot: no untyped local.
        $entry = [apcu_fetch($full)];

        return is_int($entry[0]) ? $entry[0] : null;
    }

    private function fetchString(string $full): ?string
    {
        $entry = [apcu_fetch($full)];

        return is_string($entry[0]) ? $entry[0] : null;
    }

    private static function toBits(float $value): int
    {
        $unpacked = unpack('q', pack('d', $value));

        return $unpacked === false ? 0 : $unpacked[1];
    }

    private static function fromBits(int $bits): float
    {
        $unpacked = unpack('d', pack('q', $bits));

        return $unpacked === false ? 0.0 : $unpacked[1];
    }
}
