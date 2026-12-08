<?php

declare(strict_types=1);

namespace Preflow\Core\Tests\Http\Scopes;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Preflow\Core\Http\Scopes\PathScopes;
use Preflow\Core\Routing\ConfiguredMiddleware;

final class PathScopesTest extends TestCase
{
    private ?string $file = null;

    protected function tearDown(): void
    {
        if ($this->file !== null) {
            @unlink($this->file);
        }
    }

    public function test_the_first_matching_scope_wins_in_config_order(): void
    {
        $scopes = new PathScopes([
            '/t/{tenant}/admin' => ['AdminMiddleware'],
            '/t/{tenant}' => ['TenantMiddleware'],
            '/t/{other}/board' => ['NeverReached'],
        ]);

        $admin = $scopes->match('/t/acme/admin/users');
        $this->assertSame('/t/acme/admin', $admin?->prefix);
        $this->assertSame(['AdminMiddleware'], $admin->middleware);

        $board = $scopes->match('/t/acme/board');
        $this->assertSame('/t/acme', $board?->prefix);
        $this->assertSame(['tenant' => 'acme'], $board->parameters);
        $this->assertSame(['TenantMiddleware'], $board->middleware);

        $this->assertNull($scopes->match('/pricing'));
        $this->assertFalse($scopes->isEmpty());
    }

    public function test_middleware_with_arguments_is_kept_as_given(): void
    {
        $configured = new class implements ConfiguredMiddleware {
            public function middlewareClass(): string
            {
                return 'TenantMiddleware';
            }

            public function arguments(): array
            {
                return ['strict' => true];
            }
        };

        $this->assertSame([$configured, 'Other'], (new PathScopes(['/t/{tenant}' => [$configured, 'Other']]))->match('/t/acme')?->middleware);
    }

    public function test_no_scopes_match_nothing(): void
    {
        $scopes = new PathScopes();

        $this->assertTrue($scopes->isEmpty());
        $this->assertNull($scopes->match('/t/acme'));
    }

    public function test_the_endpoint_path_of_a_component_call(): void
    {
        $scopes = new PathScopes(['/t/{tenant}' => ['TenantMiddleware']]);

        $this->assertSame('/--component/action', $scopes->endpointPath('/--component/action'), 'the plain endpoint');
        $this->assertSame('/--component/action', $scopes->endpointPath('/t/acme/--component/action'), 'under the scope that matches');
        $this->assertNull($scopes->endpointPath('/t/acme/board/--component/action'), 'under a longer prefix than the scope');
        $this->assertNull($scopes->endpointPath('/x/acme/--component/action'), 'under a prefix no scope matches');
        $this->assertNull($scopes->endpointPath('/t/acme/board'), 'a page');
        $this->assertNull((new PathScopes())->endpointPath('/t/acme/--component/action'), 'no scopes: only the plain endpoint');
        $this->assertSame('/--component', (new PathScopes())->endpointPath('/--component'));
    }

    public function test_a_missing_file_is_no_scopes(): void
    {
        $this->assertTrue(PathScopes::fromFile(sys_get_temp_dir() . '/no-such-scopes-' . bin2hex(random_bytes(4)) . '.php')->isEmpty());
    }

    public function test_a_file_is_read(): void
    {
        $scopes = PathScopes::fromFile($this->write("['/t/{tenant}' => ['TenantMiddleware']]"));

        $this->assertSame(['tenant' => 'acme'], $scopes->match('/t/acme')?->parameters);
    }

    /** @return iterable<string, array{string}> */
    public static function badFiles(): iterable
    {
        yield 'not an array' => ["'/t/{tenant}'"];
        yield 'middleware not a list' => ["['/t/{tenant}' => 'TenantMiddleware']"];
        yield 'middleware keyed by name' => ["['/t/{tenant}' => ['a' => 'TenantMiddleware']]"];
        yield 'middleware entry not a class name' => ["['/t/{tenant}' => [42]]"];
        yield 'an empty class name' => ["['/t/{tenant}' => ['']]"];
        yield 'a pattern that is not a string' => ["[['TenantMiddleware']]"];
        yield 'an invalid pattern' => ["['t/{tenant}' => ['TenantMiddleware']]"];
    }

    #[DataProvider('badFiles')]
    public function test_a_bad_file_is_refused_naming_it(string $php): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('config/scopes.php');

        PathScopes::fromFile($this->write($php));
    }

    private function write(string $php): string
    {
        $this->file = sys_get_temp_dir() . '/scopes-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($this->file, "<?php\nreturn {$php};\n");

        return $this->file;
    }
}
