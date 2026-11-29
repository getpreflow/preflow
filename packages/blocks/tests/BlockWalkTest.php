<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests;

use PHPUnit\Framework\TestCase;
use Preflow\Blocks\BlockDefinition;
use Preflow\Blocks\BlockRegistry;
use Preflow\Blocks\BlockWalk;
use Preflow\Blocks\Tests\Fixtures\Columns\Grid;
use Preflow\Blocks\Tests\Fixtures\Values\Card;

/**
 * BlockWalk: the one walk of block lists (nested blocks fields and the areas of an areas field
 * included) the uid checks and the kept hidden values go through.
 */
final class BlockWalkTest extends TestCase
{
    private const string A = 'aaaaaaaaaaaaaaaa';
    private const string B = 'bbbbbbbbbbbbbbbb';
    private const string C = 'cccccccccccccccc';
    private const string G = '9a9a9a9a9a9a9a9a';

    private static function registry(): BlockRegistry
    {
        return new BlockRegistry([Card::class, Grid::class]);
    }

    /** @param array<string, mixed> $values @return array<string, mixed> */
    private static function card(string $uid, array $values = []): array
    {
        return ['_uid' => $uid, '_block' => 'value_card', ...$values];
    }

    /** @return array<mixed> a card with a nested card, an entry that is no block, a grid with a card in its column */
    private static function list(): array
    {
        return [
            self::card(self::A, ['children' => [self::card(self::B)]]),
            'no block',
            ['_uid' => self::G, '_block' => 'grid', 'columns' => ['layout' => 'full', 'areas' => ['c1' => [self::card(self::C)]]]],
        ];
    }

    public function test_each_visits_every_block_pre_order_with_its_path(): void
    {
        $visited = [];
        BlockWalk::each(self::registry(), ['' => self::list()], static function (array $block, ?BlockDefinition $definition, string $at) use (&$visited): void {
            $visited[] = [$block['_uid'], $definition?->key, $at];
        }, 'sections');

        // The paths are the keys BlocksFieldValue refuses a doubled uid at ("<at>.<index>").
        $this->assertSame([
            [self::A, 'value_card', 'sections.0'],
            [self::B, 'value_card', 'sections.0.children.0'],
            [self::G, 'grid', 'sections.2'],
            [self::C, 'value_card', 'sections.2.columns.areas.c1.0'],
        ], $visited);
    }

    public function test_each_names_a_list_by_its_key(): void
    {
        $paths = [];
        BlockWalk::each(self::registry(), ['main' => [self::card(self::A)], 'side' => [self::card(self::B)]], static function (array $block, ?BlockDefinition $definition, string $at) use (&$paths): void {
            $paths[] = $at;
        }, '_areas');

        $this->assertSame(['_areas.main.0', '_areas.side.0'], $paths);
    }

    public function test_each_skips_non_array_entries(): void
    {
        $visited = [];
        BlockWalk::each(self::registry(), [['text', 3, null, self::card(self::A), ['_block' => 'unknown', 'children' => [self::card(self::B)]]]], static function (array $block, ?BlockDefinition $definition) use (&$visited): void {
            $visited[] = [$block['_uid'] ?? null, $definition?->key];
        });

        // A block no class declares is visited without a definition; its fields are not walked.
        $this->assertSame([[self::A, 'value_card'], [null, null]], $visited);
    }

    public function test_map_lets_the_visitor_act_before_and_after_children(): void
    {
        $log = [];
        $mapped = BlockWalk::map(self::registry(), self::list(), static function (array $block, ?BlockDefinition $definition, string $at, \Closure $children) use (&$log): array {
            $log[] = 'before:' . $block['_uid'];
            $block = $children($block);
            $log[] = 'after:' . $block['_uid'];
            $block['seen'] = $at;

            return $block;
        }, 'sections');

        $this->assertSame([
            'before:' . self::A, 'before:' . self::B, 'after:' . self::B, 'after:' . self::A,
            'before:' . self::G, 'before:' . self::C, 'after:' . self::C, 'after:' . self::G,
        ], $log);
        $this->assertSame('sections.0.children.0', $mapped[0]['children'][0]['seen'], 'a nested block replaced by what the visitor gives');
        $this->assertSame('sections.2.columns.areas.c1.0', $mapped[2]['columns']['areas']['c1'][0]['seen'], 'and one in the area of an areas field');
        $this->assertSame('full', $mapped[2]['columns']['layout']);
    }

    public function test_map_without_children_leaves_nested_lists_as_given(): void
    {
        $json = (string) json_encode([self::card(self::B)]);
        $mapped = BlockWalk::map(self::registry(), [self::card(self::A, ['children' => $json])], static fn (array $block): array => $block + ['seen' => true]);

        $this->assertSame($json, $mapped[0]['children']);
        $this->assertTrue($mapped[0]['seen']);
    }

    public function test_map_keeps_non_array_entries(): void
    {
        $mapped = BlockWalk::map(self::registry(), ['x' => 'text', 'y' => self::card(self::A), 'z' => null], static fn (array $block, ?BlockDefinition $definition, string $at, \Closure $children): array => $children($block) + ['seen' => $at]);

        $this->assertSame(['x' => 'text', 'y' => self::card(self::A) + ['seen' => 'y'], 'z' => null], $mapped);
    }
}
