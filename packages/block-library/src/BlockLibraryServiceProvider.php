<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary;

use Preflow\BlockLibrary\Card\Card;
use Preflow\BlockLibrary\Card\TitleOrPage;
use Preflow\BlockLibrary\Section\Section;
use Preflow\Blocks\BlockConfigException;
use Preflow\Blocks\BlockDefinition;
use Preflow\Blocks\BlockFieldConfigSources;
use Preflow\Blocks\BlockRegistry;
use Preflow\Blocks\BlockRuleSources;
use Preflow\Blocks\BlocksConfig;
use Preflow\Blocks\BlocksServiceProvider;
use Preflow\Blocks\Layouts\AreaLayoutSet;
use Preflow\Blocks\Layouts\AreaLayoutSets;
use Preflow\Core\Application;
use Preflow\Core\Container\Container;
use Preflow\Core\Container\ServiceProvider;
use Preflow\Data\Locales;
use Preflow\Data\TypeFieldDefinition;
use Preflow\Fields\EmbedProviders;
use Preflow\Fields\RecordAddresses;
use Preflow\Fields\RecordsAsWritten;
use Preflow\I18n\Translator;
use Preflow\Media\ImageTag;

/**
 * The block library for a site: the column layout set "columns" (ColumnLayouts, from
 * config/blocks.php) that the columns block's areas field takes its layouts from, and the texts of
 * the group "block-library" (en, de, fr).
 *
 * Installing the package registers the columns block (composer.json extra.preflow.blocks); a site
 * lists this provider in config/providers.php itself, with or without Folio. Without it the block
 * registry refuses the columns block, naming the set no package registers.
 *
 * The starter blocks (text, quote, divider, …; extra.preflow.blocks-on-request, since 0.95) are
 * registered when the site switches the package on in config/blocks.php 'packages'. Their
 * templates use the functions of preflow/fields (link_href(), embed_player(), table_html()) and
 * preflow/media (media_image(), media_url()), so a site that switched them on without
 * FieldsServiceProvider or MediaServiceProvider is refused at boot (checkProviders()); a site with
 * the package installed but not switched on needs neither.
 *
 * Since 0.100 it reads the section block's background variants from config/blocks.php
 * 'section_backgrounds' (SectionBackgrounds, bound here) and fills the section's background select
 * with them through BlockFieldConfigSources, on every request, so a change shows without clearing a
 * cache (addSectionBackgrounds()).
 *
 * Since 0.96 it also gives the card's title its rule (Card\TitleOrPage, through BlockRuleSources): a write
 * refuses a card with neither a title nor a link to a page whose title it shows.
 *
 * @since 0.92.0
 */
final class BlockLibraryServiceProvider extends ServiceProvider
{
    /** The package's Composer name, as config/blocks.php 'packages' lists it. */
    public const string PACKAGE = 'preflow/block-library';

    /**
     * What the starter blocks need, by package: the provider a site adds and the service it binds
     * (the check looks for the binding, so it holds whichever provider or site bound it).
     */
    private const array NEEDS = [
        'preflow/fields' => ['provider' => \Preflow\Fields\FieldsServiceProvider::class, 'binds' => EmbedProviders::class],
        'preflow/media' => ['provider' => \Preflow\Media\MediaServiceProvider::class, 'binds' => ImageTag::class],
    ];

    public function register(Container $container): void
    {
        $app = $container->get(Application::class);

        // One instance, whoever binds it first (BlocksServiceProvider binds it the same way).
        if (!$container->bound(AreaLayoutSets::class)) {
            $container->instance(AreaLayoutSets::class, new AreaLayoutSets());
        }
        // Built on first use (the block registry's check of the areas field, the editor, a render).
        $container->get(AreaLayoutSets::class)->add(ColumnLayouts::SET, static function () use ($app): AreaLayoutSet {
            $config = $app->configFile('blocks');

            return ColumnLayouts::fromConfig(is_array($config) ? $config : []);
        });
        self::addCardRule($container);
        self::addSectionBackgrounds($container, $app);
    }

    public function boot(Container $container): void
    {
        $this->checkProviders($container);

        // Declared in composer.json (extra.preflow.translations); this covers apps whose Composer metadata doesn't list the package.
        if ($container->has(Translator::class)) {
            $container->get(Translator::class)->addDefaultsIfMissing('block-library', self::langPath(), 'public');
        }
    }

