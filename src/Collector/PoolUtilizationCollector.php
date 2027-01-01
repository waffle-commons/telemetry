<?php

declare(strict_types=1);

namespace Waffle\Commons\Telemetry\Collector;

use Waffle\Commons\Contracts\Telemetry\Metrics\Enum\MetricType;
use Waffle\Commons\Contracts\Telemetry\Metrics\MetricSample;
use Waffle\Commons\Contracts\Telemetry\Metrics\MetricsCollectorInterface;
use Waffle\Commons\Contracts\Telemetry\Metrics\PoolStatsInterface;

/**
 * Samples database connection-pool utilisation from a bound {@see PoolStatsInterface}. No pool shipped in
 * 0.1.0-beta8 implements it yet (D-162), so without one the collector reports zeros: the gauges exist from
 * day one and gain real values once a pool is passed in.
 */
final readonly class PoolUtilizationCollector implements MetricsCollectorInterface
{
    public function __construct(
        private ?PoolStatsInterface $pool = null,
    ) {}

    #[\Override]
    public function collect(): iterable
    {
        yield new MetricSample(
            'waffle_db_pool_active',
            MetricType::Gauge,
            (float) ($this->pool?->activeLeases() ?? 0),
            [],
            'Connections currently leased to in-flight requests.',
        );
        yield new MetricSample(
            'waffle_db_pool_idle',
            MetricType::Gauge,
            (float) ($this->pool?->idleConnections() ?? 0),
            [],
            'Idle connections available to lease.',
        );
        yield new MetricSample(
            'waffle_db_pool_capacity',
            MetricType::Gauge,
            (float) ($this->pool?->capacity() ?? 0),
            [],
            'Maximum pool capacity.',
        );
    }
}
