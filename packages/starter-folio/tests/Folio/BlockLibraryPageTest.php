<?php

declare(strict_types=1);

namespace Tests\Folio;

use App\Seeds\DemoSeeder;
use PHPUnit\Framework\TestCase;
use Preflow\Blocks\BlockRegistry;
use Preflow\Data\DataManager;
use Preflow\Media\Image\ImageBackends;
use Tests\Support\StarterApp;

/**
 * The starter switches the block library on (config/blocks.php packages) and keeps its own hero
 * and text, which replace the library's. The demo seed adds the page /blocks with one of every
 * other library block, so a fresh install shows them on the site and in Folio's editor.
 */
final class BlockLibraryPageTest extends TestCase
{
    use StarterApp;

    protected function setUp(): void
    {
        $this->bootStarter();
    }

    protected function tearDown(): void
    {
        $this->removeStarter();
    }

    private function withImages(): bool
    {
        return ImageBackends::detect() !== null && ($_ENV['STARTER_NO_IMAGES'] ?? getenv('STARTER_NO_IMAGES')) !== '1';
    }

    /** @return list<string> the keys of the library's blocks the site neither replaces nor nests */
    private function libraryKeys(): array
    {
        $preflow = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/vendor/preflow/block-library/composer.json'), true, 512, JSON_THROW_ON_ERROR)['extra']['preflow'];
        $keys = [];
        foreach ([...$preflow['blocks'], ...$preflow['blocks-on-request']] as $class) {
            $block = (new \ReflectionClass($class))->getAttributes(\Preflow\Blocks\Block::class)[0]->newInstance();
            if (!$block->nested && !in_array($block->key, ['hero', 'text'], true)) {
                $keys[] = $block->key;
            }
        }

        return $keys;
    }

    public function test_blocks_page_renders_every_library_block(): void
    {
        $page = $this->get('/blocks');
        $page->assertOk();
        $html = $page->body();

        $images = $this->withImages();
        foreach ($this->libraryKeys() as $key) {
            if (!$images && in_array($key, ['image', 'gallery'], true)) {
                continue; // the seed leaves the image blocks out without an image library
            }
            $this->assertMatchesRegularExpression('/class="pf-' . str_replace('_', '-', $key) . '[ "]/', $html, $key . ' is on the page');
        }

        // The call to action with its second button, both kinds of divider, two questions.
        $this->assertSame(2, preg_match_all('/class="pf-call-to-action__button[^"]*"/', $html), 'both buttons');
        $this->assertStringContainsString('<hr class="pf-divider pf-divider--line', $html);
        $this->assertStringContainsString('class="pf-divider pf-divider--space pf-divider--l" aria-hidden="true"', $html);
        $this->assertSame(2, substr_count($html, '<details class="pf-faq__item"'));
        // One card with its own title, one that takes the linked news post's title and address.
        $this->assertStringContainsString('Built from blocks', $html);
        $this->assertMatchesRegularExpression('#<a class="pf-cards__link" href="/news/forty-jobs-and-counting">Forty jobs and counting</a>#', $html);
        $this->assertStringContainsString('<th scope="col">', $html);
        $this->assertStringContainsString('class="pf-columns pf-columns--1-1"', $html);
        if ($images) {
            $this->assertStringContainsString('data-pf-gallery ', $html, 'the gallery has its lightbox on');
            $this->assertSame(1, substr_count($html, 'The gallery block (preflow/block-library)'), 'the CSS once');
        }

        // An English site: the texts hold English only (a map with a language the site lacks would not render).
        $this->assertSame(['en'], array_keys($this->storedBlock('faq')['title']));
    }

    public function test_blocks_page_in_german_on_a_site_with_german(): void
    {
        file_put_contents($this->starterRoot . '/config/i18n.php', '<?php return ' . var_export([
            'default' => 'en',
            'available' => ['en', 'de'],
            'fallback' => 'en',
            'url_strategy' => 'prefix',
            'cookie' => false,
        ], true) . ';');
        $this->assertSame(0, $this->console('db:seed', '--class=DemoSeeder'));

        $this->assertSame(['en' => 'Questions', 'de' => 'Fragen'], $this->storedBlock('faq')['title']);
        $english = $this->get('/blocks');
        $english->assertOk();
        $english->assertSee('Hiring this season?');
        $english->assertSee('<h2 class="pf-faq__heading">Questions</h2>');
        $german = $this->get('/de/blocks');
        $german->assertOk();
        $german->assertSee('Sie stellen ein?');
        $german->assertSee('<h2 class="pf-faq__heading">Fragen</h2>');
        $german->assertSee('<th scope="col">Stellen</th>');
    }

    public function test_blocks_page_seo_text_follows_the_sites_default_locale(): void
    {
        file_put_contents($this->starterRoot . '/config/i18n.php', '<?php return ' . var_export([
            'default' => 'de',
            'available' => ['de', 'en'],
            'fallback' => 'de',
            'url_strategy' => 'prefix',
            'cookie' => false,
        ], true) . ';');
        $this->assertSame(0, $this->console('db:seed', '--class=DemoSeeder'));

        $record = $this->container()->get(DataManager::class)->findType('page', DemoSeeder::BLOCKS_PAGE);
        $this->assertNotNull($record);
        $seo = $record->get('_seo');
        $seo = is_string($seo) ? json_decode($seo, true) : $seo;
        $this->assertSame(['de'], array_keys((array) ($seo['description'] ?? [])), 'the description in the default language, which every page of the site falls back to');
    }

