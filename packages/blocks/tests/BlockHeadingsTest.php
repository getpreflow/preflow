<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Preflow\Blocks\BlockConfigException;
use Preflow\Blocks\BlockRegistry;
use Preflow\Blocks\Tests\Fixtures\Headings;

/** A block's rich text "headings" (0.103) is a list of levels from 1 to 6, each once. */
final class BlockHeadingsTest extends TestCase
{
    public function test_valid_heading_levels_load(): void
    {
        $registry = new BlockRegistry([Headings\HeadingsValid::class, Headings\HeadingsEmpty::class]);
        $this->assertNotNull($registry->get('headings_valid'));
        $this->assertNotNull($registry->get('headings_empty'));
    }

    /** @return iterable<string, array{class-string, string}> */
    public static function bad(): iterable
    {
        yield 'a name' => [Headings\HeadingsName::class, 'headings_name'];
        yield 'too high' => [Headings\HeadingsHigh::class, 'headings_high'];
        yield 'zero' => [Headings\HeadingsZero::class, 'headings_zero'];
        yield 'twice' => [Headings\HeadingsTwice::class, 'headings_twice'];
        yield 'not a list' => [Headings\HeadingsText::class, 'headings_text'];
    }

    /** @param class-string $class */
    #[DataProvider('bad')]
    public function test_invalid_heading_levels_are_refused_naming_block_and_field(string $class, string $key): void
    {
        $this->expectException(BlockConfigException::class);
        $this->expectExceptionMessageMatches('/^Block "' . $key . '": field "body": "headings"/');
        new BlockRegistry([$class]);
    }
}
