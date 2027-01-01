<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Telemetry\Architecture;

use PHPUnit\Framework\Attributes\CoversNothing;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use WaffleTests\Commons\Telemetry\AbstractTestCase;

use function dirname;
use function file_get_contents;
use function str_contains;
use function str_ends_with;

/**
 * The deprecated `Support\Coerce` helpers take `mixed`; production code narrows its
 * untyped values in place instead, so nothing in `src/` may depend on them.
 */
#[CoversNothing]
final class NoMixedHelperTest extends AbstractTestCase
{
    public function testNoProductionClassDependsOnTheDeprecatedCoerceHelpers(): void
    {
        $src = dirname(__DIR__, 3) . '/src';
        $offenders = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
            $src,
            RecursiveDirectoryIterator::SKIP_DOTS,
        ));
        foreach ($files as $file) {
            if (!$file instanceof SplFileInfo || !str_ends_with($file->getPathname(), '.php')) {
                continue;
            }

            $path = $file->getPathname();
            if (str_ends_with($path, '/Support/Coerce.php')) {
                continue;
            }

            if (str_contains((string) file_get_contents($path), 'Coerce::')) {
                $offenders[] = $path;
            }
        }

        static::assertSame([], $offenders);
    }
}
