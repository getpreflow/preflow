<?php

declare(strict_types=1);

namespace Preflow\Core\Tests\Context;

use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Preflow\Core\Context\Contexts;
use Preflow\Core\Context\Purpose;
use Preflow\Core\Context\RenderContext;
use Preflow\Core\Context\Site;
use Preflow\Core\Context\StandIns;
use Preflow\Core\Context\SystemClock;

/**
 * A preview context can carry stand-ins (RenderContext::standingIn()): for a type and an id, a
 * record to read instead of the stored one. Only a preview may carry them; they change the memo
 * key, are never the public default and are never serialized.
 */
final class StandInsTest extends TestCase
{
    protected function tearDown(): void
    {
        Contexts::reset();
    }

    private static function preview(): RenderContext
    {
        return RenderContext::fromRequest(new ServerRequest('GET', '/'), new Site('https://example.test', ['en'], 'en'), new SystemClock())
            ->asVisitor()->public()->workingCopies()->capturing()->skippingWrites()->because(Purpose::Preview);
    }

    public function test_a_preview_context_carries_a_stand_in_for_its_type_and_id_only(): void
    {
        $record = new \stdClass();
        $before = self::preview();
        $ctx = $before->standingIn('site', 'site', $record);

        $this->assertNull($before->get(StandIns::class), 'the context it was called on is left as it was');
        $this->assertSame($record, $ctx->get(StandIns::class)?->for('site', 'site'));
        $this->assertNull($ctx->get(StandIns::class)?->for('site', 'other'));
        $this->assertNull($ctx->get(StandIns::class)?->for('page', 'site'));

        $other = new \stdClass();
        $more = $ctx->standingIn('page', 'home', $other);
        $this->assertSame($record, $more->get(StandIns::class)?->for('site', 'site'), 'a second stand-in adds to the first');
        $this->assertSame($other, $more->get(StandIns::class)?->for('page', 'home'));
        $this->assertNull($ctx->get(StandIns::class)?->for('page', 'home'));

        $this->assertNull($ctx->without(StandIns::class)->get(StandIns::class));
    }

    public function test_a_stand_in_is_refused_outside_a_preview_purpose(): void
    {
        $visit = RenderContext::fromRequest(new ServerRequest('GET', '/'), new Site('https://example.test', ['en'], 'en'), new SystemClock());

        try {
            $visit->standingIn('site', 'site', new \stdClass());
            $this->fail('a visit carries no stand-in');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('Purpose::Preview', $e->getMessage());
        }

        $ctx = self::preview()->standingIn('site', 'site', new \stdClass());
        $this->expectException(\LogicException::class);
        $ctx->because(Purpose::Visit);
    }

    public function test_a_stand_in_facet_added_by_hand_is_refused_outside_a_preview_too(): void
    {
        $this->expectException(\LogicException::class);
        RenderContext::fromRequest(new ServerRequest('GET', '/'), new Site('https://example.test', ['en'], 'en'), new SystemClock())
            ->with(StandIns::of('site', 'site', new \stdClass()));
    }

    public function test_stand_ins_get_a_memo_key_of_their_own_and_are_not_the_public_default(): void
    {
        $preview = self::preview();
        $a = $preview->standingIn('site', 'site', new \stdClass());
        $b = $preview->standingIn('site', 'site', new \stdClass());

        $this->assertNotSame($preview->memoKey(), $a->memoKey());
        $this->assertNotSame($a->memoKey(), $b->memoKey(), 'two previews of the same record never share a memo');
        $this->assertStringContainsString('stand-ins:site/site#', $a->memoKey());
        $this->assertFalse($a->asVisitor()->public()->published()->isPublicDefault());
    }

    public function test_a_serialized_or_dumped_context_holds_no_stand_in_record(): void
    {
        $record = new \stdClass();
        $record->secret = 'unsaved value';
        $ctx = self::preview()->standingIn('site', 'site', $record);

        $serialized = serialize($ctx);
        $this->assertStringNotContainsString('unsaved value', $serialized);
        $this->assertStringContainsString(StandIns::class, $serialized, 'listed under omittedFacets');
        $this->assertNull(unserialize($serialized)->get(StandIns::class));
        $this->assertStringNotContainsString('unsaved value', (string) json_encode($ctx));
        $this->assertStringNotContainsString('unsaved value', print_r($ctx, true));
    }
}
