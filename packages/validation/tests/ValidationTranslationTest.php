<?php

declare(strict_types=1);

namespace Preflow\Validation\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Preflow\I18n\TranslationRegistry;
use Preflow\I18n\Translator;
use Preflow\Validation\Message;
use Preflow\Validation\Rules\Required;
use Preflow\Validation\RuleFactory;
use Preflow\Validation\ValidationContext;
use Preflow\Validation\ValidationRule;
use Preflow\Validation\Validator;
use Preflow\Validation\ValidatorFactory;

/**
 * Validation messages (Ruling 2): each rule gives a key of the "validation" group (scope
 * public) with its parameters. A validator without a translator answers in today's English,
 * word for word; with one, in the translator's language.
 */
final class ValidationTranslationTest extends TestCase
{
    /** @return array<string, array{array<string, list<string>>, array<string, mixed>, string, string, string}> rules, data, English, German, French */
    public static function messages(): array
    {
        return [
            'required' => [['f' => ['required']], [], 'This field is required.', 'Dieses Feld ist erforderlich.', 'Ce champ est obligatoire.'],
            'email' => [['f' => ['email']], ['f' => 'nope'], 'Must be a valid email address.', 'Muss eine gültige E-Mail-Adresse sein.', 'Doit être une adresse e-mail valide.'],
            'url' => [['f' => ['url']], ['f' => 'nope'], 'Must be a valid URL.', 'Muss eine gültige URL sein.', 'Doit être une URL valide.'],
            'numeric' => [['f' => ['numeric']], ['f' => 'x'], 'Must be a number.', 'Muss eine Zahl sein.', 'Doit être un nombre.'],
            'integer' => [['f' => ['integer']], ['f' => '1.5'], 'Must be an integer.', 'Muss eine ganze Zahl sein.', 'Doit être un nombre entier.'],
            'min chars' => [['f' => ['min:3']], ['f' => 'ab'], 'Must be at least 3 characters.', 'Muss mindestens 3 Zeichen lang sein.', 'Doit contenir au moins 3 caractères.'],
            'min number' => [['f' => ['min:3']], ['f' => 2], 'Must be at least 3.', 'Muss mindestens 3 sein.', 'Doit être supérieur ou égal à 3.'],
            'max chars' => [['f' => ['max:2']], ['f' => 'abc'], 'Must be at most 2 characters.', 'Darf höchstens 2 Zeichen lang sein.', 'Doit contenir au plus 2 caractères.'],
            'max number' => [['f' => ['max:2.5']], ['f' => 3], 'Must be at most 2.5.', 'Darf höchstens 2.5 sein.', 'Doit être inférieur ou égal à 2.5.'],
            'between' => [['f' => ['between:2,4']], ['f' => 9], 'Must be between 2 and 4.', 'Muss zwischen 2 und 4 liegen.', 'Doit être entre 2 et 4.'],
            'step' => [['f' => ['step:0.5']], ['f' => 2.3], 'Must be a multiple of 0.5.', 'Muss ein Vielfaches von 0.5 sein.', 'Doit être un multiple de 0.5.'],
            'in' => [['f' => ['in:a,b']], ['f' => 'c'], 'Must be one of: a, b.', 'Muss eines davon sein: a, b.', 'Doit être l’une de ces valeurs : a, b.'],
            'regex' => [['f' => ['regex:/^a$/']], ['f' => 'b'], 'Format is invalid.', 'Das Format ist ungültig.', 'Le format n’est pas valide.'],
            'slug' => [['f' => ['slug']], ['f' => 'über'], 'Only lowercase letters a-z, digits and single hyphens between them, e.g. "about-us".', 'Nur Kleinbuchstaben a–z, Ziffern und einzelne Bindestriche dazwischen, z. B. «ueber-uns».', 'Uniquement des lettres minuscules a–z, des chiffres et des tirets simples entre eux, p. ex. « a-propos ».'],
            'slug path' => [['f' => ['slug:path']], ['f' => 'a//b'], 'Only lowercase letters a-z, digits, single hyphens and slashes between them, e.g. "docs/about-us".', 'Nur Kleinbuchstaben a–z, Ziffern, einzelne Bindestriche und Schrägstriche dazwischen, z. B. «doku/ueber-uns».', 'Uniquement des lettres minuscules a–z, des chiffres, des tirets et des barres obliques simples entre eux, p. ex. « docs/a-propos ».'],
            'confirmed' => [['f' => ['confirmed']], ['f' => 'a', 'f_confirmation' => 'b'], 'Confirmation does not match.', 'Die Bestätigung stimmt nicht überein.', 'La confirmation ne correspond pas.'],
        ];
    }

