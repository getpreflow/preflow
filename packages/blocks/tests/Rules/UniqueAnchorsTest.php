<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Rules;

use Preflow\Blocks\BlockRegistry;
use Preflow\Blocks\Rules\UniqueAnchors;
use Preflow\Blocks\Tests\BlocksAppTestCase;
use Preflow\Blocks\Tests\Fixtures\Menu\MenuPart;
use Preflow\Blocks\Tests\Fixtures\Menu\MenuPlain;
use Preflow\Data\DataManager;
use Preflow\Data\DynamicRecord;
use Preflow\Data\Locales;
use Preflow\Data\TypeRegistry;
use Preflow\Validation\ValidationException;

/** @since 0.100.0 two sections of one blocks list never share an anchor: the later one is refused. */
final class UniqueAnchorsTest extends BlocksAppTestCase
{
    private const A = 'aaaaaaaaaaaaaaaa';
    private const B = 'bbbbbbbbbbbbbbbb';
    private const C = 'cccccccccccccccc';

    private static function rule(): UniqueAnchors
    {
        return new UniqueAnchors(new BlockRegistry([MenuPart::class, MenuPlain::class]));
    }

    private static function locales(): Locales
    {
        return new Locales(['de', 'en'], 'de');
    }

    /** @return array<string, mixed> */
    private static function part(string $uid, string $heading, string $hash = '', array $inner = []): array
    {
        return ['_uid' => $uid, '_block' => 'menu_part', 'heading' => $heading, 'hash' => $hash, 'inner' => $inner];
    }

    public function test_two_sections_titled_alike_refuse_the_second(): void
    {
        $problems = self::rule()->inList([self::part(self::A, 'Kontakt'), self::part(self::B, 'Kontakt')], self::locales(), 'sections.');

        $this->assertSame(['sections.' . self::B . '.hash'], array_keys($problems));
        $this->assertSame('validation.blocks.anchor_taken', $problems['sections.' . self::B . '.hash']->key);
        $this->assertSame('The anchor "kontakt" is already used by another section.', (string) $problems['sections.' . self::B . '.hash']);
    }

    public function test_a_stored_anchor_equal_to_a_title_slug_is_taken(): void
    {
        $problems = self::rule()->inList([self::part(self::A, 'Schreib uns', 'Kontakt'), self::part(self::B, 'Kontakt')], self::locales());

        $this->assertSame([self::B . '.hash'], array_keys($problems));
    }

    public function test_distinct_anchors_pass(): void
    {
        $this->assertSame([], self::rule()->inList([
            self::part(self::A, 'Kontakt'),
            self::part(self::B, 'Kontakt', 'kontakt-2'),
            self::part(self::C, ''),
            ['_uid' => 'dddddddddddddddd', '_block' => 'menu_plain', 'heading' => 'Kontakt'],
            ['_uid' => 'eeeeeeeeeeeeeeee', '_block' => 'gone', 'heading' => 'Kontakt'],
        ], self::locales()), 'two sections without title or anchor, a plain block and an unknown one are not compared');
    }

    public function test_nested_blocks_are_not_compared_with_the_top_level(): void
    {
        $this->assertSame([], self::rule()->inList([self::part(self::A, 'Kontakt', '', [self::part(self::B, 'Kontakt')])], self::locales()));

        // A nested list is one list of its own.
        $problems = self::rule()->inList([self::part(self::A, 'Kontakt', '', [self::part(self::B, 'Team'), self::part(self::C, 'Team')])], self::locales(), 'sections.');
        $this->assertSame(['sections.' . self::A . '.inner.' . self::C . '.hash'], array_keys($problems));
    }

    public function test_each_language_on_its_own(): void
    {
        $a = ['_uid' => self::A, '_block' => 'menu_part', 'heading' => ['de' => 'Kontakt', 'en' => 'Contact']];
        $b = ['_uid' => self::B, '_block' => 'menu_part', 'heading' => ['de' => 'Anfahrt', 'en' => 'Contact']];

        $this->assertSame([self::B . '.hash'], array_keys(self::rule()->inList([$a, $b], self::locales())), 'the same anchor in English');
    }

    public function test_a_save_is_refused_on_the_later_block(): void
    {
        $this->write('config/blocks.php', "<?php\nreturn ['classes' => [\\" . MenuPart::class . '::class, \\' . MenuPlain::class . "::class]];\n");
        $this->write('config/data.php', "<?php\nreturn ['drivers' => ['json' => ['driver' => \\Preflow\\Data\\Driver\\JsonFileDriver::class, 'path' => __DIR__ . '/../storage/data']], 'default' => 'json', 'models_path' => __DIR__ . '/models'];\n");
        $this->write('config/models/page.json', (string) json_encode([
            'key' => 'page', 'table' => 'page', 'storage' => 'json', 'id_field' => 'uuid',
            'fields' => ['sections' => ['type' => 'blocks']],
        ]));
        $data = $this->app()->container()->get(DataManager::class);
        $type = $this->app()->container()->get(TypeRegistry::class)->get('page');

        try {
            $data->saveType(DynamicRecord::fromArray($type, ['uuid' => 'p1', 'sections' => [self::part(self::A, 'Kontakt'), self::part(self::B, 'Kontakt')]]));
            $this->fail('two sections with one anchor were saved');
        } catch (ValidationException $e) {
            $this->assertSame(['sections.' . self::B . '.hash' => ['The anchor "kontakt" is already used by another section.']], $e->errors());
        }
        $this->assertNull($data->findType('page', 'p1'));

        $data->saveType(DynamicRecord::fromArray($type, ['uuid' => 'p1', 'sections' => [self::part(self::A, 'Kontakt'), self::part(self::B, 'Kontakt', 'kontakt-2')]]));
        $this->assertNotNull($data->findType('page', 'p1'), 'a fresh anchor saves');
    }
}
