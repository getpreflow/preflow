<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary;

use Preflow\Blocks\BlockConfigException;

/**
 * The background variants of the section block, from config/blocks.php:
 *
 *   'section_backgrounds'  the variants a site names, key => label: ['cream' => 'Cream',
 *                          'dark' => 'site.backgrounds.dark']. The key is stored with the block and
 *                          names the CSS class pf-section--<key> the site styles; the label is a text
 *                          or a translation key. Leave it out for none.
 *
 * "none" (no variant, the default) is always offered first and is no key of the list. The editor's
 * select lists "none" and the variants (BlockLibraryServiceProvider fills its options through
 * BlockFieldConfigSources, read on every request); a stored key the list no longer has renders as
 * "none".
 *
 * @since 0.100.0
 */
final class SectionBackgrounds
{
    /** No variant: the section has no background of its own. */
    public const string NONE = 'none';

    /** The label of "none" in the editor. */
    public const string NONE_LABEL = 'block-library.section.options.background.none';

    /** @param array<string, string> $variants key => label, in the config's order */
    public function __construct(public readonly array $variants = []) {}

    /**
     * The variants of config/blocks.php ($blocksConfig: the file's array).
     *
     * @param array<mixed> $blocksConfig
     * @throws BlockConfigException naming the entry that is wrong and what to write instead
     */
    public static function fromConfig(array $blocksConfig): self
    {
        $entries = $blocksConfig['section_backgrounds'] ?? [];
        if (!is_array($entries) || ($entries !== [] && array_is_list($entries))) {
            throw new BlockConfigException('config/blocks.php section_backgrounds is a map of background variants, key => label, such as [\'cream\' => \'Cream\', \'dark\' => \'Dark\']; leave it out for none.');
        }
        $variants = [];
        foreach ($entries as $key => $label) {
            $key = (string) $key;
            $where = sprintf('config/blocks.php section_backgrounds "%s"', $key);
            if ($key === self::NONE) {
                throw new BlockConfigException($where . ': "none" is the section without a background, which the editor always offers; give the variant another key.');
            }
            if (preg_match('/^[a-z0-9][a-z0-9_-]*$/', $key) !== 1) {
                throw new BlockConfigException($where . ': the key is lower-case letters, digits, "-" and "_", starting with a letter or digit (it is stored with the block and names the CSS class pf-section--<key>); write one such as "cream".');
            }
            if (!is_string($label) || trim($label) === '') {
                throw new BlockConfigException($where . ': the label is missing; give it a text, or a translation key such as "site.backgrounds.cream".');
            }
            $variants[$key] = $label;
        }

        return new self($variants);
    }

    /**
     * The select's options: "none", then the variants.
     *
     * @return array<string, string>
     */
    public function options(): array
    {
        return [self::NONE => self::NONE_LABEL] + $this->variants;
    }

    /** $value when it is a variant, else "none". */
    public function resolve(string $value): string
    {
        return isset($this->variants[$value]) ? $value : self::NONE;
    }
}
