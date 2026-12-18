<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests\Events;

use PHPUnit\Framework\TestCase;
use Preflow\Analytics\Events\EventRules;

/** What an event may be called and carry: the limits of goal 4, each refusal with its reason. */
final class EventRulesTest extends TestCase
{
    public function test_valid_events_pass(): void
    {
        $this->assertNull(EventRules::check('signup', []));
        $this->assertNull(EventRules::check('newsletter.sign-up_2', ['plan' => 'pro', 'step' => '']));
        $this->assertNull(EventRules::check(str_repeat('a', 64), array_fill_keys(['a', 'b', 'c', 'd', str_repeat('e', 32)], str_repeat('ü', 200))));
        $this->assertNull(EventRules::check('outbound', ['url' => 'example.org/'], script: true));
        $this->assertNull(EventRules::check('download', ['url' => 'example.test/a.pdf'], script: true));
    }

    public function test_names_outside_the_pattern_are_refused(): void
    {
        foreach (['', 'Sign Up', 'Signup', 'sign up', str_repeat('a', 65), 'größe', "signup\n"] as $name) {
            $this->assertSame('the name must be 1 to 64 of a-z, 0-9, _ . -', EventRules::check($name, []), var_export($name, true));
        }
    }

    public function test_outbound_and_download_are_reserved_for_the_script(): void
    {
        $this->assertSame('outbound and download are reserved for the page script', EventRules::check('outbound', []));
        $this->assertSame('outbound and download are reserved for the page script', EventRules::check('download', ['url' => 'x']));
    }

    public function test_properties_are_limited(): void
    {
        $this->assertSame('at most 5 properties', EventRules::check('signup', array_fill_keys(['a', 'b', 'c', 'd', 'e', 'f'], 'x')));
        foreach (['Plan', 'plan-name', '', str_repeat('k', 33), 'plän'] as $key) {
            $this->assertSame('property names must be 1 to 32 of a-z, 0-9, _', EventRules::check('signup', [$key => 'x']), $key);
        }
        $this->assertSame('property names must be 1 to 32 of a-z, 0-9, _', EventRules::check('signup', ['pro']), 'a list has number keys');
        foreach ([['a'], 5, null, true, 1.5] as $value) {
            $this->assertSame('property values must be strings', EventRules::check('signup', ['plan' => $value]), var_export($value, true));
        }
        $this->assertSame('property values must be at most 200 characters', EventRules::check('signup', ['plan' => str_repeat('x', 201)]));
        $this->assertSame('property values must be valid UTF-8', EventRules::check('signup', ['plan' => "\xff"]));
    }

    public function test_a_reason_never_quotes_the_name_key_or_value(): void
    {
        $secret = 'person@example.test';
        foreach ([
            EventRules::check($secret, []),
            EventRules::check('signup', [$secret => 'x']),
            EventRules::check('signup', ['email' => $secret . str_repeat('x', 200)]),
        ] as $reason) {
            $this->assertIsString($reason);
            $this->assertStringNotContainsString('person', $reason);
        }
    }
}
