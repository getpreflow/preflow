<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests\Store;

use PHPUnit\Framework\TestCase;
use Preflow\Analytics\Store\DisjointRanges;

final class DisjointRangesTest extends TestCase
{
    private static function h(int $n): string
    {
        return str_pad(dechex($n), 32, '0', STR_PAD_LEFT);
    }

    /** @return list<array{string, string, string}> start, end, name */
    private static function split(array $ranges): array
    {
        $out = [];
        foreach (DisjointRanges::split($ranges) as $s) {
            $out[] = [$s['start_hex'], $s['end_hex'], $s['name']];
        }

        return $out;
    }

    private static function r(string $start, string $end, string $name, ?int $asn = null, bool $dc = false): array
    {
        return ['start_hex' => $start, 'end_hex' => $end, 'asn' => $asn, 'name' => $name, 'datacenter' => $dc];
    }

    public function test_nested_and_repeated_ranges_become_disjoint_segments(): void
    {
        $this->assertSame([
            [self::h(0), self::h(9), 'Small'],
            [self::h(10), self::h(99), 'Big'],
            [self::h(100), self::h(100), 'Single'],
        ], self::split([
            self::r(self::h(0), self::h(99), 'Big'),
            self::r(self::h(0), self::h(9), 'Small'),
            self::r(self::h(0), self::h(9), 'Small'),
            self::r(self::h(100), self::h(100), 'Single'),
        ]));
    }

    public function test_the_ends_of_the_address_space(): void
    {
        $max = str_repeat('f', 32);
        $this->assertSame([
            [self::h(0), self::h(0), 'Zero'],
            [self::h(1), DisjointRanges::step($max, -1), 'All'],
            [$max, $max, 'Last'],
        ], self::split([
            self::r(self::h(0), $max, 'All'),
            self::r(self::h(0), self::h(0), 'Zero'),
            self::r($max, $max, 'Last'),
        ]));
        $this->assertNull(DisjointRanges::step($max, 1));
        $this->assertNull(DisjointRanges::step(self::h(0), -1));
        $this->assertSame(self::h(256), DisjointRanges::step(self::h(255), 1));
        $this->assertSame(self::h(0xff01), DisjointRanges::width(self::h(0x100), self::h(0x10001)));
    }

    public function test_unordered_input_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        iterator_to_array(DisjointRanges::split([self::r(self::h(5), self::h(6), 'b'), self::r(self::h(1), self::h(2), 'a')]));
    }
}
