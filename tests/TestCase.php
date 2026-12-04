<?php

declare(strict_types=1);

namespace Tests;

/**
 * Minimal test base class. No PHPUnit/Composer needed, so the suite runs anywhere PHP runs.
 */
abstract class TestCase
{
    public int $assertions = 0;

    public function setUp(): void
    {
    }

    public function tearDown(): void
    {
    }

    protected function assertTrue(mixed $value, string $message = ''): void
    {
        $this->assertions++;
        if ($value !== true) {
            throw new AssertionFailed($message ?: 'Expected true, got ' . var_export($value, true));
        }
    }

    protected function assertFalse(mixed $value, string $message = ''): void
    {
        $this->assertions++;
        if ($value !== false) {
            throw new AssertionFailed($message ?: 'Expected false, got ' . var_export($value, true));
        }
    }

    protected function assertSame(mixed $expected, mixed $actual, string $message = ''): void
    {
        $this->assertions++;
        if ($expected !== $actual) {
            throw new AssertionFailed(($message ? $message . ': ' : '') . 'Expected ' . self::export($expected) . ', got ' . self::export($actual));
        }
    }

    protected function assertContains(string $needle, string $haystack, string $message = ''): void
    {
        $this->assertions++;
        if (!str_contains($haystack, $needle)) {
            throw new AssertionFailed(($message ? $message . ': ' : '') . 'Expected to find ' . self::export($needle) . ' in ' . self::export(mb_strcut($haystack, 0, 600)));
        }
    }

    protected function assertNotContains(string $needle, string $haystack, string $message = ''): void
    {
        $this->assertions++;
        if (str_contains($haystack, $needle)) {
            throw new AssertionFailed(($message ? $message . ': ' : '') . 'Did not expect ' . self::export($needle) . ' in output');
        }
    }

    protected function assertThrows(string $class, callable $fn, ?string $messagePart = null): void
    {
        $this->assertions++;
        try {
            $fn();
        } catch (\Throwable $e) {
            if (!$e instanceof $class) {
                throw new AssertionFailed('Expected ' . $class . ', got ' . get_class($e) . ': ' . $e->getMessage());
            }
            if ($messagePart !== null && stripos($e->getMessage(), $messagePart) === false) {
                throw new AssertionFailed('Exception message "' . $e->getMessage() . '" does not contain "' . $messagePart . '"');
            }
            return;
        }
        throw new AssertionFailed('Expected exception ' . $class . ' was not thrown');
    }

    protected function skip(string $reason): never
    {
        throw new Skipped($reason);
    }

    private static function export(mixed $v): string
    {
        $s = is_string($v) ? '"' . $v . '"' : (string) json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return strlen($s) > 600 ? substr($s, 0, 600) . '...' : $s;
    }
}

final class AssertionFailed extends \RuntimeException
{
}

final class Skipped extends \RuntimeException
{
}
