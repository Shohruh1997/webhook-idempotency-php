<?php

declare(strict_types=1);

namespace Ecomdev\WebhookIdempotency\Tests;

use Throwable;

/**
 * Just enough of a test framework to keep the library dependency-free.
 */
final class Assert
{
    private static int $passed = 0;

    /** @var list<string> */
    private static array $failures = [];

    private static string $currentGroup = '';

    public static function group(string $name): void
    {
        self::$currentGroup = $name;
        echo PHP_EOL . "\033[1m" . $name . "\033[0m" . PHP_EOL;
    }

    public static function that(bool $condition, string $description): void
    {
        if ($condition) {
            self::$passed++;
            echo "  \033[32m+\033[0m " . $description . PHP_EOL;

            return;
        }

        self::$failures[] = self::$currentGroup . ' -> ' . $description;
        echo "  \033[31mFAIL\033[0m " . $description . PHP_EOL;
    }

    public static function same(mixed $expected, mixed $actual, string $description): void
    {
        $ok = $expected === $actual;

        if (!$ok) {
            $description .= sprintf(
                ' (expected %s, got %s)',
                var_export($expected, true),
                var_export($actual, true)
            );
        }

        self::that($ok, $description);
    }

    /**
     * @param class-string<Throwable> $expected
     */
    public static function throws(string $expected, callable $callback, string $description): void
    {
        try {
            $callback();
        } catch (Throwable $thrown) {
            self::that(
                $thrown instanceof $expected,
                $description . ($thrown instanceof $expected ? '' : ' (got ' . $thrown::class . ')')
            );

            return;
        }

        self::that(false, $description . ' (nothing was thrown)');
    }

    public static function report(): int
    {
        $failed = count(self::$failures);

        echo PHP_EOL . str_repeat('-', 60) . PHP_EOL;

        if ($failed === 0) {
            echo sprintf("\033[32mAll %d assertions passed.\033[0m", self::$passed) . PHP_EOL;

            return 0;
        }

        echo sprintf("\033[31m%d of %d assertions failed:\033[0m", $failed, self::$passed + $failed) . PHP_EOL;

        foreach (self::$failures as $failure) {
            echo '  - ' . $failure . PHP_EOL;
        }

        return 1;
    }
}