    private static function translator(string $locale): Translator
    {
        $translator = new Translator('/no/such/lang', $locale, 'en');
        $translator->addDefaults('validation', dirname(__DIR__) . '/lang');

        return $translator;
    }

    /** @param array<string, list<string>> $rules @param array<string, mixed> $data */
    #[DataProvider('messages')]
    public function test_without_a_translator_the_message_is_todays_english(array $rules, array $data, string $english, string $german, string $french): void
    {
        $factory = new ValidatorFactory(new RuleFactory());

        $this->assertSame([$english], $factory->make($rules, $data)->validate()->fieldErrors('f'));
    }

    /** @param array<string, list<string>> $rules @param array<string, mixed> $data */
    #[DataProvider('messages')]
    public function test_with_a_translator_the_message_is_in_its_language(array $rules, array $data, string $english, string $german, string $french): void
    {
        foreach (['en' => $english, 'de' => $german, 'fr' => $french] as $locale => $expected) {
            $factory = new ValidatorFactory(new RuleFactory(), self::translator($locale));
            $this->assertSame([$expected], $factory->make($rules, $data)->validate()->fieldErrors('f'), $locale);
            $this->assertSame([$expected], (new Validator(new RuleFactory(), $rules, $data, null, self::translator($locale)))->validate()->fieldErrors('f'), "{$locale}, Validator");
        }
    }

    public function test_a_rule_gives_a_key_and_parameters_whose_text_is_the_english_one(): void
    {
        $message = (new Required())->validate(null, new ValidationContext('f', []));

        $this->assertInstanceOf(Message::class, $message);
        $this->assertSame('validation.required', $message->key);
        $this->assertSame('This field is required.', (string) $message);
        $min = (new RuleFactory())->resolve('min:3')->validate('ab', new ValidationContext('f', []));
        $this->assertInstanceOf(Message::class, $min);
        $this->assertSame(['min' => '3'], $min->params);
    }

    /** @since 0.93.0 the English text replaces placeholders as the translator does: ":locales" is not ":locale" + "s". */
    public function test_the_english_text_takes_the_longest_placeholder_first(): void
    {
        $message = new Message('validation.record.unknown_locale', ['type' => 'Jobs', 'locale' => 'fr', 'locales' => 'en, de']);

        $this->assertSame('The type "Jobs" has no language "fr". Use one of: en, de.', $message->english());
        $this->assertSame($message->english(), $message->text(self::translator('en')));
        $this->assertSame('Must be one of: :min.', (new Message('validation.in', ['values' => ':min', 'min' => '3']))->english(), 'a replacement is not read again');
    }

    public function test_a_custom_rules_own_string_is_kept_with_a_translator(): void
    {
        $rule = new class implements ValidationRule {
            public function validate(mixed $value, ValidationContext $context): true|string
            {
                return 'Nope, said the site.';
            }
        };
        $factory = new ValidatorFactory(new RuleFactory(), self::translator('de'));

        $this->assertSame(['Nope, said the site.'], $factory->make(['f' => [$rule]], ['f' => 'x'])->validate()->fieldErrors('f'));
    }

    public function test_a_key_the_translator_lacks_falls_back_to_the_english_text(): void
    {
        $bare = new Translator('/no/such/lang', 'de', 'de'); // no validation group registered
        $factory = new ValidatorFactory(new RuleFactory(), $bare);

        $this->assertSame(['This field is required.'], $factory->make(['f' => ['required']], [])->validate()->fieldErrors('f'));
    }

