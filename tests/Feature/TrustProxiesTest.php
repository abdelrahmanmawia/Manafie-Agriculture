<?php

namespace Tests\Feature;

use App\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Tests\TestCase;

/** Behind the server's Caddy, each visitor keeps their own IP (the login lock goes by email + IP). */
class TrustProxiesTest extends TestCase
{
    private function ipVue(string $depuis, string $transmis): string
    {
        $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => $depuis, 'HTTP_X_FORWARDED_FOR' => $transmis]);
        $ip = null;
        app(TrustProxies::class)->handle($request, function ($r) use (&$ip) {
            $ip = $r->ip();

            return response('');
        });

        return $ip;
    }

    protected function tearDown(): void
    {
        Request::setTrustedProxies([], -1);
        parent::tearDown();
    }

    public function test_a_trusted_proxy_passes_the_visitor_ip(): void
    {
        config(['app.trusted_proxies' => '172.16.0.0/12']);

        $this->assertSame('41.250.10.20', $this->ipVue('172.18.0.5', '41.250.10.20'));
    }

    public function test_anyone_else_cannot_forge_it(): void
    {
        config(['app.trusted_proxies' => '172.16.0.0/12']);

        $this->assertSame('41.250.10.20', $this->ipVue('41.250.10.20', '1.2.3.4'));
    }

    public function test_without_a_proxy_set_nothing_is_trusted(): void
    {
        config(['app.trusted_proxies' => null]);

        $this->assertSame('172.18.0.5', $this->ipVue('172.18.0.5', '41.250.10.20'));
    }
}
