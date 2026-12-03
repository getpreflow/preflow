<?php

declare(strict_types=1);

namespace Preflow\Folio\Content;

use Preflow\Blocks\Layouts\PageLayouts;
use Preflow\Blocks\Layouts\Placement;
use Preflow\Data\DataManager;
use Preflow\Data\DynamicRecord;
use Preflow\Data\Html\RichTextTidy;
use Preflow\Data\LocaleValue;
use Preflow\Data\TypeAction;
use Preflow\Data\TypeDefinition;
use Preflow\Folio\Field\AcceptsTranslatedTexts;
use Preflow\Folio\Field\FieldTypeRegistry;
use Preflow\Folio\Field\ReportsTranslatableTexts;
use Preflow\Folio\Field\Types\BlocksFieldType;
use Preflow\Publishing\PublishState;
use Preflow\Publishing\Publisher;
use Preflow\Publishing\RecordWriter;
use Preflow\Publishing\SaveOptions;
use Preflow\Publishing\VersionConflict;
use Preflow\Publishing\WriteKind;
use Preflow\I18n\Machine\Scope;
use Preflow\I18n\Machine\TextFormat;
use Preflow\I18n\Machine\TextSource;
use Preflow\I18n\Machine\TranslationSettings;
use Preflow\I18n\Machine\TranslationUnit;
use Preflow\I18n\Machine\WriteOutcome;
use Preflow\I18n\Machine\WriteOutcomeStatus;
use Preflow\Validation\Rules\Slug;
use Preflow\Validation\ValidationException;

/**
 * The records of one Folio type as a TextSource, so the core job runner can translate them.
 *
 * Units are the record's translatable texts (TranslationStatus::texts()), without the fields a
 * model opts out of with "ai": {"translate": false}; a page's area blocks among them (0.92,
 * "_areas.<area>.…", written back as a blocks field's). Writing goes the way of a manual save in the
 * target language: the texts are set (top-level fields as locale maps, structured fields through
 * AcceptsTranslatedTexts), stamped (TranslationStatus::stamp()) and marked as machine-made, then
 * saved through the RecordWriter as by someone who may not publish: the type's save hooks run
 * (#[BeforeSave], #[SaveRecord], #[AfterSave]; since 0.71). Publishing types get a working copy
 * saved with the version check (a save by someone else in between is a Conflict, never
 * overwritten) and never a publish; a pending "Publish at" is cancelled, so machine texts never go
 * live unreviewed. Types without publishing are checked and saved live (writesLive()), their
 * addresses following a translated slug. A refusal (a hook, the rules, the storage) skips the record.
 *
 * A run reads units, waits seconds to minutes for the model, then writes. A save made in that time
 * (an autosave of the edit form, another field, a person's own translation) is never overwritten
 * and never costs the run its translation: units() remembers the target texts it saw, and write()
 * starts from the record as it is now and leaves out any text that no longer is what units() saw
 * (leftAlone, the person's text wins). A text whose default text changed meanwhile is written but
 * stamped with the default text units() sent, so it shows as outdated. The version check of the
 * save only guards the moment between write()'s own read and its save; a save landing there makes
 * write() start over once from a fresh read, and a second one is a Conflict.
 * The memory lives in this instance, which TextSources keeps for the request a run step runs in.
 *
 * Machine translation is an adapter like the admin's edit form, not code: a type whose records
 * editors may not change (TypeDefinition::allows(TypeAction::Update) is false, "readonly": true) is
 * never offered (offers()), and a job queued before the type became read-only reads no units and
 * writes nothing (write() answers Skipped with the reason), so no text is sent to a model for it.
 */
final class FolioTextSource implements TextSource, \Preflow\I18n\Machine\WritesAs
{
    /** @var array<string, array<string, array<string, ?string>>> record id => locale => path => target text units() saw */
    private array $seen = [];

    /** @var array<string, array<string, array<string, string>>> record id => locale => path => default text units() sent */
    private array $sent = [];

