<?php

namespace App\Http\Middleware;

use App\Services\Portal\PortalAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsurePortalAccess
{
    public function handle(Request $request, Closure $next, string $portal): Response
    {
        $user = $request->user();
        abort_unless($user && app(PortalAccess::class)->allows($user, $portal), 403);

        return $next($request);
    }
}