    public function test_a_key_of_another_group_gives_the_english_text_its_rule_names(): void
    {
        $message = new Message('shop.order.too_many', ['max' => '3'], null, 'At most :max items.');

        $this->assertSame('At most 3 items.', $message->english(), 'without a translator: the English the rule gave');
        $this->assertSame('At most 3 items.', $message->text(null));
        $this->assertSame('shop.order.too_many', (new Message('shop.order.too_many'))->english(), 'without one: the key, as before');
        $this->assertSame('One item.', (new Message('shop.order.count', [], 1, 'One item.|:count items.'))->english(), 'a count chooses its form');
        $this->assertSame('This field is required.', (new Message('validation.required', [], null, 'Ignored'))->english(), 'a key of this package keeps its own English');
    }

    public function test_the_package_declares_the_public_group_with_the_same_keys_in_every_shipped_language(): void
    {
        $root = dirname(__DIR__);
        $composer = json_decode((string) file_get_contents($root . '/composer.json'), true);
        $installed = sys_get_temp_dir() . '/preflow_installed_' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($installed, (string) json_encode(['packages' => [[...$composer, 'install-path' => $root]]]));
        try {
            $registry = TranslationRegistry::fromInstalled($installed);
        } finally {
            unlink($installed);
        }
        $this->assertSame('public', $registry->scope('validation'));
        $this->assertArrayHasKey('preflow/i18n', $composer['require']);

        $translator = self::translator('en');
        $keys = array_keys($translator->entries('validation', 'en'));
        $this->assertNotEmpty($keys);
        $shipped = array_map('basename', glob($root . '/lang/*', GLOB_ONLYDIR) ?: []);
        $this->assertEqualsCanonicalizing(['de', 'en', 'es', 'fr', 'it', 'ja', 'ko', 'nl', 'pl', 'pt', 'ru', 'sv', 'tr', 'zh'], $shipped, 'the package ships 14 languages');
        foreach ($shipped as $locale) {
            $this->assertEqualsCanonicalizing($keys, array_keys($translator->entries('validation', $locale)), $locale);
        }
    }

    /** @since 0.89.0 every shipped language has exactly the keys and the placeholders of English. */
    public function test_every_shipped_language_has_the_keys_and_placeholders_of_english(): void
    {
        $flatten = static function (array $messages) use (&$flatten): array {
            $flat = [];
            foreach ($messages as $key => $value) {
                if (is_array($value)) {
                    foreach ($flatten($value) as $sub => $text) {
                        $flat[$key . '.' . $sub] = $text;
                    }
                } else {
                    $flat[$key] = $value;
                }
            }

            return $flat;
        };
        // A text with plural forms ("…:max block.|…:max blocks.", since 0.92.1) has them in each form; a
        // language has as many forms as it needs (one in Japanese, three in Polish).
        $placeholders = static function (string $text): array {
            $forms = [];
            foreach (explode('|', $text) as $form) {
                preg_match_all('/:[a-z]+/', $form, $found);
                sort($found[0]);
                $forms[implode(' ', $found[0])] = $found[0];
            }

            return array_values($forms);
        };
        $root = dirname(__DIR__) . '/lang';
        $english = $flatten(require $root . '/en/validation.php');
        $locales = array_map('basename', glob($root . '/*', GLOB_ONLYDIR) ?: []);
        foreach ($locales as $locale) {
            $messages = $flatten(require $root . '/' . $locale . '/validation.php');
            $this->assertSame(array_keys($english), array_keys($messages), $locale . ': keys');
            foreach ($english as $key => $text) {
                $this->assertIsString($messages[$key], "$locale $key");
                $this->assertNotSame('', trim($messages[$key]), "$locale $key is empty");
                $this->assertSame($placeholders($text), $placeholders($messages[$key]), "$locale $key: placeholders");
            }
        }
    }

