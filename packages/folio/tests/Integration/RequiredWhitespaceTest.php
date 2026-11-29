<?php

declare(strict_types=1);

namespace Preflow\Folio\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Preflow\Folio\Tests\Support\StaffScaffold;
use Preflow\Testing\ChecksFrameBalance;

/** A required field filled with spaces only is as empty as one left blank, in Folio's form too. */
final class RequiredWhitespaceTest extends TestCase
{
    use ChecksFrameBalance;
    use StaffScaffold;

    protected function setUp(): void
    {
        $this->staffSite();
        $this->write('config/models/post.json', (string) json_encode([
            'key' => 'post', 'table' => 'post', 'storage' => 'json', 'id_field' => 'uuid', 'label' => 'Posts',
            'fields' => ['title' => ['type' => 'string', 'validate' => ['required']], 'body' => ['type' => 'richtext', 'validate' => ['required']]],
        ]));
        $this->flow = $this->app();
    }

    protected function tearDown(): void
    {
        $this->removeSite();
    }

    public function test_a_required_string_of_spaces_shows_the_required_message(): void
    {
        $this->makeStaff();
        $this->assertSame('/folio', $this->post('/folio/login', ['email' => 'ada@site.test', 'password' => self::PASSWORD])->getHeaderLine('Location'));

        foreach (['  ', "\u{00A0}\u{200B}"] as $blank) {
            $response = $this->post('/folio/post', ['title' => $blank, 'body' => '<p>x</p>']);
            $this->assertSame(422, $response->getStatusCode());
            $this->assertStringContainsString('This field is required.', (string) $response->getBody());
        }
    }

    public function test_a_required_rich_text_an_empty_editor_leaves_shows_the_required_message(): void
    {
        $this->makeStaff();
        $this->assertSame('/folio', $this->post('/folio/login', ['email' => 'ada@site.test', 'password' => self::PASSWORD])->getHeaderLine('Location'));

        foreach (['<div><br></div>', '<p></p>', '<p>&nbsp;</p>'] as $shell) {
            $response = $this->post('/folio/post', ['title' => 'A title', 'body' => $shell]);
            $this->assertSame(422, $response->getStatusCode(), $shell);
            $this->assertStringContainsString('This field is required.', (string) $response->getBody());
        }
    }
}
