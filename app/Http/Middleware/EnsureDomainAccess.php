<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class EnsureDomainAccess
{
    /**
     * Gates the Pointage, Stock, Technique and Achats route groups by the account's level on that domain
     * (User::acces()): reading (GET) needs consultation, anything that writes needs saisie —
     * so a write route can't be left open by forgetting a check in its controller. A
     * consultation account trying to write from a page gets a message back, not an error page.
     * Several domains (access.domain:technique,stock) let in an account that has the level on
     * any of them.
     */
    public function handle(Request $request, Closure $next, string ...$domains)
    {
        $user = $request->user();
        $write = ! in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true);

        foreach ($domains as $domain) {
            if ($write ? $user->peutSaisir($domain) : $user->peutConsulter($domain)) {
                return $next($request);
            }
        }

        $consulte = collect($domains)->first(fn ($domain) => $user->peutConsulter($domain));
        if ($write && $consulte && ! $request->expectsJson()) {
            return redirect()->back()->with('error', 'Accès en consultation : vous ne pouvez pas modifier '
                .(['stock' => 'le stock.', 'technique' => 'les ordres de traitement.', 'irrigation' => "l'irrigation.", 'achats' => 'les achats.'][$consulte] ?? 'le pointage.'));
        }

        abort(403);
    }
}