    /** @return array<string, mixed> the stored blocks page's first block of the kind */
    private function storedBlock(string $kind): array
    {
        $record = $this->container()->get(DataManager::class)->findType('page', DemoSeeder::BLOCKS_PAGE);
        $this->assertNotNull($record);
        $sections = $record->get('sections');
        $sections = is_string($sections) ? json_decode($sections, true) : $sections;
        foreach ((array) $sections as $block) {
            if (($block['_block'] ?? null) === $kind) {
                return $block;
            }
        }
        $this->fail('no ' . $kind . ' block on the blocks page');
    }

    public function test_starter_hero_replaces_the_librarys(): void
    {
        $replaced = $this->container()->get(BlockRegistry::class)->replaced();

        $this->assertSame(['site' => \App\Components\Blocks\Hero\Hero::class, 'package' => \Preflow\BlockLibrary\Hero\Hero::class], $replaced['hero'] ?? null);
        $this->assertSame(['site' => \App\Components\Blocks\Text\Text::class, 'package' => \Preflow\BlockLibrary\Text\Text::class], $replaced['text'] ?? null);
        $this->assertEqualsCanonicalizing(['hero', 'text'], array_keys($replaced), 'nothing else is replaced');

        // The home page's stored hero renders with the starter's template, not the library's.
        $home = $this->get('/');
        $home->assertOk();
        $home->assertSee('<h1>Preflow Jobs</h1>');
        $home->assertSee('class="hero__cta"');
        $home->assertNotSee('pf-hero');
    }

    public function test_block_picker_groups_the_library_blocks(): void
    {
        $cookies = ['Cookie' => $this->cookieHeader($this->signInStaff())];
        $form = $this->get('/folio/page/' . DemoSeeder::BLOCKS_PAGE . '/edit', $cookies);
        $form->assertOk();

        $offered = $this->offered($form->body());

        // The page's sections: the starter's blocks under "Sections", the library's by its groups.
        $sections = $offered['sections'] ?? [];
        // The site's groups first (in the order app/Components is read, which is the file system's),
        // then the library's in the order it states them (content, media, layout:
        // BlockRegistry::grouped()), although the starter replaces its first two blocks.
        $groups = array_keys($sections);
        $this->assertEqualsCanonicalizing(['Sections', 'Jobs', 'News'], array_slice($groups, 0, 3), (string) json_encode($sections));
        $this->assertSame(['Content', 'Media', 'Layout'], array_slice($groups, 3), (string) json_encode($sections));
        $this->assertEqualsCanonicalizing(['hero', 'text'], $sections['Sections']);
        $this->assertSame(['quote', 'quotes', 'call_to_action', 'cards', 'faq', 'icon_list', 'flip_cards'], $sections['Content']);
        $this->assertSame(['image', 'gallery', 'video', 'table'], $sections['Media']);
        $this->assertSame(['columns', 'divider', 'section'], $sections['Layout']);

        // A FAQ question, a card, an icon list's item and a flip card only inside their blocks.
        $nestedOnly = ['faq_item', 'card', 'icon_list_item', 'flip_card'];
        $nested = array_filter($offered, static fn (string $name): bool => $name !== 'sections', ARRAY_FILTER_USE_KEY);
        $only = [];
        foreach ($nested as $name => $groups) {
            $keys = array_merge(...array_values($groups));
            if (str_ends_with($name, '[items]') || str_ends_with($name, '[cards]')) {
                $field = substr($name, strrpos($name, '[') + 1, -1);
                $only[$field] = array_values(array_unique([...$only[$field] ?? [], ...$keys]));
                sort($only[$field]);
            } else {
                foreach ($nestedOnly as $key) {
                    $this->assertNotContains($key, $keys, $name);
                }
            }
        }
        ksort($only);
        $this->assertSame(['cards' => ['card', 'flip_card'], 'items' => ['faq_item', 'icon_list_item']], $only);
    }

    /**
     * The blocks each picker of the form offers: the field's name => its group's label => block keys.
     *
     * @return array<string, array<string, list<string>>>
     */
    private function offered(string $html): array
    {
        $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $offered = [];
        foreach ($document->querySelectorAll('[data-blocks-picker] button[hx-get]') as $button) {
            if (!preg_match('#/_blocks/([^/]+)/new\?(.*)$#', (string) $button->getAttribute('hx-get'), $match)) {
                continue;
            }
            parse_str($match[2], $query);
            $group = $button->closest('[data-blocks-group]')?->querySelector('.folio-blocks-group-label')?->textContent ?? '';
            $offered[(string) $query['name']][trim($group)][] = rawurldecode($match[1]);
        }

        return $offered;
    }
}
