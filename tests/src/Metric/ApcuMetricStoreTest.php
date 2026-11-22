<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Telemetry\Metric;

use PHPUnit\Framework\Attributes\CoversClass;
use Waffle\Commons\Telemetry\Metric\ApcuMetricStore;
use WaffleTests\Commons\Telemetry\AbstractTestCase;

use function apcu_clear_cache;
use function apcu_store;
use function function_exists;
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
}
