# preflow/validation

Rules for validating arrays and records. A rule is written as a string alias with parameters
(`min:3`, `between:2,4`) or as a `ValidationRule` instance.

## Built-in rules

`required`, `nullable`, `email`, `url`, `numeric`, `integer`, `min:n`, `max:n`, `between:min,max`,
`step:n`, `in:a,b`, `regex:/pattern/`, `confirmed`, `slug`, `slug:path`, `phone`, `color`, `json`.

- `required` (since 0.96): text that shows nothing counts as empty: spaces, tabs, line breaks,
  no-break spaces and zero-width characters (`Preflow\Validation\Blank` is the one list of them).
  `'0'` is still a value. A required `richtext` field also refuses what an empty editor leaves behind
  (`<p></p>`, `<div><br></div>`, `<p>&nbsp;</p>`), through `Rules\RequiredHtml`, which the richtext
  field kind adds after `required`; an image, a video or a rule in the HTML counts as content.
- `step:n` (since 0.46): the value must be a whole multiple of `n` counted from 0 (`step:0.5` accepts
  `2.5`, refuses `2.3`). The check uses the decimal digits of the value and the step, not floats, so
  `0.3` is a multiple of `0.1` and large values stay exact; without bcmath a value too long for an
  integer is refused. Empty and non-numeric values pass; `required` and `numeric` judge those. A step
  of 0 or below throws an `InvalidArgumentException`. The message is `validation.step` with `:step`.
- `slug` (since 0.52): a part of a web address, lowercase `a-z` and digits with single hyphens between
  them (`ueber-uns`). Umlauts, capitals, spaces, underscores and leading, trailing or double hyphens
  are refused. `slug:path` also allows single slashes between parts (`docs/ueber-uns`). Empty values
  pass. The messages are `validation.slug.segment` and `validation.slug.path`.
  `Slug::clean($text, path: false)` makes text into a valid value (`Über uns` → `ueber-uns`, `é` → `e`;
  with `path: true` single slashes stay); text with no a-z form gives `''`. Accents are dropped with
  `ext-intl`'s `Normalizer`; without it only the letters ä, ö, ü, ß, æ, œ, ø, đ, ł and þ are converted.
- `phone` (since 0.91): a phone number as people type it: digits, an optional leading `+`, and
  spaces (also non-breaking ones), dashes, dots, slashes and parentheses between them; 3 to 15 digits (short service numbers such as 112 count). Only text counts (an
  int has lost its leading zero). Empty values pass. The message is `validation.phone`.
  `Phone::dialable('+41 44 123 45 67')` gives `+41441234567`, the number for a `tel:` link (null
  when it is no phone number).
- `color` (since 0.91): a colour as hex text, `#rrggbb` or `#rrggbbaa` (either case). `new Color([...])`
  takes a palette: only those colours pass (compared as colours, so `#C00000` matches `#c00000`).
  Empty values pass. The messages are `validation.color` and `validation.color_palette` (`:values`,
  the palette).
- `json` (since 0.91): text that is valid JSON (`json_validate()`; any JSON value). Empty values
  pass. The message is `validation.json`.

The message `validation.phone_region` belongs to preflow/fields' phone check and lives here for the same reason. The messages `validation.link.kind`, `.target`, `.type` and `.url` (since 0.91) belong to
preflow/fields' link check (`ValidLink`); they live here so a validator without a translator has
their English text, as for every rule's. So do `validation.datetime`, `.datetime_gap` (`:value`, `:zone`), `.time`, `.daterange` (`:example`) and `.daterange_order` (`:start`, `:end`) (since 0.91), the messages of the date-time, time and date range fields. So do `validation.embed` (`:providers`), `.embed_provider` (`:host`, `:providers`), `.embed_unregistered` (`:provider`), `.embed_poster`, `.table`, `.table_columns` and `.table_rows` (`:count`, `:max`), `.location`, `.location_lat` and `.location_lng` (since 0.91), the messages of the video embed, table and location fields. So do `validation.icon` (`:icon`), `.icon_set` (`:set`) and `.icon_none` (since 0.100), the messages of the icon field.

## Rules for a filled value only

`new WhenFilled(...$rules)` (since 0.46) runs the wrapped `ValidationRule` instances only when the value
is filled: `null` and `''` pass, anything else answers with the first failing rule. Unlike `nullable`
it does not end the chain, so a `required` next to it still refuses an empty value:

```php
use Preflow\Validation\Rules\{Numeric, Step, WhenFilled};

$rules = ['price' => [new WhenFilled(new Numeric(), new Step(0.5))]];             // empty is fine
$rules = ['price' => ['required', new WhenFilled(new Numeric(), new Step(0.5))]]; // empty: "required"
```

`numeric` alone keeps refusing `''`.

`WhenFilled` is used as an object only: it has no string alias, and a rule string naming its class would
build it without rules, so it would check nothing.

## In an app

When `preflow/validation` is installed, the application binds `RuleFactory` and `ValidatorFactory`
in the container, and registers the rules in `app/Rules/` (classes `App\Rules\*` with
`#[RuleAlias('name')]`). Since 0.66 this needs no database: it works without `config/data.php`
too, for forms that are not models. With `config/data.php`, models validate on save through the
same factory.

```php
$result = $container->get(ValidatorFactory::class)->make(['to' => ['required', 'not_below:from']], $input)->validate();
```

A package registers its own rule names with `RuleFactory::register('name', RuleClass::class)` in
its provider.

## Languages

The messages come in 14 languages: en, de, fr, es, it, nl, pl, pt, sv, tr, ru, ja, ko and zh (since 0.89; before, en, de and fr). Inside a render they follow the render's language. A site changes a single message in its own `lang/{locale}/validation.php`, or adds a language the package does not ship. A language without a text falls back to the site's fallback language, then English.
