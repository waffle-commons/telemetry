<?php

declare(strict_types=1);

namespace Waffle\Commons\Telemetry\Metric;

use function apcu_add;
use function apcu_cas;
use function apcu_enabled;
use function apcu_exists;
use function apcu_fetch;
use function apcu_inc;
use function apcu_store;
use function function_exists;
use function is_int;
use function is_string;
use function pack;
use function unpack;

/**
 * APCu-backed metric store: counters live in the host's shared memory, never on
 * the resident worker heap, so `wfl igor` stays clean and one `/waffle-metrics`
 * scrape aggregates every worker on the instance.
 *
 * Every write is atomic across the workers that share the segment. A value is kept
 * as the integer bit pattern of its float, so {@see self::add()} is a compare-and-swap
 * loop that loses no increment and keeps the float exact. A new series takes a slot
 * from an atomic counter and records its key in that slot, once; {@see self::snapshot()}
 * walks the slots, so no shared list is ever rewritten and an update costs the same
 * whatever the number of series. At most `$maxSeries` series are created: a write to a
 * new series past that bound is dropped, while known series keep being updated.
 *
 * Requires the `apcu` extension (with `apc.enable_cli` under the worker SAPI).
 * When APCu is unavailable the wiring falls back to the contracts `NullMetricsRegistry`
 * (no-op), so the endpoint still serves live gauges.
 *
 * Stateless from the worker's view — the instance fields are immutable configuration;
 * all mutable state is external (APCu).
 */
final readonly class ApcuMetricStore implements MetricStoreInterface
{
    /** The default bound on the number of distinct series one store creates. */
    public const int DEFAULT_MAX_SERIES = 10_000;

    private const string VALUE = 'v:';

    private const string SLOT = 's:';

    private const string SLOT_COUNT = 'n';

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
        $full = $this->prefix . self::VALUE . $key;
        if (!$this->register($key, $full)) {
            return;
        }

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
        $full = $this->prefix . self::VALUE . $key;
        if ($this->register($key, $full)) {
            apcu_store($full, self::toBits($value));
        }
    }

    #[\Override]
    public function snapshot(): array
    {
        $out = [];
        $slots = $this->fetchInt($this->prefix . self::SLOT_COUNT) ?? 0;
        for ($slot = 1; $slot <= $slots; $slot++) {
            $key = $this->fetchString($this->prefix . self::SLOT . $slot);
            $bits = $key === null ? null : $this->fetchInt($this->prefix . self::VALUE . $key);
            if ($key === null || $bits === null) {
                continue;
            }

            $out[$key] = self::fromBits($bits);
        }

        return $out;
    }

    /**
     * Makes sure the series exists and is indexed, creating it at 0.0 when it is new
     * and the bound allows it. Only the worker whose `apcu_add()` wins takes a slot.
     *
     * @return bool Whether the series exists (false: it is new and the bound is reached).
     */
    private function register(string $key, string $full): bool
    {
        if (apcu_exists($full)) {
            return true;
        }

        if (($this->fetchInt($this->prefix . self::SLOT_COUNT) ?? 0) >= $this->maxSeries) {
            return false;
        }

        if (apcu_add($full, 0)) {
            $slot = apcu_inc($this->prefix . self::SLOT_COUNT, 1);
            if ($slot !== false) {
                apcu_store($this->prefix . self::SLOT . $slot, $key);
            }
        }

        return true;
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
