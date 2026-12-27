<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * The group's direction reads, never writes: any request that would change something is refused,
 * wherever its route sits (a route outside the domain groups can't be left open by a missing
 * check). Only what is its own goes through: its session and farm switch, its profile and
 * password, its notifications and the guide's card.
 */
class DirectionLectureSeule
{
    private const PERMIS = [
        'logout', 'farms.activate', 'farms.deactivate', 'profile.update', 'password.update',
        'notifications.*', 'aide.vu', 'verification.send',
    ];

    public function handle(Request $request, Closure $next)
    {
        if ($request->user()?->role !== 'direction'
            || in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)
            || $request->routeIs(...self::PERMIS)) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            abort(403, 'Accès en consultation : la direction ne modifie rien.');
        }

        return redirect()->back()->with('error', 'Accès en consultation : la direction ne modifie rien.');
    }
}
