<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Telemetry\Helper;

use DateInterval;
use InvalidArgumentException;
use Waffle\Commons\Contracts\Cache\CacheInterface;
use Waffle\Commons\Contracts\Service\ResettableInterface;

use function array_key_exists;
use function get_debug_type;
use function is_string;
use function sprintf;

/** Minimal in-memory PSR-16 cache for decorator tests, emptied at the end of a request as the cache component's is. */
final class ArrayCache implements CacheInterface, ResettableInterface
{
    /** @var array<array-key, mixed> */
    private array $store = [];

    #[\Override]
    public function get(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->store) ? $this->store[$key] : $default;
    }

    #[\Override]
    public function set(string $key, mixed $value, int|DateInterval|null $ttl = null): bool
    {
        $this->store[$key] = $value;

        return true;
    }

    #[\Override]
    public function delete(string $key): bool
    {
        unset($this->store[$key]);

        return true;
    }

    #[\Override]
    public function clear(): bool
    {
        $this->store = [];

        return true;
    }

    #[\Override]
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $out = [];
        foreach ($keys as $key) {
            $out[$key] = $this->get($key, $default);
        }

        return $out;
    }

    #[\Override]
    public function setMultiple(iterable $values, int|DateInterval|null $ttl = null): bool
    {
        foreach ($values as $key => $value) {
            if (!is_string($key)) {
                throw new InvalidArgumentException(sprintf(
                    'Cache key must be a string, got %s.',
                    get_debug_type($key),
                ));
            }
            $this->store[$key] = $value;
        }

        return true;
    }

    #[\Override]
    public function deleteMultiple(iterable $keys): bool
    {
        foreach ($keys as $key) {
            unset($this->store[$key]);
        }

        return true;
    }

    #[\Override]
    public function has(string $key): bool
    {
        return array_key_exists($key, $this->store);
    }

    #[\Override]
    public function reset(): void
    {
        $this->store = [];
    }
}
