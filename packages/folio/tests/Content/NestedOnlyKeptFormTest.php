<?php

declare(strict_types=1);

namespace Preflow\Folio\Tests\Content;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Preflow\Folio\Tests\Support\PublishingScaffold;
use Preflow\Testing\ChecksFrameBalance;

/**
 * A nested-only block stored in a field that does not offer it (since 0.96): Folio's edit form
 * saves the record with it again (the core's record check reads the stored copy by the record's
 * id), and refuses one the same save adds.
 */
final class NestedOnlyKeptFormTest extends TestCase
{
    use ChecksFrameBalance;

    use PublishingScaffold;

    private const string A = 'aaaaaaaaaaaaaaaa';
    private const string B = 'bbbbbbbbbbbbbbbb';

    protected function setUp(): void
    {
        $this->scaffoldPublishing();
        $this->write('config/blocks.php', "<?php\nreturn ['classes' => [\\Preflow\\Folio\\Tests\\Fixtures\\Blocks\\NestedOnlyNoteBlock::class]];\n");
        $this->writeModel('event', ['label' => 'Events', 'publishing' => false, 'fields' => [
            'name' => ['type' => 'string', 'validate' => ['required']],
            'sections' => ['type' => 'blocks'],
        ]]);
    }

    protected function tearDown(): void
    {
        $this->removeScaffold();
    }

    #[RunInSeparateProcess]
    public function test_folio_edit_form_keeps_a_stored_nested_only_block_and_refuses_a_new_one(): void
    {
        // Stored before the field stopped offering it (past the checks).
        $this->working('event', 'e1', ['name' => 'Fair', 'sections' => [['_uid' => self::A, '_block' => 'nested_note', 'text' => 'Kept']]]);

        $saved = $this->post('/folio/event/e1', ['name' => 'Fair again', 'sections' => ['_order' => [self::A], self::A => ['_block' => 'nested_note', 'text' => 'Kept']]]);

        $this->assertSame(302, $saved->getStatusCode(), 'the stored block is kept');
        $this->assertSame('Fair again', $this->stored('event', 'e1')->get('name'));

        $refused = $this->post('/folio/event/e1', ['name' => 'Fair', 'sections' => [
            '_order' => [self::A, self::B],
            self::A => ['_block' => 'nested_note', 'text' => 'Kept'],
            self::B => ['_block' => 'nested_note', 'text' => 'New'],
        ]]);

        $this->assertSame(422, $refused->getStatusCode(), 'a new one is refused');
        $this->assertStringContainsString('can only be placed inside a block that offers it.', html_entity_decode((string) $refused->getBody()));
        $this->assertCount(1, $this->stored('event', 'e1')->get('sections'), 'nothing saved');
    }
}
