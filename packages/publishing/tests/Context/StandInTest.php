<?php

declare(strict_types=1);

namespace Preflow\Publishing\Tests\Context;

use Nyholm\Psr7\ServerRequest;
use Preflow\Core\Context\Contexts;
use Preflow\Core\Context\Purpose;
use Preflow\Core\Context\RenderContext;
use Preflow\Core\Context\SystemClock;
use Preflow\Data\DynamicRecord;
use Preflow\Publishing\LiveContent;
use Preflow\Publishing\Tests\PublishingAppTestCase;

/**
 * A preview's stand-in (RenderContext::standingIn()) answers LiveContent::find() for its type and
 * id, in published reads (the snapshots) as in working-copy reads, while the preview's context
 * runs; afterwards, and for another id, the published snapshot is read again.
 */
final class StandInTest extends PublishingAppTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Contexts::reset();
    }

    protected function tearDown(): void
    {
        Contexts::reset();
        parent::tearDown();
    }

    private function visit(): RenderContext
    {
        return RenderContext::fromRequest(new ServerRequest('GET', '/'), $this->app()->site(), new SystemClock());
    }

    private function title(string $id): ?string
    {
        return $this->app()->container()->get(LiveContent::class)->find('post', $id)?->get('title')['en'] ?? null;
    }

    private function draft(string $title): DynamicRecord
    {
        return DynamicRecord::fromArray($this->dm()->getTypeRegistry()->get('post'), ['uuid' => 'p1', 'title' => ['en' => $title]]);
    }

    public function test_a_stand_in_is_honoured_by_live_content_in_published_reads(): void
    {
        $this->publisher()->publish($this->working('post', 'p1', ['title' => ['en' => 'Published']]), null);
        $this->working('post', 'p1', ['title' => ['en' => 'Draft']]);
        $this->publisher()->publish($this->working('post', 'p2', ['title' => ['en' => 'Two']]), null);

        $preview = $this->visit()->capturing()->skippingWrites()->because(Purpose::Preview);
        Contexts::run($this->visit(), function () use ($preview): void {
            $this->assertSame('Published', $this->title('p1'));

            Contexts::within($preview->standingIn('post', 'p1', $this->draft('Unsaved')), function (): void {
                $this->assertSame('Unsaved', $this->title('p1'), 'a published read');
                $this->assertSame('Two', $this->title('p2'), 'another id reads its snapshot');
                $live = $this->app()->container()->get(LiveContent::class);
                $this->assertSame('Draft', $live->findWorkingCopy('post', 'p1')?->get('title')['en'] ?? null, 'a check before a write reads what was written');
            });
            Contexts::within($preview->workingCopies()->standingIn('post', 'p1', $this->draft('Unsaved')), function (): void {
                $this->assertSame('Unsaved', $this->title('p1'), 'a working-copy read');
            });

            $this->assertSame('Published', $this->title('p1'), 'the stretch ended');
        });
        Contexts::run($this->visit(), fn () => $this->assertSame('Published', $this->title('p1')));
        $this->assertSame('Published', $this->title('p1'), 'outside every render');
        $this->assertSame('Draft', $this->dm()->findType('post', 'p1')?->get('title')['en'] ?? null, 'nothing was written');
    }
}
