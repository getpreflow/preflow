<?php

declare(strict_types=1);

namespace Preflow\Core\Tests\Http;

use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Preflow\Core\Http\ClientIp;

final class ClientIpTest extends TestCase
{
    public function test_remote_addr_only_and_forwarded_headers_are_ignored(): void
    {
        $request = (new ServerRequest('GET', 'https://example.com/', [
            'X-Forwarded-For' => '203.0.113.9',
            'X-Real-IP' => '203.0.113.10',
            'Forwarded' => 'for=203.0.113.11',
        ], null, '1.1', ['REMOTE_ADDR' => '192.0.2.4']));
        $this->assertSame('192.0.2.4', ClientIp::of($request));

        $withoutAddr = new ServerRequest('GET', 'https://example.com/', ['X-Forwarded-For' => '203.0.113.9']);
        $this->assertNull(ClientIp::of($withoutAddr));
        $this->assertNull(ClientIp::of(new ServerRequest('GET', '/', [], null, '1.1', ['REMOTE_ADDR' => ''])));
        $this->assertNull(ClientIp::of(new ServerRequest('GET', '/', [], null, '1.1', ['REMOTE_ADDR' => ['x']])));
    }

    public function test_ipv6_collapses_to_its_64_and_v4_mapped_unmaps(): void
    {
        $this->assertSame('2001:db8:1:2::/64', ClientIp::network('2001:db8:1:2:aaaa:bbbb:cccc:dddd'));
        $this->assertSame('2001:db8:1:2::/64', ClientIp::network('2001:0db8:0001:0002::1'));
        $this->assertSame('192.0.2.4', ClientIp::network('::ffff:192.0.2.4'));
        $this->assertSame('192.0.2.4', ClientIp::network('192.0.2.4'));
    }
}
