<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Telemetry\Support;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use Waffle\Commons\Telemetry\Support\Coerce;
use WaffleTests\Commons\Telemetry\AbstractTestCase;

#[CoversClass(Coerce::class)]
final class CoerceTest extends AbstractTestCase
{
    /**
     * @deprecated since 0.1.0-beta8: tests the deprecated Coerce::toFloat() (B15); removed with it in 1.0.0-RC1
     */
    #[IgnoreDeprecations]
    public function testToFloat(): void
    {
        $this->expectUserDeprecationMessageMatches('/Coerce::toFloat\(\) is deprecated since 0\.1\.0-beta8/');

        static::assertSame(1.5, Coerce::toFloat(1.5));
        static::assertSame(3.0, Coerce::toFloat(3));
        static::assertSame(0.0, Coerce::toFloat('nope'));
        static::assertSame(0.0, Coerce::toFloat(null));
    }

    /**
     * @deprecated since 0.1.0-beta8: tests the deprecated Coerce::toString() (B15); removed with it in 1.0.0-RC1
     */
    #[IgnoreDeprecations]
    public function testToString(): void
    {
        $this->expectUserDeprecationMessageMatches('/Coerce::toString\(\) is deprecated since 0\.1\.0-beta8/');

        static::assertSame('hi', Coerce::toString('hi'));
        static::assertSame('', Coerce::toString(42));
        static::assertSame('', Coerce::toString(null));
    }

    /**
     * @deprecated since 0.1.0-beta8: tests the deprecated Coerce::toArray() (B15); removed with it in 1.0.0-RC1
     */
    #[IgnoreDeprecations]
    public function testToArray(): void
    {
        $this->expectUserDeprecationMessageMatches('/Coerce::toArray\(\) is deprecated since 0\.1\.0-beta8/');

        static::assertSame(['a' => 1], Coerce::toArray(['a' => 1]));
        static::assertSame([], Coerce::toArray('nope'));
    }

    /**
     * @deprecated since 0.1.0-beta8: tests the deprecated Coerce::toStringList() (B15); removed with it in 1.0.0-RC1
     */
    #[IgnoreDeprecations]
    public function testToStringList(): void
    {
        $this->expectUserDeprecationMessageMatches('/Coerce::toStringList\(\) is deprecated since 0\.1\.0-beta8/');

        static::assertSame(['a', 'b'], Coerce::toStringList(['a', 1, 'b', null]));
        static::assertSame([], Coerce::toStringList('nope'));
    }

    /**
     * @deprecated since 0.1.0-beta8: tests the deprecated Coerce::toStringMap() (B15); removed with it in 1.0.0-RC1
     */
    #[IgnoreDeprecations]
    public function testToStringMap(): void
    {
        $this->expectUserDeprecationMessageMatches('/Coerce::toStringMap\(\) is deprecated since 0\.1\.0-beta8/');

        // Integer keys are dropped; a non-string value coerces to ''.
        static::assertSame(['k' => 'v', 'bad' => ''], Coerce::toStringMap(['k' => 'v', 2 => 'dropped', 'bad' => 123]));
        static::assertSame([], Coerce::toStringMap('nope'));
    }
}
