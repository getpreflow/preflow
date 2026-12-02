<?php

declare(strict_types=1);

namespace Preflow\Folio\Tests\View;

use PHPUnit\Framework\TestCase;

/**
 * One class name, one component. When a second component reuses a class name, its rule comes
 * later in admin.css and silently restyles the first one (the asset panel's colour swatches
 * became the colour field's 24px boxes; the lists' active filter chips became the translations
 * toggle). Guard: a class has at most one top-level rule of its own (`.name {`), unless it is
 * listed here as a second rule for the same element, with what it adds.
 */
final class ClassNamesTest extends TestCase
{
    /** @var array<string, string> class => what its second rule adds to the same element */
    private const SECOND_RULE = [
        '.folio-asset-thumb' => 'the badge position for the same thumbnail',
        '.folio-auth-caret' => 'the sign-in ink layer, the same caret',
        '.folio-auth-line' => 'the sign-in ink layer, the same line',
        '.folio-auth-pattern' => 'the sign-in pattern placement, the same element',
        '.folio-block-toggle' => 'the block head layout, the same toggle',
        '.folio-editor' => 'centring in the redesign, the same editor',
        '.folio-locale-errors' => 'the error state of the same locale list',
        '.folio-matrix-row' => 'the row background, the same matrix row',
        '.folio-menu-hint' => 'the key hint in a menu item: the reset after the row menu, its type later, the same hint',
    ];

    public function test_a_class_has_one_rule_of_its_own_in_admin_css(): void
    {
        $css = (string) file_get_contents(__DIR__ . '/../../assets/admin.css');
        preg_match_all('/^(\.[a-z0-9-]+) \{/m', $css, $m);

        $counts = array_count_values($m[1]);
        $twice = array_keys(array_filter($counts, static fn (int $n): bool => $n > 1));
        sort($twice);

        $unlisted = array_values(array_diff($twice, array_keys(self::SECOND_RULE)));
        $this->assertSame([], $unlisted, 'a class name reused by another component: give the newer one its own name');

        foreach (array_keys(self::SECOND_RULE) as $class) {
            $this->assertSame(2, $counts[$class] ?? 0, $class . ' is listed as having a second rule: drop it from the list');
        }
    }
}
