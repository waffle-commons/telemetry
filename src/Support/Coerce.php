<?php

declare(strict_types=1);

namespace Waffle\Commons\Telemetry\Support;

use function array_filter;
use function array_keys;
use function array_values;
use function is_array;
use function is_float;
use function is_int;
use function is_string;

/**
 * Tiny type-coercion helpers for the inherently-`mixed` returns of APCu and
 * `json_decode()`. Each takes a `mixed` parameter and narrows it with `is_*()`
 * checks (or `array_filter` with a typed predicate), so callers never assign or
 * cast `mixed` directly — keeping the analyzer clean WITHOUT suppressions, per the
 * zero-baseline mandate.
 *
 * @deprecated since 0.1.0-beta8, removed in 1.0.0-RC1: the helpers take `mixed`, which the
 *             standard forbids; narrow the value in place instead (an `is_*()` check on it,
 *             or on its array slot). Nothing in this package uses them any more.
 */
final class Coerce
{
    #[\Deprecated(message: 'narrow the value in place', since: '0.1.0-beta8')]
    public static function toFloat(mixed $value): float
    {
        return is_int($value) || is_float($value) ? (float) $value : 0.0;
    }

    #[\Deprecated(message: 'narrow the value in place', since: '0.1.0-beta8')]
    public static function toString(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /** @return array<array-key, mixed> */
    #[\Deprecated(message: 'narrow the value in place', since: '0.1.0-beta8')]
    public static function toArray(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /** @return list<string> */
    #[\Deprecated(message: 'narrow the value in place', since: '0.1.0-beta8')]
    public static function toStringList(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }

    /** @return array<string, string> */
    #[\Deprecated(message: 'narrow the value in place', since: '0.1.0-beta8')]
    public static function toStringMap(mixed $value): array
    {
        $array = is_array($value) ? $value : [];
        $strings = array_filter($array, is_string(...));
        $map = [];
        // Only the string keys, each with its text, or '' where the value is not one.
        foreach (array_filter(array_keys($array), is_string(...)) as $key) {
            $map[$key] = $strings[$key] ?? '';
        }

        return $map;
    }
}
