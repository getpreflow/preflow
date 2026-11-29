<?php

declare(strict_types=1);

namespace Preflow\Validation;

use Preflow\I18n\Translator;

/**
 * A rule's failure as a translation key ("validation.required") with its parameters. As a
 * string it is the English text of lang/en/validation.php, exactly the message a validator
 * without a translator gives; text() gives it in a translator's language, falling back to
 * that English text where the translator has no text for the key.
 *
 * With a count (since 0.92.1) the text is chosen by it, as Translator::choice() chooses: a text
 * "One block.|:max blocks." gives its first form for 1 and its second otherwise, and the
 * "{1} …|[2,4] …|[5,*] …" forms of PluralResolver work too. A text with one form stays as it is.
 *
 * A key of another group (a package's own rule, "block-library.card.needs_title") gives its English
 * as $englishText (since 0.96.0), so a validator without a translator (a write outside every render)
 * still names what was wrong instead of showing the key.
 */
final readonly class Message implements \Stringable
{
    /** The rules' own texts, the English of this package. */
    public const string LANG_PATH = __DIR__ . '/../lang';

    /**
     * @param array<string, string> $params :name => value
     * @param int|null              $count  chooses the plural form (since 0.92.1); null: the text has one
     * @param string|null           $englishText the English text of a key of another group than "validation" (since
     *                                       0.96.0: a package's rule names its own text), used where no translator
     *                                       has one; null: the key itself
     */
    public function __construct(
        public string $key,
        public array $params = [],
        public ?int $count = null,
        public ?string $englishText = null,
    ) {}

    public function text(?Translator $translator = null): string
    {
        if ($translator !== null) {
            $text = $this->count !== null
                ? $translator->choice($this->key, $this->count, $this->params)
                : $translator->get($this->key, $this->params);
            if ($text !== $this->key) {
                return $text;
            }
        }

        return $this->english();
    }

    /**
     * The English text: this package's for a "validation." key, else the one given ($englishText);
     * the key itself when there is none.
     */
    public function english(): string
    {
        $value = str_starts_with($this->key, 'validation.') ? self::englishTextOf($this->key) : $this->englishText;
        if ($value === null) {
            return $this->key;
        }
        if ($this->count !== null) {
            $value = (new \Preflow\I18n\PluralResolver())->resolve($value, $this->count);
        }
        // As the translator replaces them (since 0.93.0): the longest name first (":locales" before
        // ":locale"), a replacement never read again.
        $map = [];
        foreach ($this->params as $name => $param) {
            $map[':' . $name] = $param;
        }

        return $map === [] ? $value : strtr($value, $map);
    }

    public function __toString(): string
    {
        return $this->english();
    }

    /** The text of a "validation." key in lang/en/validation.php; null when it has none. */
    private static function englishTextOf(string $key): ?string
    {
        $value = self::englishTexts();
        foreach (array_slice(explode('.', $key), 1) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return null;
            }
            $value = $value[$segment];
        }

        return is_string($value) ? $value : null;
    }

    /** @return array<string, mixed> */
    private static function englishTexts(): array
    {
        static $texts = null;

        return $texts ??= (array) require self::LANG_PATH . '/en/validation.php';
    }
}