    /** Times write() reads and saves again when a save lands between its read and its save. */
    private const int RACE_RETRIES = 1;

    public function __construct(
        private readonly string $typeKey,
        private readonly TypeCatalog $catalog,
        private readonly DataManager $dm,
        private readonly TranslationStatus $translations,
        private readonly FieldTypeRegistry $fieldTypes,
        private readonly ?Publisher $publisher,
        private readonly RecordLabeler $labeler,
        // Null without preflow/ai (a translator of the app's own): no per-field AI instructions (since 0.80.0).
        private readonly ?TranslationSettings $settings,
        private readonly RecordWriter $writer,
        private readonly ?FrontendResolver $frontend = null,
    ) {}

    public function collection(): string
    {
        return $this->typeKey;
    }

    public function label(): string
    {
        return $this->catalog->get($this->typeKey)?->label ?? $this->typeKey;
    }

    public function items(): array
    {
        return array_map(
            static fn (DynamicRecord $record): string => (string) $record->getId(),
            $this->dm->queryType($this->typeKey)->get()->items(),
        );
    }

    public function title(string $id): string
    {
        $record = $this->dm->findType($this->typeKey, $id);

        return $record === null ? $id : $this->labeler->label($record);
    }

    /**
     * Whether a type is offered for machine translation: it has something to translate
     * (TranslationStatus::translatable()) and editors may change its records.
     *
     * @since 0.78
     */
    public static function offers(TypeDefinition $def, TranslationStatus $translations): bool
    {
        return $def->allows(TypeAction::Update) && $translations->translatable($def);
    }

    public function units(string $id, string $to, Scope $scope): array
    {
        $def = $this->definition();
        if (!$def->allows(TypeAction::Update)) {
            return [];
        }
        $record = $this->dm->findType($this->typeKey, $id);
        if ($record === null || !$this->translatesInto($def, $to)) {
            return [];
        }

        $missing = $outdated = [];
        if ($scope === Scope::Needed) {
            $missing = array_flip(self::paths($this->translations->missing($def, $record, $to)));
            $outdated = array_flip(self::paths($this->translations->outdated($def, $record, $to)));
        }

        $from = $def->locales->default;
        $context = ['type' => $this->label(), 'record' => $this->labeler->label($record)];
        $revisions = null; // read once, and only when an outdated text has no stored source
        $units = [];
        $this->seen[$id][$to] = [];
        $this->sent[$id][$to] = [];
        foreach ($this->texts($def, $record) as $text) {
            $source = $text->in($from);
            if ($source === null) {
                continue;
            }
            $previous = null;
            if ($scope === Scope::Needed) {
                if (isset($outdated[$text->path])) {
                    $previous = $this->translations->previousSource($record, $to, $text->path)
                        ?? $this->sourceFromRevisions($def, $record, $to, $text->path, $revisions);
                } elseif (!isset($missing[$text->path])) {
                    continue;
                }
            }
            $field = self::topField($text->path);
            $this->seen[$id][$to][$text->path] = $text->in($to);
            $this->sent[$id][$to][$text->path] = $source;
            $units[] = new TranslationUnit(
                id: $text->path,
                label: $text->label,
                source: $source,
                to: $to,
                from: $from,
                format: TextFormat::tryFrom($text->format) ?? TextFormat::Plain,
                kind: $text->kind,
                previousSource: $previous,
                current: $text->in($to),
                context: $context,
                tuning: $this->settings?->unitTuning($this->typeKey, $field, $text->kind, $this->fieldAi($def, $field)),
                type: $this->typeKey,
            );
        }

        return $units;
    }

    public function write(string $id, string $to, array $texts): WriteOutcome
    {
        return $this->writeAs($id, $to, $texts, null);
    }

