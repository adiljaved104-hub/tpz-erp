@extends('auth.layout')

@section('content')
    <div class="tpz-auth-otp-form" id="passkey-panel" data-token="{{ csrf_token() }}"
         data-start="{{ route('auth.passkeys.start') }}" data-finish="{{ route('auth.passkeys.finish') }}"
         data-authorize="{{ route('auth.passkeys.authorize') }}" data-enroll="{{ route('auth.passkeys.enroll') }}"
         data-save="{{ route('auth.passkeys.save') }}" data-remove="{{ route('auth.passkeys.remove') }}">
        @if($keys === null)
            <h2>Sign in with a passkey</h2>
            <p>Use your registered device or security key. If your account requires email verification, verify your email first.</p>
            <x-filament::button type="button" class="tpz-auth-submit" data-action="login">Use a passkey</x-filament::button>
            <x-filament::link :href="route('auth.otp.request', ['passkey' => 1])">Verify email first</x-filament::link>
            <x-filament::link :href="route('filament.admin.auth.login')">Use a password instead</x-filament::link>
        @else
            <h2>Manage passkeys</h2>
            <p>Confirm your password and email code to add or remove a passkey. Use only a device you control. Changing your password invalidates existing passkeys.</p>
            <label>Current password <x-filament::input.wrapper><x-filament::input type="password" id="passkey-password" autocomplete="current-password" /></x-filament::input.wrapper></label>
            <x-filament::button type="button" data-action="authorize">Send email code</x-filament::button>
            <label>Email code <x-filament::input.wrapper><x-filament::input id="passkey-code" inputmode="numeric" maxlength="6" autocomplete="one-time-code" /></x-filament::input.wrapper></label>
            <x-filament::button type="button" data-action="enroll" class="tpz-auth-submit">Add passkey</x-filament::button>
            @foreach($keys as $key)
                <div>Passkey #{{ $key->id }} · {{ $key->created_at->format('d M Y, H:i') }}
                    <x-filament::button type="button" color="gray" data-action="remove" data-id="{{ $key->id }}">Remove</x-filament::button>
                </div>
            @endforeach
            <x-filament::link :href="route('portal.'.app(\App\Services\Portal\PortalAccess::class)->portalFor(auth()->user()))">Back to dashboard</x-filament::link>
        @endif
        <p role="status" aria-live="polite" id="passkey-status"></p>
    </div>
    <script src="{{ asset('js/erp-passkeys.js') }}" defer></script>
@endsection
