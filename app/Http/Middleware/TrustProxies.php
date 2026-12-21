<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies as Middleware;
use Illuminate\Http\Request;

class TrustProxies extends Middleware
{
    /**
     * The trusted proxies for this application.
     *
     * @var array<int, string>|string|null
     */
    protected $proxies;

    /**
     * The headers that should be used to detect proxies.
     *
     * @var int
     */
    protected $headers =
        Request::HEADER_X_FORWARDED_FOR |
        Request::HEADER_X_FORWARDED_HOST |
        Request::HEADER_X_FORWARDED_PORT |
        Request::HEADER_X_FORWARDED_PROTO |
        Request::HEADER_X_FORWARDED_AWS_ELB;

    /**
     * The proxies in front of the app (config app.trusted_proxies, `TRUSTED_PROXIES`: comma-separated
     * IPs or ranges). Behind one — the server's Caddy — every request would otherwise come from its
     * address: the login lock (email + IP) and the throttles would be shared by everyone.
     */
    protected function proxies()
    {
        return config('app.trusted_proxies') ?: $this->proxies;
    }
}
