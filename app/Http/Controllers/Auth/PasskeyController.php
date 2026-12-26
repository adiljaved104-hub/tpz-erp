<?php

namespace App\Http\Controllers\Auth;

use App\Auth\EmailOtpAuthenticationProvider;
use App\Enums\AuthenticationOtpPurpose;
use App\Exceptions\OtpChallengeException;
use App\Models\User;
use App\Models\UserPasskey;
use App\Services\ActivityLogger;
use App\Services\AuthenticationOtpService;
use App\Services\LoginBrandingService;
use App\Services\Portal\PortalAccess;
use App\Services\Security\LoginAttemptService;
use App\Services\Security\Passkeys;
use App\Services\Security\PasswordAgeService;
use App\Services\Security\WebInactivityService;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Throwable;

final class PasskeyController extends Controller
{
    public function __construct(private readonly Passkeys $keys, private readonly AuthenticationOtpService $otp, private readonly LoginAttemptService $attempts) {}

    private function gate(Request $request): void
    {
        abort_unless(Passkeys::enabled($request), 404);
    }

    private function eligible(Request $request, User $user): void
    {
        abort_unless($this->otp->isEligible($user) && $user->canAccessPanel(filament()->getPanel('admin'))
            && ! app(PasswordAgeService::class)->isExpired($user)
            && ! $this->attempts->isLocked($user->email, $request->ip()), 403);
    }

    public function login(Request $request, LoginBrandingService $branding)
    {
        $this->gate($request);

        return response()->view('auth.passkeys', ['branding' => $branding->presentation(), 'keys' => null])->header('Cache-Control', 'no-store');
    }

    public function manage(Request $request, LoginBrandingService $branding)
    {
        $this->gate($request);
        $this->eligible($request, $request->user());
        $keys = UserPasskey::where('user_id', $request->user()->id)->get(['id', 'created_at']);

        return response()->view('auth.passkeys', ['branding' => $branding->presentation(), 'keys' => $keys])->header('Cache-Control', 'no-store');
    }

    private function issue(Request $request, ?User $user): array
    {
        $challenge = random_bytes(32);
        $request->session()->put('passkey.challenge', [
            'bytes' => base64_encode($challenge), 'expires' => now()->addSeconds(90)->timestamp,
            'user' => $user?->id, 'password' => $user ? hash('sha256', $user->getAuthPassword()) : null,
        ]);

        return $this->keys->options($user, $challenge);
    }

    private function consume(Request $request, ?User $user): string
    {
        $value = $request->session()->pull('passkey.challenge');
        abort_unless(is_array($value) && $value['user'] === $user?->id && $value['expires'] >= now()->timestamp
            && (! $user || hash_equals($value['password'], hash('sha256', $user->getAuthPassword()))), 403);

        return base64_decode($value['bytes'], true);
    }

    public function start(Request $request): array
    {
        $this->gate($request);

        return $this->issue($request, null);
    }

    public function authorizeChange(Request $request): array
    {
        $this->gate($request);
        $user = $request->user();
        $this->eligible($request, $user);
        $request->session()->forget(['passkey.confirm', 'passkey.challenge']);
        $password = $request->input('password');
        if (! is_string($password) || strlen($password) > 1024 || ! Hash::check($password, $user->getAuthPassword())) {
            $this->attempts->recordFailure($user->email, $request->ip(), $user, 'passkey');
            abort(403);
        }
        try {
            $otp = $this->otp->issue($user, AuthenticationOtpPurpose::TwoFactor, $request->ip());
        } catch (OtpChallengeException) {
            abort(429);
        }
        $request->session()->put('passkey.confirm', ['id' => $otp->id, 'user' => $user->id, 'password' => hash('sha256', $user->getAuthPassword())]);

        return ['sent' => true];
    }

    private function confirm(Request $request): User
    {
        $this->gate($request);
        $user = $request->user();
        $this->eligible($request, $user);
        $proof = $request->session()->pull('passkey.confirm');
        $code = $request->input('code');
        abort_unless(is_array($proof) && $proof['user'] === $user->id && hash_equals($proof['password'], hash('sha256', $user->getAuthPassword()))
            && is_string($code) && preg_match('/^[0-9]{6}$/D', $code)
            && $this->otp->verify($proof['id'], AuthenticationOtpPurpose::TwoFactor, $code)?->id === $user->id, 403);

        return $user;
    }

    public function enroll(Request $request): array
    {
        return $this->issue($request, $this->confirm($request));
    }

    public function remove(Request $request): array
    {
        $user = $this->confirm($request);
        $id = $request->input('id');
        abort_unless(is_int($id) && $id > 0, 422);
        DB::transaction(function () use ($user, $id): void {
            abort_unless(UserPasskey::where('user_id', $user->id)->whereKey($id)->delete() === 1, 404);
            app(ActivityLogger::class)->log('auth_security.passkey_removed', $user, $user);
        });

        return ['redirect' => route('auth.passkeys.manage')];
    }

    private function credential(Request $request)
    {
        abort_unless($request->isJson() && strlen($request->getContent()) <= 32768, 422);

        return $this->keys->credential($request->getContent());
    }

    public function save(Request $request): array
    {
        $this->gate($request);
        $user = $request->user();
        $this->eligible($request, $user);
        $challenge = $this->consume($request, $user);
        try {
            DB::transaction(function () use ($user, $request, $challenge): void {
                $this->keys->register($user, $this->credential($request), $challenge);
                app(ActivityLogger::class)->log('auth_security.passkey_added', $user, $user);
            });
        } catch (Throwable) {
            abort(422);
        }

        return ['redirect' => route('auth.passkeys.manage')];
    }

    public function finish(Request $request): array
    {
        $this->gate($request);
        $challenge = $this->consume($request, null);
        $proof = $request->session()->get('auth_security.passwordless_mfa_proof');
        try {
            $credential = $this->credential($request);
            $user = DB::transaction(function () use ($request, $credential, $challenge, $proof): User {
                $key = UserPasskey::where('credential_digest', hash('sha256', $credential->rawId))->lockForUpdate()->firstOrFail();
                $user = User::with('employee')->lockForUpdate()->findOrFail($key->user_id);
                $this->eligible($request, $user);
                abort_if(($proof !== null || app(EmailOtpAuthenticationProvider::class)->isEnabled($user))
                    && (! is_array($proof) || $proof['user_id'] !== $user->id || $proof['expires_at'] < now()->timestamp), 403);
                $this->keys->verify($user, $key, $credential, $challenge);
                app(ActivityLogger::class)->log('auth_security.passkey_login', $user, $user);

                return $user;
            });
        } catch (Throwable) {
            abort(403);
        }
        $request->session()->forget(['auth_security.passwordless_mfa_proof', 'auth_otp.login_challenge', 'auth_otp.choose_passkey', 'url.intended']);
        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put(WebInactivityService::SESSION_KEY, now()->timestamp);

        return ['redirect' => route('portal.'.app(PortalAccess::class)->portalFor($user))];
    }
}
