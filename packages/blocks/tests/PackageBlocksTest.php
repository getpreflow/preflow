<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests;

use Preflow\Blocks\BlockConfigException;
use Preflow\Blocks\BlockRegistry;
use Preflow\Blocks\Tests\Fixtures\Packages\GroupedArrange;
use Preflow\Blocks\Tests\Fixtures\Packages\GroupedPicture;
use Preflow\Blocks\Tests\Fixtures\Packages\GroupedQuote;
use Preflow\Blocks\Tests\Fixtures\Packages\GroupedText;
use Preflow\Blocks\Tests\Fixtures\Packages\LibraryColumns;
use Preflow\Blocks\Tests\Fixtures\Packages\LibraryFaq;
use Preflow\Blocks\Tests\Fixtures\Packages\LibraryFaqItem;
use Preflow\Blocks\Tests\Fixtures\Packages\LibraryGallery;
use Preflow\Blocks\Tests\Fixtures\Packages\LibraryHero;
use Preflow\Blocks\Tests\Fixtures\Packages\OtherHero;
use Preflow\Blocks\Tests\Fixtures\Packages\SiteGroupedText;
use Preflow\Blocks\Tests\Fixtures\Packages\SiteHero;
use Preflow\Blocks\Tests\Fixtures\Packages\SiteHeroAgain;

/**
 * A package's blocks a site asks for (0.95): composer.json extra.preflow.blocks-on-request are
 * registered only when config/blocks.php 'packages' lists the package; 'except' leaves single blocks
 * out (the always-on ones of extra.preflow.blocks too); a site block replaces a package block with
 * the same key, and the registry names each replacement (replaced()).
 */
final class PackageBlocksTest extends BlocksAppTestCase
{
    private const string LIBRARY = 'acme/library';

    protected function setUp(): void
    {
        parent::setUp();
        $this->write('vendor/composer/installed.json', (string) json_encode(['packages' => [self::library()]]));
    }

    public function test_on_request_blocks_stay_off_without_the_packages_entry(): void
    {
        $blocks = $this->registry();

        $this->assertNotNull($blocks->get('lib_columns'), 'always-on: installed is enough');
        $this->assertNull($blocks->get('hero'));
        $this->assertNull($blocks->get('gallery'));
        $this->assertNull($blocks->get('faq'));
    }

    public function test_packages_entry_switches_them_on(): void
    {
        $this->config("'packages' => ['" . self::LIBRARY . "' => true]");

        $this->assertSame(['banner', 'quote', 'lib_columns', 'hero', 'gallery', 'faq', 'faq_item'], array_keys($this->registry()->all()));
        $this->assertSame(LibraryHero::class, $this->registry()->get('hero')?->class);
        $this->assertSame([], $this->registry()->replaced());
    }

    public function test_except_switches_off_on_request_and_always_on_blocks(): void
    {
        $this->config("'packages' => ['" . self::LIBRARY . "' => ['except' => ['gallery', 'lib_columns']]]");

        $this->assertSame(['banner', 'quote', 'hero', 'faq', 'faq_item'], array_keys($this->registry()->all()));
    }

    public function test_a_package_that_is_not_installed_is_refused(): void
    {
        $this->config("'packages' => ['acme/blocks' => true]");

        $this->expectException(BlockConfigException::class);
        $this->expectExceptionMessage('config/blocks.php packages names "acme/blocks", which is not installed; composer require it, or remove the entry.');
        $this->registry();
    }

    public function test_an_except_key_the_package_has_no_block_for_is_refused(): void
    {
        $this->config("'packages' => ['" . self::LIBRARY . "' => ['except' => ['galery']]]");

        $this->expectException(BlockConfigException::class);
        $this->expectExceptionMessage('config/blocks.php packages "acme/library" except names "galery"; the package\'s blocks are: hero, gallery, faq, faq_item, lib_columns.');
        $this->registry();
    }

