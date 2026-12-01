<?php

declare(strict_types=1);

namespace Preflow\Analytics\Lists;

/**
 * Whether a network's name names a datacenter: the SHIPPED names plus a site's
 * datacenter_names. Names are compared as tokens (lowercase letters and digits, split on
 * everything else): a datacenter name's tokens must appear as consecutive whole tokens of the
 * network's name, the last one also in the plural ("Huawei Cloud" matches "HUAWEI-CLOUDS",
 * "Amazon" matches "AMAZON-02" but not "Amazonas Telecom"). A name matching an EXCLUDED name
 * (a residential network of a datacenter's company, such as Google Fiber) is never one.
 *
 * The names are split once; build one instance for many networks (an import, a re-score).
 *
 * @since 0.98.0
 */
final class DatacenterNames
{
    /** Network names that mark a datacenter. */
    public const array SHIPPED = [
        'Amazon', 'Google', 'Microsoft', 'Oracle', 'DigitalOcean', 'Hetzner', 'OVH', 'Linode', 'Akamai', 'Contabo',
        'Tencent', 'Alibaba', 'Huawei Cloud', 'Scaleway', 'Vultr', 'Leaseweb', 'M247', 'Choopa', 'Hostinger', 'IONOS',
    ];

    /** Networks of those companies that are not datacenters; checked first. */
    public const array EXCLUDED = ['Google Fiber'];

    /** @var list<non-empty-list<string>> */
    private readonly array $names;

    /** @var list<non-empty-list<string>> */
    private readonly array $excluded;

    /** @param list<string> $extra the site's datacenter_names */
    public function __construct(array $extra = [])
    {
        $this->names = self::tokenised([...self::SHIPPED, ...$extra]);
        $this->excluded = self::tokenised(self::EXCLUDED);
    }

    public function matches(string $network): bool
    {
        $tokens = self::tokens($network);
        if ($tokens === []) {
            return false;
        }
        foreach ($this->excluded as $name) {
            if (self::contains($tokens, $name)) {
                return false;
            }
        }
        foreach ($this->names as $name) {
            if (self::contains($tokens, $name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether $name's tokens are consecutive tokens of $tokens, the last also with a plural s/es.
     *
     * @param list<string> $tokens
     * @param non-empty-list<string> $name
     */
    private static function contains(array $tokens, array $name): bool
    {
        $last = count($name) - 1;
        for ($i = 0, $end = count($tokens) - $last; $i < $end; $i++) {
            for ($j = 0; $j < $last; $j++) {
                if ($tokens[$i + $j] !== $name[$j]) {
                    continue 2;
                }
            }
            $token = $tokens[$i + $last];
            if ($token === $name[$last] || $token === $name[$last] . 's' || $token === $name[$last] . 'es') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string> $names
     * @return list<non-empty-list<string>>
     */
    private static function tokenised(array $names): array
    {
        $out = [];
        foreach ($names as $name) {
            $tokens = self::tokens($name);
            if ($tokens !== []) {
                $out[] = $tokens;
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function tokens(string $name): array
    {
        return array_values(array_filter(
            preg_split('/[^a-z0-9]+/', strtolower($name)) ?: [],
            static fn (string $t): bool => $t !== '',
        ));
    }
}
