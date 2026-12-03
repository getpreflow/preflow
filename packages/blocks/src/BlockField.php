<?php

declare(strict_types=1);

namespace Preflow\Blocks;

/**
 * A block field: same types and options as a JSON type field. "allowed",
 * "except" (since 0.100), "min" and "max" configure nested "blocks" fields; "config" carries any other
 * field option (e.g. select "options", or "show_when": the field shows only while a rule on
 * another field of the same block holds, since 0.91).
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class BlockField
{
    /**
     * @param list<string>         $validate
     * @param array<string, mixed> $config
     * @param list<string>         $allowed the only blocks a "blocks" field takes; empty: every block but the nested-only ones
     * @param list<string>         $except  the blocks a "blocks" field leaves out (since 0.100.0), applied after "allowed":
     *                                      a section block whose inner blocks take every block but sections names itself here
     */
    public function __construct(
        public readonly string $type = 'string',
        public readonly ?string $label = null,
        public readonly ?string $help = null,
        public readonly bool $translatable = false,
        public readonly array $validate = [],
        public readonly array $config = [],
        public readonly array $allowed = [],
        public readonly ?int $min = null,
        public readonly ?int $max = null,
        public readonly array $except = [],
    ) {}

    /** @return array<string, mixed> */
    public function fieldConfig(): array
    {
        $config = $this->config;
        if ($this->allowed !== []) {
            $config['allowed'] = $this->allowed;
        }
        if ($this->except !== []) {
            $config['except'] = $this->except;
        }
        if ($this->min !== null) {
            $config['min'] = $this->min;
        }
        if ($this->max !== null) {
            $config['max'] = $this->max;
        }

        return $config;
    }
}