    /** write() saved on behalf of $by (who queued the run: the activity log's "by"). @since 0.77 */
    public function writeAs(string $id, string $to, array $texts, ?string $by): WriteOutcome
    {
        $def = $this->definition();
        if (!$def->allows(TypeAction::Update)) {
            return new WriteOutcome(WriteOutcomeStatus::Skipped, "\"{$this->typeKey}\" is read-only: its records are not translated here.");
        }
        if (!$this->translatesInto($def, $to)) {
            return new WriteOutcome(WriteOutcomeStatus::Skipped, "\"{$to}\" is not a language to translate into.");
        }

        // A save landing between the read and the save below: start over from a fresh read, once.
        for ($attempt = 0; ; $attempt++) {
            try {
                $outcome = $this->writeOnce($def, $id, $to, $texts, $by);
            } catch (VersionConflict $e) {
                if ($attempt < self::RACE_RETRIES) {
                    continue;
                }
                $hadDraftChanges = ($record = $this->dm->findType($this->typeKey, $id)) !== null
                    && $this->publisher?->state($record) === PublishState::Changed;

                return new WriteOutcome(WriteOutcomeStatus::Conflict, $e->getMessage(), $hadDraftChanges);
            }
            if ($outcome->status === WriteOutcomeStatus::Written) {
                unset($this->seen[$id][$to], $this->sent[$id][$to]);
            }

            return $outcome;
        }
    }

