<?php
declare(strict_types=1);

/**
 * Lightweight, zero-dependency PHP test runner for ScholarLocal CI & local QA.
 */

final class AssertionFailure extends RuntimeException
{
}

final class TestSuiteRunner
{
    /** @var array<int, array{suite: string, name: string, passed: bool, duration_ms: float, error: string}> */
    private array $results = [];
    private string $currentSuite = 'default';

    public function setSuite(string $suite): void
    {
        $this->currentSuite = $suite;
    }

    public function test(string $name, callable $fn): void
    {
        $start = microtime(true);
        try {
            $fn();
            $this->results[] = [
                'suite'       => $this->currentSuite,
                'name'        => $name,
                'passed'      => true,
                'duration_ms' => round((microtime(true) - $start) * 1000, 2),
                'error'       => '',
            ];
            echo sprintf("  [PASS] %s :: %s\n", $this->currentSuite, $name);
        } catch (Throwable $ex) {
            $this->results[] = [
                'suite'       => $this->currentSuite,
                'name'        => $name,
                'passed'      => false,
                'duration_ms' => round((microtime(true) - $start) * 1000, 2),
                'error'       => $ex->getMessage(),
            ];
            echo sprintf("  [FAIL] %s :: %s\n         %s\n", $this->currentSuite, $name, $ex->getMessage());
        }
    }

    public static function assertTrue(bool $condition, string $message = 'Expected condition to be true.'): void
    {
        if (!$condition) {
            throw new AssertionFailure($message);
        }
    }

    public static function assertFalse(bool $condition, string $message = 'Expected condition to be false.'): void
    {
        if ($condition) {
            throw new AssertionFailure($message);
        }
    }

    public static function assertSame(mixed $expected, mixed $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            $prefix = $message !== '' ? $message . ' ' : '';
            throw new AssertionFailure(sprintf(
                '%sExpected %s, got %s.',
                $prefix,
                self::formatValue($expected),
                self::formatValue($actual)
            ));
        }
    }

    public static function assertGreaterThan(int|float $threshold, int|float $actual, string $message = ''): void
    {
        if (!($actual > $threshold)) {
            $prefix = $message !== '' ? $message . ' ' : '';
            throw new AssertionFailure(sprintf(
                '%sExpected value > %s, got %s.',
                $prefix,
                (string) $threshold,
                (string) $actual
            ));
        }
    }

    public static function assertStringContains(string $needle, string $haystack, string $message = ''): void
    {
        if (!str_contains($haystack, $needle)) {
            $prefix = $message !== '' ? $message . ' ' : '';
            throw new AssertionFailure(sprintf(
                '%sExpected string to contain %s.',
                $prefix,
                self::formatValue($needle)
            ));
        }
    }

    public static function assertStringNotContains(string $needle, string $haystack, string $message = ''): void
    {
        if (str_contains($haystack, $needle)) {
            $prefix = $message !== '' ? $message . ' ' : '';
            throw new AssertionFailure(sprintf(
                '%sExpected string NOT to contain %s.',
                $prefix,
                self::formatValue($needle)
            ));
        }
    }

    /**
     * @param array<mixed> $items
     */
    public static function assertCount(int $expected, array $items, string $message = ''): void
    {
        $actual = count($items);
        if ($actual !== $expected) {
            $prefix = $message !== '' ? $message . ' ' : '';
            throw new AssertionFailure(sprintf(
                '%sExpected count %d, got %d.',
                $prefix,
                $expected,
                $actual
            ));
        }
    }

    public function passedCount(): int
    {
        return count(array_filter($this->results, static fn(array $r): bool => $r['passed']));
    }

    public function failedCount(): int
    {
        return count(array_filter($this->results, static fn(array $r): bool => !$r['passed']));
    }

    public function totalCount(): int
    {
        return count($this->results);
    }

    public function renderSummaryMarkdown(string $heading = 'PHP Test Suite Results'): string
    {
        $passed = $this->passedCount();
        $failed = $this->failedCount();
        $total = $this->totalCount();
        $statusIcon = $failed === 0 ? '✅' : '❌';

        $lines = [
            "### {$statusIcon} {$heading}",
            '',
            "**{$passed}/{$total} passed**" . ($failed > 0 ? " · **{$failed} failed**" : ''),
            '',
            '| Suite | Test | Status | Time (ms) |',
            '| :--- | :--- | :---: | ---: |',
        ];

        foreach ($this->results as $r) {
            $badge = $r['passed'] ? '✅ Pass' : '❌ Fail';
            $safeName = str_replace('|', '\\|', $r['name']);
            $lines[] = sprintf('| `%s` | %s | %s | %.2f |', $r['suite'], $safeName, $badge, $r['duration_ms']);
        }

        if ($failed > 0) {
            $lines[] = '';
            $lines[] = '#### Failure Details';
            foreach ($this->results as $r) {
                if (!$r['passed']) {
                    $lines[] = sprintf('- **%s :: %s** — `%s`', $r['suite'], $r['name'], str_replace('`', "'", $r['error']));
                }
            }
        }

        $lines[] = '';
        return implode("\n", $lines);
    }

    public function writeGithubStepSummary(string $heading = 'PHP Test Suite Results'): void
    {
        $summaryPath = getenv('GITHUB_STEP_SUMMARY');
        if (is_string($summaryPath) && $summaryPath !== '') {
            file_put_contents($summaryPath, $this->renderSummaryMarkdown($heading) . "\n", FILE_APPEND);
        }
    }

    private static function formatValue(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_null($value)) {
            return 'null';
        }
        if (is_string($value)) {
            return '"' . (strlen($value) > 120 ? substr($value, 0, 120) . '…' : $value) . '"';
        }
        if (is_array($value)) {
            return 'array(' . count($value) . ')';
        }
        return (string) $value;
    }
}
