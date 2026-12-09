<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Telemetry\Metric;

use PHPUnit\Framework\Attributes\CoversClass;
use Waffle\Commons\Contracts\Telemetry\Metrics\Enum\MetricType;
use Waffle\Commons\Contracts\Telemetry\Metrics\MetricSample;
use Waffle\Commons\Telemetry\Metric\ApcuMetricStore;
use Waffle\Commons\Telemetry\Metric\MetricsRegistry;
use WaffleTests\Commons\Telemetry\AbstractTestCase;

use function apcu_clear_cache;
use function apcu_enabled;
use function array_combine;
use function iterator_to_array;

#[CoversClass(MetricsRegistry::class)]
final class MetricsRegistryTest extends AbstractTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        if (!apcu_enabled()) {
            self::markTestSkipped('APCu is not enabled in this environment.');
        }
        apcu_clear_cache();
    }

    public function testIncrementAccumulatesAsACounter(): void
    {
        $registry = new MetricsRegistry(new ApcuMetricStore('m:'));
        $registry->increment('waffle_http_requests_total', 1.0, ['method' => 'GET']);
        $registry->increment('waffle_http_requests_total', 2.0, ['method' => 'GET']);

        $sample = $this->single($registry->collect());
        static::assertSame('waffle_http_requests_total', $sample->name);
        static::assertSame(MetricType::Counter, $sample->type);
        static::assertSame(3.0, $sample->value);
        static::assertSame(['method' => 'GET'], $sample->labels);
    }

    public function testGaugeRecordsAnAbsoluteValue(): void
    {
        $registry = new MetricsRegistry(new ApcuMetricStore('m:'));
        $registry->gauge('waffle_memory_bytes', 2048.0);
        $registry->gauge('waffle_memory_bytes', 1024.0);

        $sample = $this->single($registry->collect());
        static::assertSame(MetricType::Gauge, $sample->type);
        static::assertSame(1024.0, $sample->value);
    }

    public function testObserveRecordsSumAndCount(): void
    {
        $registry = new MetricsRegistry(new ApcuMetricStore('m:'));
        $registry->observe('waffle_request_seconds', 0.5);
        $registry->observe('waffle_request_seconds', 0.5);

        $byName = [];
        foreach ($registry->collect() as $sample) {
            $byName[$sample->name] = $sample->value;
        }

        static::assertSame(1.0, $byName['waffle_request_seconds_sum'] ?? null);
        static::assertSame(2.0, $byName['waffle_request_seconds_count'] ?? null);
    }

    public function testRecordsNumericLabelNamesOnEveryMetricType(): void
    {
        $registry = new MetricsRegistry(new ApcuMetricStore('m:'));
        // PHP turns the key '123' into the int 123: the label name must still be accepted.
        $labels = array_combine(['123', 'route'], ['x', '/']);
        $registry->increment('waffle_c_total', 1.0, $labels);
        $registry->gauge('waffle_g', 2.0, $labels);
        $registry->observe('waffle_h', 3.0, $labels);

        $byName = [];
        foreach ($registry->collect() as $sample) {
            $byName[$sample->name] = [$sample->value, $sample->labels];
        }

        $expected = ['123' => 'x', 'route' => '/'];
        static::assertSame([1.0, $expected], $byName['waffle_c_total'] ?? null);
        static::assertSame([2.0, $expected], $byName['waffle_g'] ?? null);
        static::assertSame([3.0, $expected], $byName['waffle_h_sum'] ?? null);
        static::assertSame([1.0, $expected], $byName['waffle_h_count'] ?? null);
    }

    public function testKeepsASeriesWhoseLabelIsNotValidUtf8(): void
    {
        $registry = new MetricsRegistry(new ApcuMetricStore('m:'));
        $registry->increment('waffle_jobs_total', 1.0, ['queue' => "caf\xC3\xA9\xB1\x31"]);
        $registry->increment('waffle_jobs_total', 1.0, ['queue' => 'good']);

        $byQueue = [];
        foreach ($registry->collect() as $sample) {
            $byQueue[$sample->labels['queue'] ?? ''] = $sample->value;
        }

        static::assertSame(["caf\u{E9}\u{FFFD}1" => 1.0, 'good' => 1.0], $byQueue);
    }

    public function testRoundTripsNamesAndLabelsHoldingTheKeyDelimiters(): void
    {
        $registry = new MetricsRegistry(new ApcuMetricStore('m:'));
        $labels = ['b k' => 'x=y&z', 'a' => '', '%' => '%20 '];
        $registry->gauge('odd name&=', 3.0, $labels);

        $sample = $this->single($registry->collect());
        static::assertSame('odd name&=', $sample->name);
        static::assertSame(['%' => '%20 ', 'a' => '', 'b k' => 'x=y&z'], $sample->labels);
    }

    public function testCollectSkipsKeysOfAnUnknownTypeOrAMalformedLabel(): void
    {
        $store = new ApcuMetricStore('m:');
        $store->set('name nope ', 1.0);
        $store->set(' counter ', 1.0);
        $store->set('name counter novalue', 1.0);
        $store->set('name counter a=b extra', 1.0);
        $store->set('name counter a=b=c', 1.0);

        static::assertCount(0, iterator_to_array(new MetricsRegistry($store)->collect(), preserve_keys: false));
    }

    public function testCollectSkipsMalformedKeys(): void
    {
        $store = new ApcuMetricStore('m:');
        $store->set('not-a-descriptor', 5.0);

        static::assertCount(0, iterator_to_array(new MetricsRegistry($store)->collect(), preserve_keys: false));
    }

    /**
     * @param iterable<MetricSample> $samples
     */
    private function single(iterable $samples): MetricSample
    {
        $all = iterator_to_array($samples, preserve_keys: false);
        static::assertCount(1, $all);
        $first = $all[0] ?? null;
        static::assertInstanceOf(MetricSample::class, $first);

        return $first;
    }
}