    /** @since 0.92.1 an area's limit reads "1 block", "2 blocks" (Message's count chooses the form). */
    public function test_the_area_limits_choose_their_plural_form(): void
    {
        $max = static fn (int $n): \Preflow\Validation\Message => new \Preflow\Validation\Message('validation.layout.area_max', ['area' => 'aside', 'max' => (string) $n], $n);
        $min = static fn (int $n): \Preflow\Validation\Message => new \Preflow\Validation\Message('validation.layout.area_min', ['area' => 'main', 'min' => (string) $n], $n);

        $this->assertSame('The area "aside" takes at most 1 block.', $max(1)->english());
        $this->assertSame('The area "aside" takes at most 3 blocks.', $max(3)->english());
        $this->assertSame('The area "main" takes at least 1 block.', (string) $min(1));
        $this->assertSame('The area "main" takes at least 2 blocks.', (string) $min(2));
        $this->assertSame('Format is invalid.', (new \Preflow\Validation\Message('validation.regex'))->english(), 'a text with one form, no count');

        $translator = self::translator('de');
        $this->assertSame('Der Bereich "aside" nimmt höchstens 1 Block auf.', $max(1)->text($translator));
        $this->assertSame('Der Bereich "aside" nimmt höchstens 4 Blöcke auf.', $max(4)->text($translator));
        $translator = self::translator('pl');
        $this->assertSame('Obszar "aside" mieści najwyżej 1 blok.', $max(1)->text($translator));
        $this->assertSame('Obszar "aside" mieści najwyżej 3 bloki.', $max(3)->text($translator));
        $this->assertSame('Obszar "aside" mieści najwyżej 5 bloków.', $max(5)->text($translator));
        $this->assertSame('Obszar "aside" mieści najwyżej 22 bloki.', $max(22)->text($translator));
        $this->assertSame('Obszar "aside" mieści najwyżej 12 bloków.', $max(12)->text($translator));
        $translator = self::translator('ru');
        foreach ([1 => 'блока', 21 => 'блока', 31 => 'блока', 2 => 'блоков', 11 => 'блоков', 25 => 'блоков'] as $n => $word) {
            $this->assertSame('Область "aside" вмещает не более ' . $n . ' ' . $word . '.', $max($n)->text($translator), (string) $n);
        }
        $translator = self::translator('ja');
        $this->assertSame('エリア "aside" に置けるブロックは最大 1 個です。', $max(1)->text($translator), 'one form');
    }

    /** @since 0.100.0 two sections of one list with one anchor (preflow/blocks' UniqueAnchors). */
    public function test_the_anchor_taken_message(): void
    {
        $message = new \Preflow\Validation\Message('validation.blocks.anchor_taken', ['anchor' => 'kontakt']);

        $this->assertSame('The anchor "kontakt" is already used by another section.', (string) $message);
        $this->assertSame('Der Anker „kontakt“ wird schon von einem anderen Abschnitt verwendet.', $message->text(self::translator('de')));
        $this->assertSame('L\'ancre « kontakt » est déjà utilisée par une autre section.', $message->text(self::translator('fr')));
    }

    /** @since 0.100.0 a block a blocks field's "except" names (preflow/blocks' BlockValueChecks). */
    public function test_the_excepted_block_message(): void
    {
        $message = new \Preflow\Validation\Message('validation.blocks.excepted', ['block' => 'Section']);

        $this->assertSame('"Section" cannot be placed here. Move it elsewhere or remove it.', (string) $message);
        $this->assertSame('„Section“ kann hier nicht stehen. Verschiebe ihn an eine andere Stelle oder entferne ihn.', $message->text(self::translator('de')));
        $this->assertSame('« Section » ne peut pas être placé ici. Déplacez-le ailleurs ou supprimez-le.', $message->text(self::translator('fr')));
    }

    /** @since 0.94.0 a blocks field's count (preflow/blocks' BlockCount), worded as Folio worded it. */
    public function test_the_block_count_chooses_its_plural_form(): void
    {
        $max = static fn (int $n): \Preflow\Validation\Message => new \Preflow\Validation\Message('validation.blocks.max', ['count' => (string) $n], $n);
        $min = static fn (int $n): \Preflow\Validation\Message => new \Preflow\Validation\Message('validation.blocks.min', ['count' => (string) $n], $n);

        $this->assertSame('At most 1 block allowed.', $max(1)->english());
        $this->assertSame('At most 3 blocks allowed.', $max(3)->english());
        $this->assertSame('Add at least 1 block.', (string) $min(1));
        $this->assertSame('Add at least 2 blocks.', (string) $min(2));
        $this->assertSame('Höchstens 3 Blöcke erlaubt.', $max(3)->text(self::translator('de')));
        $this->assertSame('Ajoutez au moins 1 bloc.', $min(1)->text(self::translator('fr')));
        $this->assertSame('Ajoutez au moins 2 blocs.', $min(2)->text(self::translator('fr')));
    }
}
