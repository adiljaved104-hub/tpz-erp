@php
    $branding = app(\App\Services\LoginBrandingService::class)->presentation();
    $isChallenge = filled($this->userUndertakingMultiFactorAuthentication);
    $verified = ! $isChallenge && \App\Services\Security\Passkeys::enabled(request()) && session('auth_security.passwordless_mfa_proof.expires_at', 0) >= now()->timestamp;
@endphp
@include('auth.enterprise-styles')
<x-auth.enterprise-hero :verification="$isChallenge" />
<div class="tpz-auth-form-brand">
    <x-auth.enterprise-mark :branding="$branding" />
</div>
<div class="tpz-auth-form-heading">
    <h2>{{ $isChallenge ? 'Enter Verification Code' : ($verified ? 'Code verified' : 'Welcome Back') }}</h2>
    <p>{{ $isChallenge ? 'Enter the secure 6-digit code sent to your company email.' : ($verified ? 'Use your password or a passkey to finish signing in.' : 'Sign in to your TPZ ERP account') }}</p>
</div>