    /**
     * One read-and-save of write(): starts from the record as stored now and saves against the
     * version just read, so only a save landing in between conflicts.
     *
     * @param array<string, string> $texts
     * @throws VersionConflict when a save landed between this read and this save
     */
    private function writeOnce(TypeDefinition $def, string $id, string $to, array $texts, ?string $by = null): WriteOutcome
    {
        $record = $this->dm->findType($this->typeKey, $id);
        if ($record === null) {
            return new WriteOutcome(WriteOutcomeStatus::Skipped, "Record \"{$id}\" not found.");
        }

        // Only texts with a default-language text can be translated: nothing is written for the others.
        $from = $def->locales->default;
        $known = array_flip(self::paths(array_filter(
            $this->texts($def, $record),
            static fn (TranslatableText $t): bool => $t->in($from) !== null,
        )));
        $data = $record->toArray();
        $structured = [];
        $areaTexts = []; // area => path below it => text
        $expected = []; // path => the text that must be there after the write
        $seen = $this->seen[$id][$to] ?? [];
        $before = [];
        foreach ($this->texts($def, $record) as $text) {
            $before[$text->path] = $text->in($to);
        }
        $leftAlone = []; // changed since units() read it: the person's text wins
        // The fields the public address is built from take only a-z, digits and hyphens: a
        // translated address is made into one ("Über uns" → "ueber-uns"), or not written.
        $addressModes = $this->frontend?->routeFor($this->typeKey)?->addressModes() ?? [];
        foreach ($texts as $path => $text) {
            $path = (string) $path;
            if (!isset($known[$path]) || !is_string($text) || trim($text) === '') {
                continue;
            }
            if (array_key_exists($path, $seen) && $seen[$path] !== ($before[$path] ?? null)) {
                $leftAlone[] = $path;
                continue;
            }
            $field = self::topField($path);
            if ($field === PageLayouts::AREAS) {
                // A page's area (0.92): "_areas.<area>.<uid>.<field>…", written as a blocks field's texts.
                [$area, $rest] = explode('.', substr($path, strlen($field) + 1), 2) + [1 => ''];
                $areaTexts[$area][$rest] = $text;
                $expected[$path] = $text;
                continue;
            }
            if ($field === $path && isset($addressModes[$field])) {
                $text = Slug::clean($text, $addressModes[$field] === 'path');
                if ($text === '') {
                    continue;
                }
            }
            $config = $def->fields[$field]->config;
            $type = $this->fieldTypes->get($def->fields[$field]->type);
            if ($field === $path) {
                $map = LocaleValue::map($data[$field] ?? null, $def->locales);
                $map[$to] = $type->toStorage($type->normalizeInput($text, $config));
                $data[$field] = $map;
                $expected[$path] = (string) $map[$to];
            } elseif ($type instanceof AcceptsTranslatedTexts) {
                $structured[$field][substr($path, strlen($field) + 1)] = $text;
                $expected[$path] = $text;
            }
        }
        foreach ($structured as $field => $given) {
            $type = $this->fieldTypes->get($def->fields[$field]->type);
            \assert($type instanceof AcceptsTranslatedTexts);
            $data[$field] = $type->toStorage($type->withTranslatedTexts($type->fromStorage($data[$field] ?? null), $given, $to, $def->fields[$field]->config, $def->locales));
        }
        $blocks = $this->fieldTypes->has('blocks') ? $this->fieldTypes->get('blocks') : null;
        if ($areaTexts !== [] && $blocks instanceof BlocksFieldType) {
            $areas = Placement::areasOf($data[PageLayouts::AREAS] ?? null);
            foreach ($areaTexts as $area => $given) {
                if (isset($areas[$area])) {
                    $areas[$area] = $blocks->withTranslatedTexts($areas[$area], $given, $to, [], $def->locales);
                }
            }
            $data[PageLayouts::AREAS] = $areas;
        }
        // A path counts as written only when its text is really there afterwards: a field type that
        // reports a path but cannot accept it would otherwise get a human translation marked as machine-made.
        $candidate = DynamicRecord::fromArray($def, $data);
        $now = [];
        $html = [];
        foreach ($this->texts($def, $candidate) as $text) {
            $now[$text->path] = $text->in($to);
            $html[$text->path] = $text->format === 'html';
        }
        $written = [];
        foreach ($expected as $path => $text) {
            // Rich text is there as every write stores it: cleaned (0.93.0; a block's HTML given
            // with "<br>" or an apostrophe is written as "<br />" and "&#039;", 0.93.1) and tidied
            // (0.102.2: no empty first or last line, no <div> paragraphs). RichTextTidy::stored()
            // is that write step.
            if (isset($now[$path]) && (trim($now[$path]) === trim($text) || (($html[$path] ?? false) && trim($now[$path]) === trim(RichTextTidy::stored($this->dm->htmlCleaner(), $text))))) {
                $written[] = (string) $path;
            }
        }
        $leftMessage = $leftAlone === [] ? null : 'Changed since it was read, left alone: ' . implode(', ', $leftAlone) . '.';
        if ($written === []) {
            return $leftAlone === []
                ? new WriteOutcome(WriteOutcomeStatus::Skipped, 'No text to write.')
                : new WriteOutcome(WriteOutcomeStatus::Conflict, $leftMessage, false, $leftAlone);
        }

        $after = $this->translations->stamp($def, $record, $candidate, $to);
        $after = $this->translations->markMachine($def, $after, $to, $written);
        // A default text changed while the model worked: the translation is of the one sent, so
        // it is stamped with that one and shows as outdated instead of passing for current.
        $sent = array_intersect_key($this->sent[$id][$to] ?? [], array_flip($written));
        $current = [];
        foreach ($this->texts($def, $after) as $text) {
            $current[$text->path] = $text->in($from);
        }
        $sent = array_filter($sent, static fn (string $source, string $path): bool => trim($source) !== trim($current[$path] ?? ''), ARRAY_FILTER_USE_BOTH);
        if ($sent !== []) {
            $after = $this->translations->madeFrom($after, $to, $sent);
        }

        $live = $this->writesLive();
        $hadDraftChanges = !$live && $this->publisher?->state($record) === PublishState::Changed;
        // A working copy is checked against the version just read: what changed since units() read
        // the record is already taken care of above (texts left alone, kept fields), so only a save
        // landing from here on conflicts.
        try {
            $this->writer->save($after, new SaveOptions(by: $by, mayPublish: false, loadedVersion: $live ? null : (int) ($record->get('_version') ?? 0), kind: WriteKind::Translate));
        } catch (ValidationException $e) {
            return new WriteOutcome(WriteOutcomeStatus::Skipped, self::firstError($e), $hadDraftChanges);
        }

        return new WriteOutcome(WriteOutcomeStatus::Written, $leftMessage, $hadDraftChanges, $leftAlone);
    }

