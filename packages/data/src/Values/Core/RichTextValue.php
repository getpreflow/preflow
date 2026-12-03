<?php

declare(strict_types=1);

namespace Preflow\Data\Values\Core;

use Preflow\Data\Html\HtmlCleaner;
use Preflow\Data\Html\RichTextTidy;
use Preflow\Data\TypeFieldDefinition;
use Preflow\Data\Values\CleansOnWrite;
use Preflow\Data\Values\CoreValues;
use Preflow\Data\Values\DescribesShapes;
use Preflow\Data\Values\FieldValue;
use Preflow\Data\Values\ListsRichText;

/**
 * A "richtext" field's value: HTML, shape "rich_text". Cleaned on every step (HtmlCleaner): the
 * input to store, the stored value to output (whatever a driver holds, an import's included) and
 * every typed write (CleansOnWrite, through StoredCleaning). A string is cleaned, and so is each
 * string of a map (a translatable field's locales); any other value passes through unchanged.
 *
 * Since 0.102.2 the two write steps (toStored(), clean()) also tidy what an editor left
 * (Html\RichTextTidy: empty lines at the start and end, <div> paragraphs): cleaned, tidied, and
 * cleaned once more when the tidy changed something, so what is stored is always in the cleaner's
 * form and saving it again keeps its bytes. toOutput() does not tidy: stored text renders as
 * stored until it is saved again (`preflow richtext:check --fix` rewrites it at once). Rich text
 * in blocks is the exception: preflow/blocks cleans a block's values with clean() also on the
 * way to the template (CoreBlockTextCleaner), so it renders tidied.
 *
 * @since 0.93.0
 */
final class RichTextValue implements FieldValue, CleansOnWrite, DescribesShapes, ListsRichText
{
    /** @param \Closure(): HtmlCleaner $cleaner asked on each clean, so a binding made after boot counts */
    public function __construct(private readonly \Closure $cleaner)
    {
    }

    public function toStored(mixed $input, TypeFieldDefinition $field): mixed
    {
        return $this->tidied($input);
    }

    /** Cleaned HTML; null without a value and for anything else stored (a list, a number). */
    public function toOutput(mixed $stored, TypeFieldDefinition $field): ?string
    {
        return is_string($stored) ? $this->cleaned($stored) : null;
    }

    public function clean(mixed $value, TypeFieldDefinition $field): mixed
    {
        return $this->tidied($value);
    }

    /**
     * The value itself, at path "" (ListsRichText, since 0.102.1); [] for anything but a string.
     *
     * @return list<array{path: string, locale: ?string, html: string}>
     */
    public function richTexts(mixed $stored, TypeFieldDefinition $field): array
    {
        return is_string($stored) ? [['path' => '', 'locale' => null, 'html' => $stored]] : [];
    }

    public function shape(TypeFieldDefinition $field): string
    {
        return 'rich_text';
    }

    public function shapes(): array
    {
        return CoreValues::shapes('rich_text');
    }

    /** cleaned(), with each string also tidied (RichTextTidy) and cleaned again when the tidy changed it. */
    private function tidied(mixed $value): mixed
    {
        if (is_string($value)) {
            $clean = $this->cleaned($value);
            $tidy = RichTextTidy::tidy($clean);

            return $tidy === $clean ? $clean : $this->cleaned($tidy);
        }
        if (is_array($value)) {
            return array_map($this->tidied(...), $value);
        }

        return $value;
    }

    private function cleaned(mixed $value): mixed
    {
        if (is_string($value)) {
            return $value === '' ? '' : ($this->cleaner)()->clean($value);
        }
        if (is_array($value)) {
            // Every string at every depth: a locale value that is itself a list is cleaned too.
            return array_map($this->cleaned(...), $value);
        }

        return $value;
    }
}
