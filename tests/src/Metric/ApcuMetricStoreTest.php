<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Telemetry\Metric;

use PHPUnit\Framework\Attributes\CoversClass;
use Waffle\Commons\Contracts\Telemetry\Metrics\Enum\MetricType;
use Waffle\Commons\Telemetry\Metric\ApcuMetricStore;
use WaffleTests\Commons\Telemetry\AbstractTestCase;

use function apcu_clear_cache;
use function apcu_delete;
use function apcu_fetch;
use function apcu_store;
use function function_exists;
use function is_int;
use function iterator_to_array;
use function pcntl_fork;
use function pcntl_waitpid;
use function posix_getpid;
use function posix_kill;

#[CoversClass(ApcuMetricStore::class)]
final class ApcuMetricStoreTest extends AbstractTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        if (!ApcuMetricStore::isAvailable()) {
            self::markTestSkipped('APCu is not enabled in this environment.');
        }
        apcu_clear_cache();
    }

    public function testIsAvailableReportsTrueWhenApcuIsEnabled(): void
    {
        // setUp() already skipped the class when APCu is absent, so reaching here
        // means the extension is loaded and enabled.
        static::assertTrue(ApcuMetricStore::isAvailable());
    }

    public function testAddAccumulatesAcrossCalls(): void
    {
        $store = new ApcuMetricStore('test:');
        $store->add('alpha', 1.5);
        $store->add('alpha', 2.0);

        static::assertSame(['alpha' => 3.5], $store->snapshot());
    }

    public function testSetOverwrites(): void
    {
        $store = new ApcuMetricStore('test:');
        $store->set('beta', 9.0);
        $store->set('beta', 4.0);

        static::assertSame(['beta' => 4.0], $store->snapshot());
    }

    public function testSnapshotReturnsEveryKnownKey(): void
    {
        $store = new ApcuMetricStore('test:');
        $store->add('one', 1.0);
        $store->set('two', 2.0);

        static::assertSame(['one' => 1.0, 'two' => 2.0], $store->snapshot());
    }

    public function testPrefixIsolatesStores(): void
    {
        new ApcuMetricStore('a:')->add('k', 1.0);

        static::assertSame([], new ApcuMetricStore('b:')->snapshot());
    }

    public function testConcurrentWorkersLoseNoUpdateAndNoSeries(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            self::markTestSkipped('pcntl and posix are needed to run workers that share one APCu segment.');
        }

        $workers = 4;
        $perWorker = 2_000;
        $keysPerWorker = 20;
        $store = new ApcuMetricStore('race:');
        $pids = [];
        for ($worker = 0; $worker < $workers; $worker++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                for ($i = 0; $i < $perWorker; $i++) {
                    $store->add('hits', 1.0);
                    $store->add('w' . $worker . '_' . ($i % $keysPerWorker), 0.5);
                }
                // The forked child shares the APCu segment; it must not run PHPUnit's shutdown.
                posix_kill(posix_getpid(), 9);
            }
            static::assertGreaterThan(0, $pid, 'fork failed');
            $pids[] = $pid;
        }
        $status = 0;
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }

        $snapshot = $store->snapshot();
        static::assertSame((float) ($workers * $perWorker), $snapshot['hits'] ?? null);
        static::assertCount(1 + ($workers * $keysPerWorker), $snapshot);
        static::assertSame(($perWorker / $keysPerWorker) * 0.5, $snapshot['w0_0'] ?? null);
    }

    public function testStopsAddingSeriesAtTheCapButKeepsUpdatingKnownOnes(): void
    {
        $store = new ApcuMetricStore('cap:', maxSeries: 2);
        $store->add('a', 1.0);
        $store->set('b', 2.0);
        $store->add('c', 3.0);
        $store->set('d', 4.0);
        $store->add('a', 1.0);
        $store->set('b', 5.0);

        static::assertSame(['a' => 2.0, 'b' => 5.0], $store->snapshot());
    }

    public function testKeepsFloatValuesExact(): void
    {
        $store = new ApcuMetricStore('exact:');
        $store->add('sum', 0.1);
        $store->add('sum', 0.2);
        $store->add('neg', -2.5);
        $store->set('gauge', 1.0e15 + 0.5);

        static::assertSame(['sum' => 0.1 + 0.2, 'neg' => -2.5, 'gauge' => 1.0e15 + 0.5], $store->snapshot());
    }

    public function testIgnoresAForeignValueUnderItsKey(): void
    {
        $store = new ApcuMetricStore('foreign:');
        $store->add('k', 1.0);
        apcu_store('foreign:v:k', 'not a metric');
        $store->add('k', 1.0);

        // An entry this store did not write is neither updated nor exported.
        static::assertSame([], $store->snapshot());
    }

    public function testSlotCounterEvictionNeverOverwritesAnIndexedSeries(): void
    {
        $store = new ApcuMetricStore('p:', maxSeries: 10);
        foreach (['a', 'b', 'c'] as $key) {
            $store->add($key, 1.0);
        }
        apcu_delete('p:n');
        $store->add('z', 1.0);

        static::assertSame(['a' => 1.0, 'b' => 1.0, 'c' => 1.0, 'z' => 1.0], $store->snapshot());
    }

    public function testSlotEntryEvictionIsHealedByTheNextWrite(): void
    {
        $store = new ApcuMetricStore('p:', maxSeries: 10);
        $store->add('a', 1.0);
        $store->add('b', 1.0);
        apcu_delete('p:s:1');
        $store->add('a', 1.0);

        static::assertSame(['a' => 2.0, 'b' => 1.0], $store->snapshot());
    }

    public function testIndexEvictionKeepsTheSeriesExportedOnce(): void
    {
        $store = new ApcuMetricStore('p:', maxSeries: 10);
        $store->add('a', 1.0);
        apcu_delete('p:i:a');
        $store->set('a', 4.0);

        static::assertSame(['a' => 4.0], $store->snapshot());
    }

    public function testValueEvictionKeepsTheSeriesSlot(): void
    {
        $store = new ApcuMetricStore('p:', maxSeries: 2);
        $store->add('x', 1.0);
        for ($i = 0; $i < 12; $i++) {
            apcu_delete('p:v:x');
            $store->add('x', 1.0);
        }
        $store->add('y', 1.0);

        static::assertSame(['x' => 1.0, 'y' => 1.0], $store->snapshot());
    }

    public function testValueEvictedSeriesRestartsFromZero(): void
    {
        $store = new ApcuMetricStore('p:', maxSeries: 3);
        foreach (['a', 'b', 'c'] as $key) {
            $store->add($key, 1.0);
        }
        apcu_delete('p:v:a');
        $store->add('a', 5.0);

        static::assertSame(['a' => 5.0, 'b' => 1.0, 'c' => 1.0], $store->snapshot());
    }

    public function testASeriesWhoseSlotWasTakenMovesToAFreeSlot(): void
    {
        $store = new ApcuMetricStore('p:', maxSeries: 3);
        $store->add('a', 1.0);
        $store->add('b', 1.0);
        // Both a's slot entry and the slot counter go: the next new series takes slot 1.
        apcu_delete('p:s:1');
        apcu_delete('p:n');
        $store->add('c', 1.0);
        $store->add('a', 1.0);

        // Slot order: c took slot 1, b kept slot 2, a moved to slot 3.
        static::assertSame(['c' => 1.0, 'b' => 1.0, 'a' => 2.0], $store->snapshot());
    }

    public function testAnIndexOutsideTheSlotRangeIsReplaced(): void
    {
        $store = new ApcuMetricStore('p:', maxSeries: 3);
        apcu_store('p:i:a', 99);
        $store->add('a', 1.0);

        static::assertSame(['a' => 1.0], $store->snapshot());
        static::assertSame(1, apcu_fetch('p:i:a'));
    }

    public function testAPendingIndexIsLeftToTheWorkerThatTookIt(): void
    {
        $store = new ApcuMetricStore('p:', maxSeries: 3);
        apcu_store('p:i:a', 0);
        $store->add('a', 1.0);

        // Another worker is indexing the series: the value is written, the slot is not taken twice.
        static::assertSame([], $store->snapshot());
        static::assertTrue(is_int(apcu_fetch('p:v:a')));
        static::assertSame(0, apcu_fetch('p:i:a'));
    }

    public function testAtTheCapAFreedSlotIsReused(): void
    {
        $store = new ApcuMetricStore('p:', maxSeries: 2);
        $store->add('a', 1.0);
        $store->add('b', 1.0);
        foreach (['p:s:1', 'p:i:a', 'p:v:a'] as $entry) {
            apcu_delete($entry);
        }
        $store->add('c', 1.0);

        static::assertSame(['c' => 1.0, 'b' => 1.0], $store->snapshot());
        static::assertSame(0.0, $this->dropped($store));
    }

    public function testAForeignSlotCounterFallsBackToTheScan(): void
    {
        $store = new ApcuMetricStore('p:', maxSeries: 2);
        apcu_store('p:n', 'not a counter');
        $store->add('a', 1.0);

        static::assertSame(['a' => 1.0], $store->snapshot());
    }

    public function testAFullScanIsThrottled(): void
    {
        $store = new ApcuMetricStore('p:', maxSeries: 1);
        $store->add('a', 1.0);
        $store->add('b', 1.0);
        static::assertTrue(is_int(apcu_fetch('p:f')));

        // While throttled, a freed slot is not looked for: the write is dropped.
        apcu_store('p:f', PHP_INT_MAX);
        apcu_delete('p:s:1');
        $store->add('c', 1.0);
        static::assertSame([], $store->snapshot());

        apcu_delete('p:f');
        $store->add('d', 1.0);
        static::assertSame(['d' => 1.0], $store->snapshot());
    }

    public function testCountsTheWritesDroppedAtTheCap(): void
    {
        $store = new ApcuMetricStore('p:', maxSeries: 1);
        static::assertSame(0.0, $this->dropped($store));

        $store->add('a', 1.0);
        $store->add('b', 1.0);
        $store->set('c', 1.0);
        $store->add('a', 1.0);

        static::assertSame(2.0, $this->dropped($store));
        $sample = iterator_to_array($store->collect(), false)[0] ?? null;
        static::assertNotNull($sample);
        static::assertSame('waffle_metrics_series_dropped_total', $sample->name);
        static::assertSame(MetricType::Counter, $sample->type);
        static::assertSame([], $sample->labels);
    }

    private function dropped(ApcuMetricStore $store): float
    {
        $samples = iterator_to_array($store->collect(), false);

        return ($samples[0] ?? null)?->value ?? -1.0;
    }
}
