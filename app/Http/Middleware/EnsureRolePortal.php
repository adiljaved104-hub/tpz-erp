<?php

namespace App\Http\Middleware;

use App\Services\Portal\PortalAccess;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\Response;

final class EnsureRolePortal
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_unless($user, 403);
        $portal = app(PortalAccess::class)->portalFor($user);
        $panel = Filament::getCurrentOrDefaultPanel()->getId();

        if ($panel === 'admin') {
            // Never execute an old page's Livewire snapshot or a legacy write.
            abort_if(Livewire::isLivewireRequest() || ! $request->isMethodSafe(), 403);
            $name = (string) $request->route()?->getName();
            abort_unless(str_starts_with($name, 'filament.admin.'), 403);
            $destination = 'filament.'.$portal.'.'.substr($name, strlen('filament.admin.'));
            abort_unless(Route::has($destination), 404);

            return new RedirectResponse(route($destination, array_merge($request->query(), $request->route()->parameters())));
        }

        abort_unless($panel === $portal, 403);

        return $next($request);
    }
}
