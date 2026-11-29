<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Tests;

use PHPUnit\Framework\TestCase;
use Preflow\BlockLibrary\Card\TitleOrPage;
use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/**
 * The texts of lang/{en,de,fr}/block-library.php: German and French have every key English has
 * (and no other), and every key a block of the package names (its label, group, description, each
 * field's label and help, each select option) has an English text, as has each rule's message. A block added later is covered
 * by being listed in composer.json.
 */
final class TranslationParityTest extends TestCase
{
    public function test_every_key_in_en_has_de_and_fr(): void
    {
        $en = self::keys(self::texts('en'));
        $this->assertNotSame([], $en);

        foreach (['de', 'fr'] as $locale) {
            $texts = self::keys(self::texts($locale));
            $this->assertSame([], array_values(array_diff(array_keys($en), array_keys($texts))), $locale . ' lacks these keys en has');
            $this->assertSame([], array_values(array_diff(array_keys($texts), array_keys($en))), $locale . ' has keys en does not');
            foreach ($texts as $key => $text) {
                $this->assertNotSame('', trim($text), $locale . ' ' . $key);
                $this->assertSame(self::params($en[$key]), self::params($text), $locale . ' ' . $key . ' keeps the :parameters');
            }
        }
    }

    public function test_every_key_a_block_names_has_an_english_text(): void
    {
        $en = self::keys(self::texts('en'));
        $named = [];
        foreach (self::blockClasses() as $class) {
            $reflection = new \ReflectionClass($class);
            $block = $reflection->getAttributes(Block::class)[0]->newInstance();
            array_push($named, $block->label, $block->group, (string) $block->description);
            foreach ($reflection->getProperties() as $property) {
                $field = ($property->getAttributes(BlockField::class)[0] ?? null)?->newInstance();
                if ($field === null) {
                    continue;
                }
                array_push($named, (string) $field->label, (string) $field->help);
                foreach ((array) ($field->config['options'] ?? []) as $option) {
                    // A label, or a {label, help} option's two texts.
                    array_push($named, ...array_map('strval', array_filter(is_array($option) ? array_values($option) : [$option], 'is_string')));
                }
            }
        }

        $keys = array_values(array_unique(array_filter($named, static fn (string $text): bool => str_starts_with($text, 'block-library.'))));
        $this->assertNotSame([], $keys);
        foreach ($keys as $key) {
            $this->assertArrayHasKey(substr($key, strlen('block-library.')), $en, $key . ' has no text in lang/en/block-library.php');
        }
        foreach (self::blockClasses() as $class) {
            $block = (new \ReflectionClass($class))->getAttributes(Block::class)[0]->newInstance();
            $this->assertStringStartsWith('block-library.', $block->label, $class . ': its label is a key of the package');
            $this->assertContains($block->group, ['block-library.groups.content', 'block-library.groups.media', 'block-library.groups.layout'], $class);
        }
    }

    public function test_every_rule_message_has_its_texts(): void
    {
        // A rule's message key is not named by a block's attributes: listed here, with its texts.
        $this->assertSame(
            [
                'en' => 'A card needs a title, or a link to a page whose title it shows.',
                'de' => 'Eine Karte braucht einen Titel oder einen Link auf eine Seite, deren Titel sie zeigt.',
                'fr' => 'Une carte a besoin d\'un titre, ou d\'un lien vers une page dont elle affiche le titre.',
            ],
            array_map(static fn (string $locale): ?string => self::keys(self::texts($locale))[substr(TitleOrPage::MESSAGE, strlen('block-library.'))] ?? null, ['en' => 'en', 'de' => 'de', 'fr' => 'fr']),
        );
    }

    /** @return list<class-string> extra.preflow.blocks and extra.preflow.blocks-on-request */
    private static function blockClasses(): array
    {
        $preflow = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.json'), true)['extra']['preflow'];

        return [...$preflow['blocks'], ...$preflow['blocks-on-request']];
    }

    /** @return array<mixed> */
    private static function texts(string $locale): array
    {
        return require dirname(__DIR__) . '/lang/' . $locale . '/block-library.php';
    }

    /**
     * @param array<mixed> $texts
     * @return array<string, string> dotted key => text
     */
    private static function keys(array $texts, string $prefix = ''): array
    {
        $keys = [];
        foreach ($texts as $key => $value) {
            $keys += is_array($value) ? self::keys($value, $prefix . $key . '.') : [$prefix . $key => (string) $value];
        }

        return $keys;
    }

    /** @return list<string> */
    private static function params(string $text): array
    {
        preg_match_all('/:[a-z_]+/', $text, $m);
        $params = $m[0];
        sort($params);

        return $params;
    }
}
