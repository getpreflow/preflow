<?php

declare(strict_types=1);

namespace Preflow\Folio\Tests\Content;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Preflow\Blocks\BlockValueChecks;
use Preflow\Folio\Tests\Fixtures\RuleSources\LateRuleProvider;
use Preflow\Folio\Tests\Support\PublishingScaffold;
use Preflow\Testing\ChecksFrameBalance;

/**
 * A block field rule a provider listed after Folio adds in boot() (BlockRuleSources, since 0.96):
 * Folio has built the block value checks by then, and the rule still applies, in Folio's form
 * as on every write.
 */
final class LateRuleSourceTest extends TestCase
{
    use ChecksFrameBalance;

    use PublishingScaffold;

    private const string A = 'aaaaaaaaaaaaaaaa';

    protected function setUp(): void
    {
        $this->scaffoldPublishing();
        $this->write('config/providers.php', "<?php\nreturn [\\Preflow\\Folio\\FolioServiceProvider::class, \\" . LateRuleProvider::class . "::class];\n");
        $this->writeModel('event', ['label' => 'Events', 'publishing' => false, 'fields' => [
            'name' => ['type' => 'string'],
            'sections' => ['type' => 'blocks'],
        ]]);
    }

    protected function tearDown(): void
    {
        $this->removeScaffold();
    }

    #[RunInSeparateProcess]
    public function test_a_source_added_in_boot_after_folio_applies(): void
    {
        $this->assertTrue($this->app()->container()->resolved(BlockValueChecks::class), 'Folio built the checks at boot, before the provider added its source');
        $this->working('event', 'e1', ['name' => 'Fair']);

        $refused = $this->post('/folio/event/e1', ['name' => 'Fair', 'sections' => ['_order' => [self::A], self::A => ['_block' => 'link', 'label' => 'Go', 'url' => 'javascript:alert(1)']]]);

        $this->assertSame(422, $refused->getStatusCode());
        $this->assertStringContainsString('A link leads to a page, not to a script.', html_entity_decode((string) $refused->getBody(), ENT_QUOTES | ENT_HTML5));
        $this->assertNull($this->stored('event', 'e1')->get('sections'), 'nothing saved');

        $saved = $this->post('/folio/event/e1', ['name' => 'Fair', 'sections' => ['_order' => [self::A], self::A => ['_block' => 'link', 'label' => 'Go', 'url' => '/visit']]]);
        $this->assertSame(302, $saved->getStatusCode(), 'a page address is kept');
    }
}
