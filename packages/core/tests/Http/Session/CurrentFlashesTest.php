<?php

declare(strict_types=1);

namespace Preflow\Core\Tests\Http\Session;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Preflow\Core\Http\Session\CurrentFlashes;
use Preflow\Core\Http\Session\IsolatedSession;
use Preflow\Core\Http\Session\NativeSession;
use Preflow\Core\Http\Session\RenderSession;
use Preflow\Core\Http\Session\SessionInterface;
use Preflow\Testing\ChecksFrameBalance;

/**
 * The flashes set during this request (0.102): getFlash() reads the previous request's first (the
 * notice being shown now), so code that wants to know whether something in this request already
 * said "success" asks currentFlash(), which reads only this request's.
 */
final class CurrentFlashesTest extends TestCase
{
    use ChecksFrameBalance;

    #[RunInSeparateProcess]
    public function test_the_native_session_tells_this_requests_flash_from_the_last_ones(): void
    {
        $session = new NativeSession();
        $session->start();
        $this->assertFlashes($session);
    }

    public function test_the_isolated_session_does_too(): void
    {
        $session = new IsolatedSession();
        $session->start();
        $this->assertFlashes($session);
    }

    #[RunInSeparateProcess]
    public function test_the_render_session_asks_the_session_of_the_render(): void
    {
        $real = new NativeSession();
        $real->start();
        $this->assertFlashes(new RenderSession($real));
    }

    private function assertFlashes(SessionInterface $session): void
    {
        $this->assertInstanceOf(CurrentFlashes::class, $session);
        $session->flash('success', 'Saved.');
        $session->ageFlash(); // the next request: "Saved." is the previous request's

        $this->assertSame('Saved.', $session->getFlash('success'));
        $this->assertNull($session->currentFlash('success'), 'nothing said in this request');
        $this->assertSame('none', $session->currentFlash('success', 'none'));

        $session->flash('success', 'Invitation sent.');
        $this->assertSame('Invitation sent.', $session->currentFlash('success'));
    }
}
