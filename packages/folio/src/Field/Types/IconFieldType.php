<?php

declare(strict_types=1);

namespace Preflow\Folio\Field\Types;

use Preflow\Fields\Icons\IconSets;
use Preflow\Folio\Field\DisplaysInAdmin;
use Preflow\Folio\Field\FieldContext;
use Preflow\Folio\Field\FieldType;
use Preflow\Folio\FolioText;

/**
 * An icon of a set (0.100; the value, check and sets are preflow/fields': Icons\IconSets, ValidIcon,
 * config/icons.php). The editor is a search and a grid of radio buttons, "No icon" first, each icon
 * drawn with its name as the label. The radios are the control: without script they post the
 * choice as they are; fields.js only filters them as the editor types (the search shows with script
 * only). A stored name the set no longer has stays visible and checked, so a save keeps it until
 * someone chooses another (the core check then names it).
 *
 * Posted: {name} = the icon's name, '' for none. Stored: the name, null for none. The check is the
 * core's: rules() adds none.
 */
final class IconFieldType implements FieldType, DisplaysInAdmin, \Preflow\Folio\Field\UsesFieldKinds
{
    use \Preflow\Folio\Field\Types\CoreValue;

    /** @param \Closure(): IconSets $sets the app's icon sets (bound by preflow/fields) */
    public function __construct(
        private readonly \Closure $sets,
    ) {}

    public function key(): string
    {
        return 'icon';
    }

    /** The core value of this type (used without kinds, or when they hold none for the key). */
    protected function defaultValue(): \Preflow\Data\Values\FieldValue
    {
        return new \Preflow\Fields\Values\Field\IconValue();
    }

    public function renderEditor(FieldContext $ctx): string
    {
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $t = static fn (string $key, array $params = []): string => $e(FolioText::get('folio.fields.icon.' . $key, $params));
        $label = $ctx->label ?? ucfirst(str_replace('_', ' ', $ctx->name));
        $id = 'folio-iconpick-' . trim((string) preg_replace('/[^a-z0-9]+/i', '-', $ctx->name), '-');
        $hasError = $ctx->errors !== [];
        $current = is_string($ctx->value) ? trim($ctx->value) : '';
        $setName = is_string($ctx->config['set'] ?? null) ? $ctx->config['set'] : null;
        $sets = ($this->sets)();
        $set = $sets->get($setName);
        $names = $set?->names() ?? [];

        $locale = FolioText::locale();
        $choice = static function (string $value, string $text, string $glyph, bool $checked, string $words = '') use ($e, $ctx): string {
            return '<label class="folio-iconpick-choice" data-folio-icon-name="' . $e($value) . '"'
                . ($words !== '' ? ' data-folio-icon-words="' . $e($words) . '"' : '') . '>'
                . '<input type="radio" name="' . $e($ctx->name) . '" value="' . $e($value) . '"' . ($checked ? ' checked' : '') . '>'
                . '<span class="folio-iconpick-tile">' . $glyph . '</span>'
                . '<span class="folio-iconpick-name">' . $e($text) . '</span></label>';
        };

        $html = '<fieldset class="form-group folio-iconpick' . ($hasError ? ' has-error' : '') . '" data-folio-icon>' . "\n";
        $html .= '  <legend>' . $e($label) . ($ctx->required ? ' <span class="form-required">*</span>' : '') . '</legend>' . "\n";
        if ($names !== []) {
            $html .= '  <input type="search" id="' . $e($id) . '-search" class="folio-iconpick-search" data-folio-icon-search data-folio-no-edit'
                . ' placeholder="' . $t('search') . '" aria-label="' . $t('search_named', ['label' => $label]) . '" autocomplete="off" spellcheck="false">' . "\n";
        }
        $html .= '  <div class="folio-iconpick-choices">';
        $html .= $choice('', FolioText::get('folio.fields.icon.none'), '<span class="folio-iconpick-none" aria-hidden="true"></span>', $current === '');
        foreach ($names as $name) {
            $iconLabel = $sets->label($name, $setName, $locale);
            $html .= $choice($name, $iconLabel ?? $name, $sets->html($name, $setName, 'folio-iconpick-glyph'), $current === $name, $iconLabel !== null ? $iconLabel . ' ' . $name : '');
        }
        if ($current !== '' && !in_array($current, $names, true)) {
            $html .= $choice($current, FolioText::get('folio.fields.icon.missing', ['icon' => $current]), '<span class="folio-iconpick-none" aria-hidden="true"></span>', true);
        }
        $html .= "</div>\n";
        if ($names !== []) {
            $html .= '  <p class="folio-iconpick-empty" data-folio-icon-empty hidden>' . $t('no_match') . "</p>\n";
        }
        if ($set === null) {
            $html .= '  <small class="form-help">' . $t($setName !== null && $sets->names() !== [] ? 'unknown_set' : 'no_set', ['set' => (string) $setName]) . "</small>\n";
        }
        if ($ctx->help !== null && $ctx->help !== '') {
            $html .= '  <small class="form-help">' . $e($ctx->help) . '</small>' . "\n";
        }
        if ($hasError) {
            $html .= '  <div class="form-error">' . $e((string) $ctx->errors[0]) . '</div>' . "\n";
        }

        return $html . '</fieldset>';
    }

    /** The name trimmed; null for none (the core's IconValue). */
    public function normalizeInput(mixed $raw, array $config): mixed
    {
        return $this->stored($raw, $config);
    }

    public function toStorage(mixed $value): mixed
    {
        return $this->stored($value);
    }

    public function fromStorage(mixed $value): mixed
    {
        return $this->output($value);
    }

    /** The icon's inline SVG (class "pf-icon"), from the field's set; '' for none. */
    public function renderFrontend(mixed $value, array $config): string
    {
        return is_string($value) ? ($this->sets)()->html($value, is_string($config['set'] ?? null) ? $config['set'] : null) : '';
    }

    /**
     * The name, for a list cell or a read-only field (markup is stripped there).
     *
     * @param array<string, mixed> $config
     */
    public function renderAdmin(mixed $value, array $config): string
    {
        return htmlspecialchars(is_string($value) ? trim($value) : '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** None of its own: the core's check (ValidIcon, through FieldKinds::rules()) applies in Folio too. */
    public function rules(array $config): array
    {
        return [];
    }

    /** fields.js filters the icons as the editor types. */
    public function assets(): array
    {
        return ['fields.js'];
    }
}
