<?php

declare(strict_types=1);

namespace Preflow\Analytics\Store;

/**
 * The lengths of the columns a row's class values are stored in, and the cut the store applies
 * to them. One place for both, so code that compares a value with a stored one (the scoring)
 * cuts it the way the store writes it, and a value longer than its column is no change the next
 * time it is compared.
 *
 * @since 0.106.0
 */
final class ClassColumns
{
    public const int FAMILY = 64;
    public const int AGENT_KIND = 16;
    public const int BOT_NAME = 128;

    /** $value cut to $length characters (multibyte-safe). */
    public static function cut(string $value, int $length): string
    {
        return mb_strlen($value) > $length ? mb_substr($value, 0, $length) : $value;
    }

    public static function cutOrNull(?string $value, int $length): ?string
    {
        return $value === null ? null : self::cut($value, $length);
    }

    /**
     * Class values (rebuild()'s closure shape) as the store writes them: family, agent kind and
     * bot name cut to their columns.
     *
     * @param array{class: string, family: ?string, agentKind: ?string, botName: ?string, signals: list<string>} $values
     * @return array{class: string, family: ?string, agentKind: ?string, botName: ?string, signals: list<string>}
     */
    public static function asStored(array $values): array
    {
        return [
            'class' => $values['class'],
            'family' => self::cutOrNull($values['family'], self::FAMILY),
            'agentKind' => self::cutOrNull($values['agentKind'], self::AGENT_KIND),
            'botName' => self::cutOrNull($values['botName'], self::BOT_NAME),
            'signals' => $values['signals'],
        ];
    }
}