    /** @return iterable<string, array{string, string}> */
    public static function wrongValues(): iterable
    {
        $write = "write true to switch its blocks on, or ['except' => ['<block key>']] to leave some out.";
        yield 'false' => ["['acme/library' => false]", 'config/blocks.php packages "acme/library" is false; leave the entry out to keep its blocks off (its always-on ones stay on), or write true to switch them on, or [\'except\' => [\'<block key>\']] to leave some out.'];
        yield 'a string' => ["['acme/library' => 'yes']", 'config/blocks.php packages "acme/library" is "yes"; ' . $write];
        yield 'another key' => ["['acme/library' => ['only' => ['hero']]]", 'config/blocks.php packages "acme/library" is {"only":["hero"]}; ' . $write];
        yield 'except not a list of keys' => ["['acme/library' => ['except' => 'gallery']]", 'config/blocks.php packages "acme/library" is {"except":"gallery"}; ' . $write];
        yield 'a name without a value' => ["['acme/library']", 'config/blocks.php packages lists "acme/library" without a value; write \'acme/library\' => true.'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('wrongValues')]
    public function test_a_value_that_is_not_true_or_except_is_refused(string $packages, string $message): void
    {
        $this->config("'packages' => " . $packages);

        $this->expectException(BlockConfigException::class);
        $this->expectExceptionMessage($message);
        $this->registry();
    }

    public function test_packages_that_is_not_an_array_is_refused(): void
    {
        $this->config("'packages' => 'acme/library'");

        $this->expectException(BlockConfigException::class);
        $this->expectExceptionMessage("config/blocks.php 'packages' must be an array of package names, such as ['preflow/block-library' => true].");
        $this->registry();
    }

    public function test_on_request_classes_are_refused_like_extra_blocks(): void
    {
        $this->write('vendor/composer/installed.json', (string) json_encode(['packages' => [[
            'name' => 'acme/notes',
            'extra' => ['preflow' => ['blocks-on-request' => [\Preflow\Blocks\Tests\Fixtures\Package\NotABlock::class]]],
        ]]]));

        $this->expectException(BlockConfigException::class);
        $this->expectExceptionMessage('Package acme/notes: extra.preflow.blocks-on-request lists Preflow\Blocks\Tests\Fixtures\Package\NotABlock, which has no #[Preflow\Blocks\Block].');
        $this->registry();
    }

    public function test_site_block_replaces_package_block_and_is_listed(): void
    {
        $this->config("'classes' => [\\" . SiteHero::class . "::class], 'packages' => ['" . self::LIBRARY . "' => true]");
        $blocks = $this->registry();

        $this->assertSame(SiteHero::class, $blocks->get('hero')?->class, 'the site\'s class wins');
        $this->assertSame(['hero' => ['site' => SiteHero::class, 'package' => LibraryHero::class]], $blocks->replaced());
        $offered = array_merge(...array_values($blocks->grouped()));
        $this->assertSame(1, count(array_filter($offered, static fn ($b): bool => $b->key === 'hero')), 'the editor offers one hero');
        $this->assertSame($blocks->replaced(), BlockRegistry::fromArray($blocks->toArray())->replaced(), 'kept in the boot manifest\'s catalog');
    }

    public function test_a_replacement_is_kept_in_blocks_cache_and_switching_a_package_off_rebuilds_it(): void
    {
        $cache = $this->dir . '/storage/cache/blocks.cache';
        $discover = static fn (array $packages): BlockRegistry => BlockRegistry::discover([], '', [SiteHero::class], $cache, useCache: true, packageClasses: $packages);

        $discover([LibraryHero::class, LibraryGallery::class]);
        $cached = $discover([LibraryHero::class, LibraryGallery::class]);
        $this->assertSame(['hero' => ['site' => SiteHero::class, 'package' => LibraryHero::class]], $cached->replaced(), 'read from blocks.cache');

        $off = $discover([LibraryGallery::class]);
        $this->assertSame([], $off->replaced(), 'another set of package classes: built again');
        $this->assertSame(['gallery', 'hero'], array_keys($off->all()), 'package blocks before config/blocks.php \'classes\', as before');

        $asSite = BlockRegistry::discover([], '', [SiteHero::class, LibraryGallery::class], $cache, useCache: true);
        $this->assertSame(['hero', 'gallery'], array_keys($asSite->all()), 'the same classes as site classes: their origin is part of the signature');
    }

    public function test_two_site_blocks_with_one_key_still_fail(): void
    {
        $this->config("'classes' => [\\" . SiteHero::class . '::class, \\' . SiteHeroAgain::class . "::class], 'packages' => ['" . self::LIBRARY . "' => true]");

        $this->expectException(BlockConfigException::class);
        $this->expectExceptionMessage('Block key "hero" is declared by both ' . SiteHero::class . ' and ' . SiteHeroAgain::class . '.');
        $this->registry();
    }

    public function test_two_package_blocks_with_one_key_still_fail_with_a_site_block_too(): void
    {
        $this->write('vendor/composer/installed.json', (string) json_encode(['packages' => [
            self::library(),
            ['name' => 'acme/other', 'extra' => ['preflow' => ['blocks' => [OtherHero::class]]]],
        ]]));
        $this->config("'classes' => [\\" . SiteHero::class . "::class], 'packages' => ['" . self::LIBRARY . "' => true]");

        $this->expectException(BlockConfigException::class);
        $this->expectExceptionMessage('Block key "hero" is declared by both ' . LibraryHero::class . ' and ' . OtherHero::class . '.');
        $this->registry();
    }

    public function test_a_class_declared_by_two_packages_registers_once_in_the_first_package_s_order(): void
    {
        $second = ['name' => 'acme/second', 'extra' => ['preflow' => ['blocks' => [LibraryGallery::class, LibraryColumns::class]]]];
        $this->write('vendor/composer/installed.json', (string) json_encode(['packages' => [self::library(), $second]]));

        // The second package lists the library's gallery and columns again and leaves both out by
        // "except": the first package's switch decides, in the first package's order.
        $this->config("'packages' => ['" . self::LIBRARY . "' => true, 'acme/second' => ['except' => ['gallery', 'lib_columns']]]");
        $this->assertSame(['banner', 'quote', 'lib_columns', 'hero', 'gallery', 'faq', 'faq_item'], array_keys($this->fresh()->all()));

        // Without the "except" it is the same class: registered once, still in the first package's order.
        $this->config("'packages' => ['" . self::LIBRARY . "' => true, 'acme/second' => true]");
        $this->assertSame(['banner', 'quote', 'lib_columns', 'hero', 'gallery', 'faq', 'faq_item'], array_keys($this->fresh()->all()));

        // The first package's "except" decides too: a later package does not bring the block back.
        $this->config("'packages' => ['" . self::LIBRARY . "' => ['except' => ['gallery', 'lib_columns']], 'acme/second' => true]");
        $this->assertSame(['banner', 'quote', 'hero', 'faq', 'faq_item'], array_keys($this->fresh()->all()));
    }

    public function test_cache_signature_is_definition_5(): void
    {
        $class = SiteHero::class;
        $mtime = filemtime((string) (new \ReflectionClass($class))->getFileName());
        $signature = (new \ReflectionMethod(BlockRegistry::class, 'signature'))->invoke(null, [$class]);
        $this->assertSame(hash('xxh3', "definition:5|{$class}@{$mtime}"), $signature);

        // A cache written under definition:4 is rebuilt.
        $cache = $this->dir . '/storage/cache/blocks.cache';
        BlockRegistry::discover([], '', [$class], $cache, useCache: true);
        $stored = unserialize((string) file_get_contents($cache));
        $stored['signature'] = hash('xxh3', "definition:4|{$class}@{$mtime}");
        $stored['blocks'] = [];
        file_put_contents($cache, serialize($stored));
        $this->assertSame(['hero'], array_keys(BlockRegistry::discover([], '', [$class], $cache, useCache: true)->all()));
    }

    public function test_a_site_without_packages_config_registers_what_it_did(): void
    {
        $this->assertSame(['banner', 'quote', 'lib_columns'], array_keys($this->registry()->all()), 'no config/blocks.php: the always-on blocks, nothing else');

        $this->config("'classes' => [\\" . \Preflow\Blocks\Tests\Fixtures\ConfigCard::class . '::class]');
        $this->assertSame(['banner', 'quote', 'lib_columns', 'config_card'], array_keys($this->fresh()->all()), 'a config/blocks.php without packages: as before');
    }

    public function test_the_picker_offers_the_site_s_groups_then_each_package_s_in_its_stated_order(): void
    {
        $this->write('vendor/composer/installed.json', (string) json_encode(['packages' => [self::library(), self::grouped()]]));
        $this->config("'classes' => [\\" . SiteGroupedText::class . "::class], 'packages' => ['" . self::LIBRARY . "' => true, 'acme/grouped' => true]");
        $blocks = $this->registry();

        // The site's groups (its components and blocks, then config/blocks.php 'classes'), then each
        // package's in the order its blocks-on-request and blocks lists first name a block of the group:
        // Text before Pictures although the site replaced the package's first Text block.
        $order = ['Sections', 'Blocks', 'Site', 'Library', 'Text', 'Pictures', 'Arrange'];
        $this->assertSame($order, array_keys($blocks->grouped()));
        $this->assertSame(['g_quote'], array_map(static fn ($b): string => $b->key, $blocks->grouped()['Text']));
        $this->assertSame($order, array_keys(BlockRegistry::fromArray($blocks->toArray())->grouped()), 'kept in the boot manifest\'s catalog');
        $this->assertSame(['Site', 'Arrange'], array_keys(BlockRegistry::discover([], '', [SiteGroupedText::class], packageClasses: [GroupedArrange::class])->grouped()), 'a site class before a package class the registry got first');
    }

    public function test_the_group_order_is_kept_in_blocks_cache(): void
    {
        $cache = $this->dir . '/storage/cache/blocks.cache';
        $discover = static fn (): BlockRegistry => BlockRegistry::discover([], '', [SiteGroupedText::class], $cache, useCache: true, packageClasses: [GroupedArrange::class, GroupedPicture::class]);

        $discover();
        $this->assertSame(['Site', 'Arrange', 'Pictures'], array_keys($discover()->grouped()), 'read from blocks.cache');
    }

    /** @return array<string, mixed> the fixture library package's installed.json entry */
    private static function library(): array
    {
        return ['name' => self::LIBRARY, 'extra' => ['preflow' => [
            'blocks' => [LibraryColumns::class],
            'blocks-on-request' => [LibraryHero::class, LibraryGallery::class, LibraryFaq::class, LibraryFaqItem::class],
        ]]];
    }

    /** @return array<string, mixed> a fixture package whose blocks name three groups */
    private static function grouped(): array
    {
        return ['name' => 'acme/grouped', 'extra' => ['preflow' => [
            'blocks' => [GroupedArrange::class],
            'blocks-on-request' => [GroupedText::class, GroupedPicture::class, GroupedQuote::class],
        ]]];
    }

    private function config(string $entries): void
    {
        $this->write('config/blocks.php', "<?php\nreturn [" . $entries . "];\n");
    }

    private function registry(): BlockRegistry
    {
        return $this->app()->container()->get(BlockRegistry::class);
    }

    /** A registry of a new app on the same files (the test's first app keeps its registry). */
    private function fresh(): BlockRegistry
    {
        $app = \Preflow\Core\Application::create($this->dir);
        $app->boot();

        return $app->container()->get(BlockRegistry::class);
    }
}
