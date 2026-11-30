<?php

declare(strict_types=1);

namespace Preflow\Testing;

use PHPUnit\Framework\Assert;

/**
 * For a TestCase: assertMatchesHtmlSnapshot($html) compares a page's HTML with the file committed
 * next to the test, and writes the file the first time.
 *
 *   <dir of the test file>/__snapshots__/<test class>/<test method>[.<data set>][-<n>].html
 *
 * A mismatch fails with a diff. UPDATE_SNAPSHOTS=1 accepts the new HTML; under CI a missing file
 * fails instead of being written. Per-request values (CSRF, tokens, nonces, asset hashes) are
 * replaced by placeholders first (HtmlSnapshot::REPLACEMENTS, plus htmlSnapshotReplacements()).
 *
 * @since 0.97.0
 */
trait MatchesHtmlSnapshots
{
    /** @var array<string, int> calls so far in this test, by the file name they would get */
    private array $htmlSnapshotCalls = [];

    /** @var list<string> names given in this test */
    private array $htmlSnapshotNames = [];

    /**
     * @param string|null $name replaces "<test method>[.<data set>][-<n>]" in the file name
     */
    protected function assertMatchesHtmlSnapshot(string $html, ?string $name = null): void
    {
        $file = $this->htmlSnapshotFile($name);
        $relative = self::htmlSnapshotDisplayPath($file);
        $actual = HtmlSnapshot::normalize($html, $this->htmlSnapshotReplacements());

        if (self::htmlSnapshotEnvIsSet('UPDATE_SNAPSHOTS') || !is_file($file)) {
            if (!self::htmlSnapshotEnvIsSet('UPDATE_SNAPSHOTS') && self::htmlSnapshotEnvIsSet('CI')) {
                Assert::fail("No HTML snapshot {$relative}. Run the test locally to write it, and commit it.");
            }
            $dir = dirname($file);
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                Assert::fail("Cannot create the HTML snapshot folder {$dir}.");
            }
            if (file_put_contents($file, $actual) === false) {
                Assert::fail("Cannot write the HTML snapshot {$relative}.");
            }
            $this->addToAssertionCount(1);

            return;
        }

        $expected = HtmlSnapshot::normalize((string) file_get_contents($file), $this->htmlSnapshotReplacements());
        Assert::assertSame(
            $expected,
            $actual,
            "HTML snapshot {$relative} differs. Run with UPDATE_SNAPSHOTS=1 to accept the new HTML.",
        );
    }

    /** The folder holding one sub folder per test class. Override it to keep them elsewhere. */
    protected function htmlSnapshotDirectory(): string
    {
        $test = (new \ReflectionClass(static::class))->getFileName();

        return dirname((string) $test) . '/__snapshots__';
    }

    /**
     * A site's own pattern => replacement, applied after the built-in ones (HtmlSnapshot::REPLACEMENTS).
     *
     * @return array<string, string>
     */
    protected function htmlSnapshotReplacements(): array
    {
        return [];
    }

    private function htmlSnapshotFile(?string $name): string
    {
        $class = substr(strrchr('\\' . static::class, '\\'), 1);

        if ($name !== null) {
            $base = self::htmlSnapshotSafe($name);
            if (in_array($base, $this->htmlSnapshotNames, true)) {
                Assert::fail("The HTML snapshot name '{$name}' is already used in this test. Give each call its own name.");
            }
            $this->htmlSnapshotNames[] = $base;
        } else {
            $base = self::htmlSnapshotSafe($this->name());
            if ($this->usesDataProvider()) {
                $base .= '.' . self::htmlSnapshotSafe((string) $this->dataName());
            }
            $this->htmlSnapshotCalls[$base] = ($this->htmlSnapshotCalls[$base] ?? 0) + 1;
            if ($this->htmlSnapshotCalls[$base] > 1) {
                $base .= '-' . $this->htmlSnapshotCalls[$base];
            }
        }

        return rtrim($this->htmlSnapshotDirectory(), '/') . '/' . self::htmlSnapshotSafe($class) . '/' . $base . '.html';
    }

    /** Anything but letters, digits, `_` and `-` becomes `_` (runs collapse); nothing left gives `_`. */
    private static function htmlSnapshotSafe(string $name): string
    {
        $safe = preg_replace('/[^A-Za-z0-9_-]+/', '_', $name);

        return $safe === null || $safe === '' ? '_' : $safe;
    }

    private static function htmlSnapshotDisplayPath(string $file): string
    {
        $cwd = getcwd();

        return $cwd !== false && str_starts_with($file, $cwd . '/') ? substr($file, strlen($cwd) + 1) : $file;
    }

    /** Set when non-empty and not `0` or `false`. */
    private static function htmlSnapshotEnvIsSet(string $variable): bool
    {
        $value = getenv($variable);

        return $value !== false && $value !== '' && $value !== '0' && strtolower($value) !== 'false';
    }
}
