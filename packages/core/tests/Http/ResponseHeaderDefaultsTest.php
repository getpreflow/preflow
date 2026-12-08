<?php

declare(strict_types=1);

namespace Preflow\Core\Tests\Http;

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Preflow\Core\Context\Contexts;
use Preflow\Core\Context\RenderContext;
use Preflow\Core\Context\Site;
use Preflow\Core\Context\SystemClock;
use Preflow\Core\Http\LocaleUrls;
use Preflow\Core\Http\ResponseHeaderDefaults;
use Preflow\Testing\ChecksFrameBalance;

final class ResponseHeaderDefaultsTest extends TestCase
{
    use ChecksFrameBalance;

    protected function tearDown(): void
    {
        Contexts::reset();
    }

    public function test_only_names_the_response_lacks_are_added_and_applying_empties_them(): void
    {
        $defaults = new ResponseHeaderDefaults();
        $defaults->set('Cache-Control', ['no-store, no-cache, must-revalidate']);
        $defaults->set('Pragma', ['no-cache']);
        $this->assertSame(['Cache-Control' => ['no-store, no-cache, must-revalidate'], 'Pragma' => ['no-cache']], $defaults->all());

        $response = $defaults->applyTo((new Response(200))->withHeader('cache-control', 'private, max-age=60'));

        $this->assertSame(['private, max-age=60'], $response->getHeader('Cache-Control'), 'the response\'s own wins, whatever its case');
        $this->assertSame(['no-cache'], $response->getHeader('Pragma'));
        $this->assertSame([], $defaults->all());
        $this->assertFalse($defaults->applyTo(new Response(200))->hasHeader('Pragma'), 'applied once');
    }

    public function test_each_frame_has_its_own(): void
    {
        $defaults = ResponseHeaderDefaults::ofCurrentFrame();

        $inner = Contexts::run(self::ctx(), static function () use ($defaults): array {
            $defaults->set('Pragma', ['no-cache']);
            $inner = Contexts::run(self::ctx(), static fn (): array => $defaults->all());

            return [$inner, $defaults->all()];
        });

        $this->assertSame([[], ['Pragma' => ['no-cache']]], $inner, 'a nested frame sees none of its caller\'s');
        $this->assertSame([], Contexts::run(self::ctx(), static fn (): array => $defaults->all()), 'a closed frame\'s are gone');
    }

    private static function ctx(): RenderContext
    {
        return RenderContext::fromRequest(new ServerRequest('GET', 'https://example.test/'), new Site('https://example.test', ['en'], 'en', new LocaleUrls(['en'], 'en')), new SystemClock());
    }
}