    public function writesLive(): bool
    {
        return !($this->publisher?->enabled($this->typeKey) ?? false);
    }

    private function definition(): TypeDefinition
    {
        $registry = $this->dm->getTypeRegistry() ?? throw new \LogicException('FolioTextSource needs a TypeRegistry.');

        return $registry->get($this->typeKey);
    }

    private function translatesInto(TypeDefinition $def, string $to): bool
    {
        return $def->locales->isMultilingual() && $to !== $def->locales->default && $def->locales->has($to);
    }

    /**
     * The record's translatable texts the model lets machines translate.
     *
     * @return list<TranslatableText>
     */
    private function texts(TypeDefinition $def, DynamicRecord $record): array
    {
        return array_values(array_filter(
            $this->translations->texts($def, $record),
            fn (TranslatableText $t): bool => ($this->fieldAi($def, self::topField($t->path))['translate'] ?? true) !== false
                && $this->canBeWritten($def, self::topField($t->path)),
        ));
    }

    /**
     * Whether a translation of a field's texts can be stored: a field type that reports texts
     * (ReportsTranslatableTexts) but cannot take translated ones back (AcceptsTranslatedTexts)
     * is left out, so no paid call is made for a text that could never be written.
     */
    private function canBeWritten(TypeDefinition $def, string $field): bool
    {
        if (!isset($def->fields[$field])) {
            return true;
        }
        $type = $this->fieldTypes->get($def->fields[$field]->type);

        return !$type instanceof ReportsTranslatableTexts || $type instanceof AcceptsTranslatedTexts;
    }

    /**
     * The default text an outdated translation was made from, for records stamped before sources
     * were stored: the newest published revision whose default text at $path has the stamped
     * fingerprint. Null without publishing or when no revision matches.
     *
     * @param array<int, array<string, TranslatableText>>|null $revisions texts by path per revision, filled on first use
     */
    private function sourceFromRevisions(TypeDefinition $def, DynamicRecord $record, string $to, string $path, ?array &$revisions): ?string
    {
        $stamped = $this->translations->stampedFingerprint($record, $to, $path);
        if ($stamped === null || $this->writesLive()) {
            return null;
        }
        if ($revisions === null) {
            $revisions = [];
            foreach ($this->publisher?->revisions($this->typeKey, (string) $record->getId()) ?? [] as $revision) {
                $byPath = [];
                foreach ($this->translations->texts($def, DynamicRecord::fromArray($def, $revision->data)) as $text) {
                    $byPath[$text->path] = $text;
                }
                $revisions[] = $byPath;
            }
        }

        foreach ($revisions as $byPath) {
            $default = isset($byPath[$path]) ? $byPath[$path]->in($def->locales->default) : null;
            if ($default !== null && $this->translations->fingerprint($default) === $stamped) {
                return $default;
            }
        }

        return null;
    }

    /** @return array<string, mixed> the field's "ai" config in the model JSON */
    private function fieldAi(TypeDefinition $def, string $field): array
    {
        $ai = isset($def->fields[$field]) ? ($def->fields[$field]->config['ai'] ?? []) : [];

        return is_array($ai) ? $ai : [];
    }

    private static function topField(string $path): string
    {
        return explode('.', $path, 2)[0];
    }

    /**
     * @param list<TranslatableText> $texts
     * @return list<string>
     */
    private static function paths(array $texts): array
    {
        return array_map(static fn (TranslatableText $t): string => $t->path, $texts);
    }

    private static function firstError(ValidationException $e): string
    {
        foreach ($e->errors() as $field => $messages) {
            return $field . ': ' . (is_array($messages) ? (string) reset($messages) : (string) $messages);
        }

        return $e->getMessage();
    }
}
