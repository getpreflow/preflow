<?php

declare(strict_types=1);

namespace Preflow\Analytics\Behaviour;

/**
 * The groups a suspected row's signals fall in, for the "why were these suspected" totals. A
 * group is a fragment of the signals column as it is stored (a JSON list of strings): the leading
 * quote makes it a prefix (`"ua:` is every ua: signal), a closing quote makes it one exact
 * signal. The store counts with the same fragments in a LIKE, so a row counted on the way and a
 * row counted by of() agree.
 *
 * @since 0.106.0
 */
final class SignalGroups
{
    public const array GROUPS = [
        'datacenter' => '"net:dc:',
        'headers' => '"hdr:',
        'user_agent' => '"ua:',
        'volume' => '"beh:volume"',
        'timing' => '"beh:timing"',
        'crawl' => '"beh:crawl"',
        'no_script' => '"beh:no_script"',
        'swarm' => '"beh:swarm"',
        'burst' => '"beh:burst"',
    ];

    /**
     * The groups of a row, each once, in the order of GROUPS.
     *
     * @param list<string> $signals
     * @return list<string>
     */
    public static function of(array $signals): array
    {
        $quoted = array_map(static fn (string $signal): string => '"' . $signal . '"', $signals);
        $groups = [];
        foreach (self::GROUPS as $group => $fragment) {
            foreach ($quoted as $signal) {
                if (str_contains($signal, $fragment)) {
                    $groups[] = $group;
                    break;
                }
            }
        }

        return $groups;
    }
}
