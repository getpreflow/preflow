<?php

declare(strict_types=1);

namespace Preflow\Publishing\Tests;

use Preflow\Publishing\NoStaysPublished;
use Preflow\Publishing\StaysPublished;
use Preflow\Publishing\StaysPublishedInBulk;
use Preflow\Validation\Message;
use Preflow\Validation\ValidationException;

/**
 * Some records must stay on the site (0.102): an admin's settings, the page a type serves as its
 * home. StaysPublished names them (Folio binds its own; the default keeps nothing), and the
 * Publisher refuses to unpublish them on every path (the admin, an API, app code): nothing is
 * taken off the site, and the refusal says why.
 */
final class StaysPublishedTest extends PublishingAppTestCase
{
    public function test_by_default_every_record_may_be_unpublished(): void
    {
        $this->assertInstanceOf(NoStaysPublished::class, $this->app()->container()->get(StaysPublished::class));
        $this->publisher()->publish($this->working('post', 'p1', ['title' => ['en' => 'Home']]), null);

        $this->assertNull($this->publisher()->unpublishRefusal('post', 'p1'));
        $this->publisher()->unpublish('post', 'p1');
        $this->assertNull($this->publisher()->snapshot('post', 'p1'));
    }

    public function test_a_record_that_stays_published_is_not_unpublished_and_the_refusal_says_why(): void
    {
        $this->app()->container()->instance(StaysPublished::class, new class implements StaysPublished {
            public function why(string $type, string $id): ?Message
            {
                return $type === 'post' && $id === 'home' ? new Message('site.home_stays', [], null, 'The home page stays published.') : null;
            }
        });
        $p = $this->publisher();
        $p->publish($this->working('post', 'home', ['title' => ['en' => 'Home']]), null);
        $p->publish($this->working('post', 'about', ['title' => ['en' => 'About']]), null);

        $this->assertSame('site.home_stays', $p->unpublishRefusal('post', 'home')?->key);
        try {
            $p->unpublish('post', 'home');
            $this->fail('the home page was unpublished');
        } catch (ValidationException $e) {
            $this->assertSame(['_published' => ['The home page stays published.']], $e->errors());
        }
        $this->assertNotNull($p->snapshot('post', 'home'), 'still on the site');

        $p->unpublish('post', 'about');
        $this->assertNull($p->snapshot('post', 'about'), 'any other record goes as before');
    }

    public function test_the_refusals_of_a_list_come_from_one_ask_when_the_rules_answer_in_bulk(): void
    {
        $rules = new class implements StaysPublished, StaysPublishedInBulk {
            public int $single = 0;
            public int $bulk = 0;

            public function why(string $type, string $id): ?Message
            {
                $this->single++;

                return $this->whyAll($type, [$id])[$id] ?? null;
            }

            public function whyAll(string $type, array $ids): array
            {
                $this->bulk++;

                return in_array('home', $ids, true) ? ['home' => new Message('site.home_stays', [], null, 'The home page stays published.')] : [];
            }
        };
        $this->app()->container()->instance(StaysPublished::class, $rules);

        $refusals = $this->publisher()->unpublishRefusals('post', ['about', 'home', 'news']);

        $this->assertSame(['home'], array_keys($refusals));
        $this->assertSame('site.home_stays', $refusals['home']->key);
        $this->assertSame([0, 1], [$rules->single, $rules->bulk], 'one ask for the whole list');
    }

    public function test_without_bulk_answers_each_record_is_asked(): void
    {
        $this->app()->container()->instance(StaysPublished::class, new class implements StaysPublished {
            public function why(string $type, string $id): ?Message
            {
                return $id === 'home' ? new Message('site.home_stays') : null;
            }
        });

        $this->assertSame(['home'], array_keys($this->publisher()->unpublishRefusals('post', ['about', 'home'])));
        $this->assertSame([], $this->publisher()->unpublishRefusals('post', []));
    }
}