    /**
     * Refuses a site that switched the starter blocks on (config/blocks.php 'packages' names the
     * package, and one of its blocks-on-request is registered) without the providers their
     * templates need, naming each provider to add to config/providers.php and how to switch the
     * package off instead. Runs at boot, after every provider's register(): Folio registers both
     * providers itself, in any order. A site that did not switch the package on, or has both
     * providers, is not checked further (the block registry is not built for it here).
     *
     * @throws BlockConfigException
     * @since 0.95.0
     */
    public function checkProviders(Container $container): void
    {
        if (!$container->bound(BlocksConfig::class)) {
            return;
        }
        $config = $container->get(BlocksConfig::class);
        if (!$config instanceof BlocksConfig || !array_key_exists(self::PACKAGE, $config->packages)) {
            return;
        }
        $missing = array_filter(self::NEEDS, static fn (array $need): bool => !$container->bound($need['binds']));
        // Asked last: a site with both providers never builds the registry here.
        if ($missing === [] || !self::startersRegistered($container)) {
            return;
        }
        $providers = array_map(static fn (array $need): string => '\\' . $need['provider'] . '::class', $missing);

        throw new BlockConfigException(sprintf(
            'The blocks of %s are switched on (config/blocks.php packages) and need the template functions of %s; add %s to config/providers.php (a site with Folio has them already), or remove "%s" from config/blocks.php packages to switch them off.',
            self::PACKAGE,
            implode(' and ', array_keys($missing)),
            implode(' and ', $providers),
            self::PACKAGE,
        ));
    }

    /**
     * The card's rule (TitleOrPage) on its title, for every write the block value checks judge
     * (Folio's form, publishing, imports, seeds, REST), added to BlockRuleSources: asked on every
     * check, so a request that writes nothing builds nothing for it, and the order of the providers
     * does not matter. When a card is checked, the rule gets the site's RecordAddresses as written
     * (RecordsAsWritten::asWritten(): the working copies, whatever the request reads, so every
     * write path gives one verdict; the RecordAddresses as it is when it does not offer that) and
     * the default language of the locales the block values are checked in (the type's). For the
     * card class wherever the site registers it (switched on, or listed in config/blocks.php
     * 'classes'); a site block that replaces the card brings its own rules.
     *
     * @since 0.96.0
     */
    private static function addCardRule(Container $container): void
    {
        // One instance, whoever binds it first (BlocksServiceProvider binds it the same way).
        if (!$container->bound(BlockRuleSources::class)) {
            $container->instance(BlockRuleSources::class, new BlockRuleSources());
        }
        $container->get(BlockRuleSources::class)->add(static function (TypeFieldDefinition $field, BlockDefinition $block, Locales $locales) use ($container): array {
            if ($block->class !== Card::class || $field->name !== 'title') {
                return [];
            }
            $addresses = $container->bound(RecordAddresses::class) ? $container->get(RecordAddresses::class) : null;
            if ($addresses instanceof RecordsAsWritten) {
                $addresses = $addresses->asWritten();
            }

            return [new TitleOrPage($addresses instanceof RecordAddresses ? $addresses : null, $locales->default)];
        });
    }

    /**
     * The section block's background variants (SectionBackgrounds, from config/blocks.php
     * 'section_backgrounds', read once per request on first use) and the options of its background
     * select: "none" and the variants, filled in every time the block registry is made (built or
     * read from a cache). For the section class only: a site block that replaces it keeps its own
     * field.
     *
     * @since 0.100.0
     */
    private static function addSectionBackgrounds(Container $container, Application $app): void
    {
        $container->singleton(SectionBackgrounds::class, static function () use ($app): SectionBackgrounds {
            $config = $app->configFile('blocks');

            return SectionBackgrounds::fromConfig(is_array($config) ? $config : []);
        });
        // One instance, whoever binds it first (BlocksServiceProvider binds it the same way).
        if (!$container->bound(BlockFieldConfigSources::class)) {
            $container->instance(BlockFieldConfigSources::class, new BlockFieldConfigSources());
        }
        $container->get(BlockFieldConfigSources::class)->add(Section::KEY, 'background', static function (array $config, BlockDefinition $block) use ($container): array {
            if ($block->class !== Section::class) {
                return $config;
            }

            return ['options' => $container->get(SectionBackgrounds::class)->options()] + $config;
        });
    }

    /**
     * Whether a block this package offers on request (extra.preflow.blocks-on-request, as the
     * blocks package reads installed packages) is registered; a site block that replaces one, or
     * the always-on columns block, does not count.
     */
    private static function startersRegistered(Container $container): bool
    {
        $onRequest = array_filter(
            BlocksServiceProvider::packageClasses($container->get(Application::class), 'blocks-on-request'),
            static fn (string $class): bool => str_starts_with($class, __NAMESPACE__ . '\\'),
        );
        $registered = array_map(static fn (BlockDefinition $definition): string => $definition->class, $container->get(BlockRegistry::class)->all());

        return array_intersect($onRequest, $registered) !== [];
    }

    /** The package's lang directory (lang/{en,de,fr}/block-library.php). */
    public static function langPath(): string
    {
        return dirname(__DIR__) . '/lang';
    }
}
