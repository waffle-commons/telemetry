<?php

declare(strict_types=1);

namespace Waffle\Commons\Telemetry\Metric;

use IgorPhp\IgorBundle\Attribute\WorkerSafe;
use Waffle\Commons\Contracts\Telemetry\Metrics\Enum\MetricType;
use Waffle\Commons\Contracts\Telemetry\Metrics\MetricSample;
use Waffle\Commons\Contracts\Telemetry\Metrics\MetricsCollectorInterface;
use Waffle\Commons\Contracts\Telemetry\Metrics\MetricsRegistryInterface;

use function count;
use function explode;
use function implode;
use function ksort;
use function preg_match;
use function preg_replace_callback;
use function rawurldecode;
use function rawurlencode;

/**
 * Records metrics into a shared {@see MetricStoreInterface} and reads them back as
 * {@see MetricSample}s for export. Stateless: every cumulative value lives in the
 * store (APCu shared memory), never on the worker heap — so it is worker-safe and
 * one scrape reflects all workers.
 *
 * `observe()` is stored as a summary (`<name>_sum` + `<name>_count` counters) so a
 * mean (e.g. average request duration) is derivable downstream. The metric
 * descriptor (name, type, labels) is encoded into the store key — each part
 * percent-encoded, joined by delimiters the encoding never emits — so it is
 * reconstructed for export without a decoder that can fail. A name or label that is
 * not valid UTF-8 is recorded with U+FFFD in place of each invalid sequence, so the
 * series is kept and the exposition stays valid UTF-8.
 */
final readonly class MetricsRegistry implements MetricsRegistryInterface, MetricsCollectorInterface
{
    public function __construct(
        private MetricStoreInterface $store,
    ) {}

    #[\Override]
    #[WorkerSafe(
        reason: 'writes through the injected metric store (process-wide counters are its purpose) to the backend by design; no worker memory is mutated',
    )]
    public function increment(string $name, float $value = 1.0, array $labels = []): void
    {
        $this->store->add($this->key($name, MetricType::Counter, $labels), $value);
    }

    #[\Override]
    #[WorkerSafe(
        reason: 'writes through the injected metric store (process-wide gauges are its purpose) to the backend by design; no worker memory is mutated',
    )]
    public function gauge(string $name, float $value, array $labels = []): void
    {
        $this->store->set($this->key($name, MetricType::Gauge, $labels), $value);
    }

    #[\Override]
    #[WorkerSafe(
        reason: 'writes through the injected metric store (process-wide histograms are its purpose) to the backend by design; no worker memory is mutated',
    )]
    public function observe(string $name, float $value, array $labels = []): void
    {
        $this->store->add($this->key($name . '_sum', MetricType::Counter, $labels), $value);
        $this->store->add($this->key($name . '_count', MetricType::Counter, $labels), 1.0);
    }

    #[\Override]
    public function collect(): iterable
    {
        foreach ($this->store->snapshot() as $key => $value) {
            $descriptor = $this->descriptor($key);
            if ($descriptor === null) {
                continue;
            }

            [$name, $type, $labels] = $descriptor;
            yield new MetricSample($name, $type, $value, $labels);
        }
    }

    private const string PART = ' ';

    private const string PAIR = '&';

    private const string ASSIGN = '=';

    /** One valid UTF-8 sequence (group 1), or else one byte that starts none (group 2). */
    private const string UTF8_UNIT =
        '/([\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]'
            . '|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}'
            . '|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2})|(.)/s';

    /** @param array<array-key, string> $labels A numeric label name arrives as an int key. */
    private function key(string $name, MetricType $type, array $labels): string
    {
        ksort($labels);
        $pairs = [];
        foreach ($labels as $label => $value) {
            // PHP stores a numeric label name ('123') as an int key: read it back as the string it was.
            $pairs[] = self::encode((string) $label) . self::ASSIGN . self::encode($value);
        }

        return self::encode($name) . self::PART . $type->value . self::PART . implode(self::PAIR, $pairs);
    }

    /**
     * Reconstruct the (name, type, labels) descriptor encoded in a store key.
     *
     * @return array{0: string, 1: MetricType, 2: array<string, string>}|null
     */
    private function descriptor(string $key): ?array
    {
        $parts = explode(self::PART, $key);
        $name = rawurldecode($parts[0]);
        $type = MetricType::tryFrom($parts[1] ?? '');
        $pairs = $parts[2] ?? null;
        if ($name === '' || $type === null || $pairs === null || count($parts) !== 3) {
            return null;
        }

        $labels = [];
        foreach ($pairs === '' ? [] : explode(self::PAIR, $pairs) as $pair) {
            $assignment = explode(self::ASSIGN, $pair);
            $value = $assignment[1] ?? null;
            if ($value === null || count($assignment) !== 2) {
                return null;
            }

            $labels[rawurldecode($assignment[0])] = rawurldecode($value);
        }

        return [$name, $type, $labels];
    }

    private static function encode(string $value): string
    {
        return rawurlencode(self::scrub($value));
    }

    /** Replaces each byte that starts no valid UTF-8 sequence with U+FFFD. */
    private static function scrub(string $value): string
    {
        if (preg_match('//u', $value) === 1) {
            return $value;
        }

        return (string) preg_replace_callback(
            self::UTF8_UNIT,
            /** @param array<array-key, string> $unit */
            static fn(array $unit): string => ($unit[2] ?? '') === '' ? $unit[1] ?? '' : "\u{FFFD}",
            $value,
        );
    }
}
