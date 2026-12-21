<?php

namespace App\Http\Responses\Auth;

use App\Services\Portal\PortalAccess;
use Filament\Auth\Http\Responses\Contracts\LoginResponse as LoginResponseContract;
use Illuminate\Http\RedirectResponse;
use Livewire\Features\SupportRedirects\Redirector;

class LoginResponse implements LoginResponseContract
{
    public function toResponse($request): RedirectResponse|Redirector
    {
        return redirect()->to(route('portal.'.app(PortalAccess::class)->portalFor($request->user())));
    }
}
