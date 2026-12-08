<?php

declare(strict_types=1);

namespace Preflow\Core\Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Preflow\Core\Http\ComponentPath;

final class ComponentPathTest extends TestCase
{
    /** @return iterable<string, array{string, ?array{string, string}}> */
    public static function paths(): iterable
    {
        yield 'endpoint alone' => ['/--component', ['', '/--component']];
        yield 'endpoint action' => ['/--component/x', ['', '/--component/x']];
        yield 'locale prefix' => ['/de/--component/x', ['/de', '/--component/x']];
        yield 'scope prefix' => ['/t/acme/--component/a', ['/t/acme', '/--component/a']];
        yield 'first segment wins' => ['/a/--component/b/--component', ['/a', '/--component/b/--component']];
        yield 'longer segment' => ['/--componentx', null];
        yield 'suffix glued' => ['/x--component', null];
        yield 'root' => ['/', null];
        yield 'empty' => ['', null];
        yield 'plain page' => ['/t/acme/pricing', null];
    }

    /** @param array{string, string}|null $split */
    #[DataProvider('paths')]
    public function test_split(string $path, ?array $split): void
    {
        $this->assertSame($split, ComponentPath::split($path));
    }

    /** @param array{string, string}|null $split */
    #[DataProvider('paths')]
    public function test_is_component_call(string $path, ?array $split): void
    {
        $this->assertSame($split !== null, ComponentPath::isComponentCall($path));
    }
}
