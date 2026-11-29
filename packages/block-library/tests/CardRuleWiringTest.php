<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Tests;

use Preflow\BlockLibrary\BlockLibraryServiceProvider;
use Preflow\BlockLibrary\Tests\Fixtures\Layouts\Page;
use Preflow\BlockLibrary\Tests\Fixtures\Note\Note;
use Preflow\Blocks\BlockRegistry;
use Preflow\Blocks\BlocksServiceProvider;
use Preflow\Blocks\BlockValueChecks;
use Preflow\Data\DataManager;
use Preflow\Data\Records\RecordInput;
use Preflow\Fields\FieldsServiceProvider;
use Preflow\Media\MediaServiceProvider;
use Preflow\Validation\ValidationException;

/**
 * How the card's rule reaches the block value checks (BlockRuleSources, since 0.96): added in the
 * library's register(), read when the checks are first built, so the provider order does not
 * matter and a request that writes nothing builds neither the checks nor the block registry.
 */
final class CardRuleWiringTest extends BlockLibraryAppTestCase
{
    public function test_the_card_rule_and_the_page_areas_are_checked_with_the_library_listed_before_blocks(): void
    {
        $this->switchOn('true', [BlockLibraryServiceProvider::class, BlocksServiceProvider::class, FieldsServiceProvider::class, MediaServiceProvider::class]);
        $this->write('config/blocks.php', "<?php\nreturn ['classes' => [\\" . Note::class . "::class], 'layouts' => [\\" . Page::class . "::class], 'packages' => ['preflow/block-library' => true]];\n");
        $this->writeModel('landing', ['label' => 'Landings', 'fields' => ['title' => ['type' => 'string']], 'layouts' => ['allowed' => ['page'], 'default' => 'page']]);
        $data = $this->app()->container()->get(DataManager::class);
        $type = $data->getTypeRegistry()?->get('landing');
        $this->assertNotNull($type);
        $cards = ['_uid' => 'c1c1c1c1c1c1c1c1', '_block' => 'cards', 'cards' => [['_uid' => 'a1a1a1a1a1a1a1a1', '_block' => 'card', 'text' => 'No title, no link']]];

        try {
            $data->saveType($this->app()->container()->get(RecordInput::class)->create($type, ['uuid' => 'l1', 'title' => 'Landing', '_layout' => 'page', '_areas' => ['main' => [$cards]]]));
            $this->fail('a card without title or page was saved in a page area');
        } catch (ValidationException $e) {
            $this->assertSame(
                ['_areas.main.c1c1c1c1c1c1c1c1.cards.a1a1a1a1a1a1a1a1.title' => ['A card needs a title, or a link to a page whose title it shows.']],
                $e->errors(),
                'the area checked, the rule applied; its English outside a render too',
            );
        }
    }

    public function test_a_request_that_writes_nothing_builds_no_checks(): void
    {
        $this->switchOn();
        $container = $this->app()->container();

        $this->assertTrue($container->bound(BlockValueChecks::class));
        $this->assertFalse($container->resolved(BlockValueChecks::class), 'the card rule builds no value checks at boot');
        $this->assertFalse($container->resolved(BlockRegistry::class), 'nor the block registry');
    }
}
