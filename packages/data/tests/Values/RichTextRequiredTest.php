<?php

declare(strict_types=1);

namespace Preflow\Data\Tests\Values;

use PHPUnit\Framework\TestCase;
use Preflow\Data\FieldKinds;
use Preflow\Data\Html\HtmlCleaner;
use Preflow\Data\TypeFieldDefinition;
use Preflow\Data\Values\CoreValues;
use Preflow\Validation\RuleFactory;
use Preflow\Validation\Validator;

/** A required richtext field refuses what an empty editor leaves, through the rules its kind adds (0.96). */
final class RichTextRequiredTest extends TestCase
{
    private function errors(TypeFieldDefinition $field, mixed $value): array
    {
        $kinds = new FieldKinds();
        CoreValues::register($kinds, static fn (): HtmlCleaner => throw new \LogicException('not cleaned here'));
        $rules = [$field->name => [...$field->validate, ...$kinds->rulesOf($field)]];

        return (new Validator(new RuleFactory(), $rules, [$field->name => $value]))->validate()->fieldErrors($field->name);
    }

    public function test_a_required_rich_text_refuses_blank_html_with_the_required_message(): void
    {
        $field = new TypeFieldDefinition('body', 'richtext', validate: ['required']);
        foreach (['', '<p></p>', '<div><br></div>', '<p>&nbsp;</p>', null] as $blank) {
            $this->assertSame(['This field is required.'], $this->errors($field, $blank), var_export($blank, true));
        }
        $this->assertSame([], $this->errors($field, '<p>Hi</p>'));
        $this->assertSame([], $this->errors($field, '<p><img src="x" alt=""></p>'));
    }

    public function test_an_optional_rich_text_may_be_blank_html(): void
    {
        $this->assertSame([], $this->errors(new TypeFieldDefinition('body', 'richtext'), '<p></p>'));
    }
}
