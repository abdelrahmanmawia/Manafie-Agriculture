<?php

namespace App\Http\Middleware;

use App\Services\JournalActiviteService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Writes the activity log (JournalActiviteService::requete()) once the response has gone, so no
 * page waits for it: every page opened, action and download of a logged-in account.
 */
class JournaliserActivite
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        app(JournalActiviteService::class)->requete($request, $response);
    }
}
