<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePortalAccess
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user?->isPortalUser() && ! $request->routeIs('logout')) {
            abort_unless($user->canAccessPortal() && $request->routeIs('portal.*'), 403);
        }

        return $next($request);
    }
}
