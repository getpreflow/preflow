<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Tests;

use PHPUnit\Framework\TestCase;
use Preflow\BlockLibrary\BlockStyles;
use Preflow\Blocks\Block;
use Preflow\Components\Component;

/**
 * The conventions every block of the package keeps, so a site restyles all of them the same way:
 * one folder per block with its PHP, Twig, Blade and CSS file (a nested, data-only block: its PHP
 * file only); CSS classes pf-<key> (with "-" for
 * "_"); the shared custom properties --pf-block-* (BlockStyles::SHARED) read with their one
 * default; a block's own properties --pf-<key>-*, each named in the file's opening comment; no
 * style attributes, no !important.
 */
final class BlockFilesTest extends TestCase
{
    /** @return array<string, array{class-string}> */
    public static function blocks(): array
    {
        $preflow = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.json'), true)['extra']['preflow'];
        $rows = [];
        foreach ([...$preflow['blocks'], ...$preflow['blocks-on-request']] as $class) {
            $rows[$class] = [$class];
        }

        return $rows;
    }

    /** @param class-string $class */
    #[\PHPUnit\Framework\Attributes\DataProvider('blocks')]
    public function test_block_keeps_the_conventions(string $class): void
    {
        $file = (string) (new \ReflectionClass($class))->getFileName();
        $base = substr($file, 0, -4);
        $key = (new \ReflectionClass($class))->getAttributes(Block::class)[0]->newInstance()->key;
        $name = 'pf-' . str_replace('_', '-', $key);

        $this->assertSame(basename(dirname($file)), basename($base), 'the folder is named as the class');
        if (!is_subclass_of($class, Component::class)) {
            // A nested, data-only block (#[Block(nested: true)], such as a FAQ item): its parent's
            // template renders it, so it has neither templates nor CSS of its own.
            foreach (['.twig', '.blade.php', '.css'] as $extension) {
                $this->assertFileDoesNotExist($base . $extension, $class . ' renders through its parent');
            }
            $this->assertTrue((new \ReflectionClass($class))->getAttributes(Block::class)[0]->newInstance()->nested, $class . ': a block without templates is offered only inside the block that renders it (nested: true)');

            return;
        }
        foreach (['.twig', '.blade.php', '.css'] as $extension) {
            $this->assertFileExists($base . $extension, 'one folder per block: ' . basename($base) . $extension);
        }

        $css = (string) file_get_contents($base . '.css');
        $this->assertStringStartsWith('/*', $css, 'the file opens with a comment naming its custom properties');
        $comment = substr($css, 0, (int) strpos($css, '*/'));
        // The rules only: what a comment shows as an example is not read.
        $css = (string) preg_replace('~/\*.*?\*/~s', '', $css);

        preg_match_all('/\.(pf-[a-z0-9_-]+)/', $css, $classes);
        foreach (array_unique($classes[1]) as $selector) {
            $this->assertMatchesRegularExpression('/^' . preg_quote($name, '/') . '(__|--|$)/', $selector, $class . ': CSS classes are ' . $name . ', ' . $name . '__part or ' . $name . '--variant');
        }

        $uses = self::varUses($css);
        preg_match_all('/(--pf-[a-z0-9-]+)\s*:/', $css, $defined);
        foreach ([...array_column($uses, 1), ...$defined[1]] as $property) {
            if (str_starts_with($property, '--pf-block-')) {
                $this->assertArrayHasKey($property, BlockStyles::SHARED, $class . ': ' . $property . ' is not one of the shared properties');
                continue;
            }
            $this->assertStringStartsWith('--' . $name . '-', $property, $class . ': its own properties are --' . $name . '-*');
            $this->assertStringContainsString($property, $comment, $class . ': ' . $property . ' is named in the opening comment');
        }
        foreach ($uses as $use) {
            if (isset(BlockStyles::SHARED[$use[1]])) {
                $this->assertSame(BlockStyles::SHARED[$use[1]], $use[2], $class . ': ' . $use[1] . ' read with its one default');
            }
        }
        $this->assertNotContains(true, array_map(static fn (string $property): bool => str_starts_with($property, '--pf-block-'), $defined[1]), 'a block reads the shared properties, it never sets them');

        $this->assertStringNotContainsString('!important', $css);
        foreach (['.twig', '.blade.php'] as $extension) {
            $this->assertStringNotContainsString('style=', (string) file_get_contents($base . $extension), 'no style attributes (CSP)');
        }
    }

    public function test_shared_properties_and_their_defaults(): void
    {
        $this->assertSame([
            '--pf-block-gap' => '1.5rem',
            '--pf-block-radius' => '0.5rem',
            '--pf-block-accent' => 'currentColor',
            '--pf-block-muted' => 'color-mix(in srgb, currentColor 60%, transparent)',
            '--pf-block-surface' => 'transparent',
            '--pf-block-border' => 'color-mix(in srgb, currentColor 20%, transparent)',
        ], BlockStyles::SHARED);
    }

    /**
     * Each var(--pf-…) of $css: [the whole var(), the property, its default ('' without one)], the
     * default read to its closing parenthesis (a default may hold color-mix(…) or calc(…)).
     *
     * @return list<array{string, string, string}>
     */
    private static function varUses(string $css): array
    {
        $uses = [];
        $offset = 0;
        while (preg_match('/var\(\s*(--pf-[a-z0-9-]+)\s*(,)?/', $css, $m, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $start = $m[0][1];
            $i = $start + strlen($m[0][0]);
            $depth = 1;
            $from = $i;
            for (; $i < strlen($css) && $depth > 0; $i++) {
                $depth += $css[$i] === '(' ? 1 : ($css[$i] === ')' ? -1 : 0);
            }
            $default = isset($m[2]) ? trim(substr($css, $from, $i - 1 - $from)) : '';
            $uses[] = [substr($css, $start, $i - $start), $m[1][0], $default];
            $offset = $from;
        }

        return $uses;
    }
}
