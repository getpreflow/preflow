<?php

declare(strict_types=1);

namespace Preflow\Publishing\Tests;

use Preflow\Publishing\NoStaysPublished;
use Preflow\Publishing\StaysPublished;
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
}
