<?php

declare(strict_types=1);

namespace Preflow\Data\Tests;

use PHPUnit\Framework\TestCase;
use Preflow\Data\DynamicRecord;
use Preflow\Data\Locales;
use Preflow\Data\TypeRegistry;

final class LocalizedRecordTest extends TestCase
{
    private string $models;

    protected function setUp(): void
    {
        $this->models = sys_get_temp_dir() . '/lr_models_' . bin2hex(random_bytes(4));
        mkdir($this->models, 0777, true);
        file_put_contents($this->models . '/page.json', json_encode([
            'key' => 'page', 'table' => 'page', 'storage' => 'json', 'id_field' => 'uuid',
            'fields' => [
                'title' => ['type' => 'string', 'translatable' => true],
                'status' => ['type' => 'string'],
            ],
        ]));
    }

    protected function tearDown(): void
    {
        @unlink($this->models . '/page.json');
        @rmdir($this->models);
    }

    private function record(Locales $locales, array $data): DynamicRecord
    {
        return DynamicRecord::fromArray((new TypeRegistry($this->models, $locales))->get('page'), $data);
    }

    public function test_translatable_flag_is_parsed_and_not_config(): void
    {
        $type = (new TypeRegistry($this->models, new Locales(['en', 'de'], 'en')))->get('page');

        $this->assertTrue($type->fields['title']->translatable);
        $this->assertArrayNotHasKey('translatable', $type->fields['title']->config);
        $this->assertSame(['title'], $type->translatableFields());
    }

    public function test_single_locale_type_has_no_translatable_fields(): void
    {
        $type = (new TypeRegistry($this->models))->get('page');

        $this->assertSame([], $type->translatableFields());
        $this->assertFalse($type->locales->isMultilingual());
    }

    public function test_localized_values_and_fallback_flags(): void
    {
        $record = $this->record(new Locales(['en', 'de'], 'en'), [
            'uuid' => '1', 'title' => ['en' => 'About', 'de' => ''], 'status' => 'published',
        ]);

        $de = $record->localized('de');

        $this->assertSame('de', $de->locale());
        $this->assertSame('About', $de->get('title'));
        $this->assertTrue($de->isFallback('title'));
        $this->assertFalse($de->isFallback('status'));
        $this->assertSame(['uuid' => '1', 'title' => 'About', 'status' => 'published'], $de->toArray());
        $this->assertSame($record, $de->record());
    }

    public function test_localized_record_shared_field_reads_map_default(): void
    {
        $record = $this->record(new Locales(['en', 'de'], 'en'), [
            'uuid' => '1', 'title' => 'T', 'status' => ['en' => 'published', 'de' => 'x'],
        ]);

        $this->assertSame('published', $record->localized('de')->get('status'));
    }

    public function test_non_translatable_map_with_unknown_locale_reads_as_stored(): void
    {
        // Strict locale maps (0.96): only an object whose keys are all configured locales is a map.
        $locales = new Locales(['en'], 'en');

        $this->assertSame(['en' => 1, 'xx' => 2], $this->record($locales, ['uuid' => '1', 'status' => ['en' => 1, 'xx' => 2]])->localized('en')->get('status'), 'xx is no configured locale: read as stored');
        $this->assertSame(1, $this->record($locales, ['uuid' => '1', 'status' => ['en' => 1]])->localized('en')->get('status'), 'a map of configured locales reads its default entry');
        $this->assertSame(1, $this->record($locales, ['uuid' => '1', 'status' => '{"en":1}'])->localized('en')->get('status'), 'also as JSON text (SQL drivers)');
        $this->assertSame('{"en":1,"xx":2}', $this->record($locales, ['uuid' => '1', 'status' => '{"en":1,"xx":2}'])->localized('en')->get('status'), 'JSON text that is no strict map stays as stored');
    }

    public function test_translatable_field_on_a_one_language_site_keeps_a_dropped_locale_in_its_map(): void
    {
        // A field declared translatable on a site that dropped "fr": its stored map still reads as one
        // (the lenient reading), its default locale's entry.
        $locales = new Locales(['en'], 'en');

        $this->assertSame('A', $this->record($locales, ['uuid' => '1', 'title' => ['en' => 'A', 'fr' => 'B']])->localized('en')->get('title'));
        $this->assertSame('A', $this->record($locales, ['uuid' => '1', 'title' => '{"en":"A","fr":"B"}'])->localized('en')->get('title'), 'also as JSON text (SQL drivers)');
    }

    public function test_available_locales_defaults_and_filters(): void
    {
        $locales = new Locales(['en', 'de'], 'en');

        $this->assertSame(['en'], $this->record($locales, ['uuid' => '1'])->availableLocales());
        $this->assertSame(['en', 'de'], $this->record($locales, ['uuid' => '1', '_locales' => ['de', 'xx']])->availableLocales());
    }

    public function test_available_locales_reads_json_list_from_sql(): void
    {
        $locales = new Locales(['en', 'de'], 'en');

        $this->assertSame(['en', 'de'], $this->record($locales, ['uuid' => '1', '_locales' => '["en","de"]'])->availableLocales());
    }

    public function test_a_record_without_locales_is_visible_in_the_default_language_only(): void
    {
        $locales = new Locales(['en', 'de'], 'en');

        $this->assertTrue($this->record($locales, ['uuid' => '1'])->isVisibleIn('en'));
        $this->assertFalse($this->record($locales, ['uuid' => '1'])->isVisibleIn('de'));
        $this->assertTrue($this->record($locales, ['uuid' => '1', '_locales' => ['de']])->isVisibleIn('de'));
    }
}
