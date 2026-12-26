<?php

namespace Tests\Feature\Authentication;

use App\Enums\EmployeeRole;
use App\Models\Employee;
use App\Models\User;
use App\Models\UserPasskey;
use App\Notifications\AuthenticationOtpNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class PasskeyAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'staging.tpzerp.cloud';

    private \OpenSSLAsymmetricKey $private;

    private string $handle;

    private string $id;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://'.self::HOST]);
        $this->withServerVariables(['HTTPS' => 'on', 'SERVER_PORT' => 443, 'HTTP_HOST' => self::HOST]);
        $this->withoutVite();
        Notification::fake();
        $this->private = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->id = random_bytes(32);
    }

    private function url(string $name): string
    {
        return 'https://'.self::HOST.route('auth.passkeys.'.$name, [], false);
    }

    private function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function response(array $options, bool $create, string $origin = 'https://'.self::HOST, int $flags = 5): array
    {
        $client = json_encode(['type' => $create ? 'webauthn.create' : 'webauthn.get', 'origin' => $origin, 'challenge' => $options['challenge']], JSON_THROW_ON_ERROR);
        $data = hash('sha256', self::HOST, true).chr($create ? 0x45 : $flags).pack('N', $create ? 0 : 1);
        if ($create) {
            $this->handle = $options['user']['id'];
            $ec = openssl_pkey_get_details($this->private)['ec'];
            $cose = hex2bin('a5010203262001215820').str_pad($ec['x'], 32, "\0", STR_PAD_LEFT).hex2bin('225820').str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
            $data .= str_repeat("\0", 16).pack('n', strlen($this->id)).$this->id.$cose;
            $attestation = hex2bin('a363666d74646e6f6e656761747453746d74a068617574684461746158').chr(strlen($data)).$data;
            $response = ['attestationObject' => $this->encode($attestation)];
        } else {
            openssl_sign($data.hash('sha256', $client, true), $signature, $this->private, OPENSSL_ALGO_SHA256);
            $response = ['authenticatorData' => $this->encode($data), 'signature' => $this->encode($signature), 'userHandle' => $this->handle];
        }

        return ['type' => 'public-key', 'id' => $this->encode($this->id), 'rawId' => $this->encode($this->id), 'response' => $response + ['clientDataJSON' => $this->encode($client)]];
    }

    private function enroll(EmployeeRole $role = EmployeeRole::Staff): User
    {
        $user = User::factory()->create(['email' => 'passkey-test@techpointzone.com']);
        Employee::factory()->for($user)->role($role)->create(['status' => true, 'email' => $user->email]);
        $this->actingAs($user);
        $this->postJson($this->url('authorize'), ['password' => 'password'])->assertOk();
        $code = Notification::sent($user, AuthenticationOtpNotification::class)->sole()->code;
        $options = $this->postJson($this->url('enroll'), ['code' => $code])->assertOk()->assertJsonPath('authenticatorSelection.userVerification', 'required')->json();
        $this->postJson($this->url('save'), $this->response($options, true))->assertOk();
        $this->assertDatabaseCount('user_passkeys', 1);
        $this->assertStringNotContainsString($this->handle, UserPasskey::sole()->getRawOriginal('record'));
        Auth::forgetGuards();
        $this->app['session']->flush();

        return $user;
    }

    private function assertion(string $origin = 'https://'.self::HOST, int $flags = 5): array
    {
        $options = $this->postJson($this->url('start'))->assertOk()->assertJsonPath('rpId', self::HOST)->assertJsonPath('userVerification', 'required')->json();

        return $this->response($options, false, $origin, $flags);
    }

    public function test_employee_can_sign_in_with_a_verified_passkey(): void
    {
        $user = $this->enroll();
        $this->postJson($this->url('finish'), $this->assertion())->assertOk()->assertJsonPath('redirect', route('portal.employee'));
        $this->assertAuthenticatedAs($user);
    }

    public static function protectedAccounts(): array
    {
        return [
            'owner' => [EmployeeRole::Owner, 'management'],
            'admin' => [EmployeeRole::Admin, 'management'],
            'manager' => [EmployeeRole::Manager, 'management'],
            'employee with optional MFA' => [EmployeeRole::Staff, 'employee'],
        ];
    }

    #[DataProvider('protectedAccounts')]
    public function test_privileged_login_needs_same_user_otp_before_passkey(EmployeeRole $role, string $portal): void
    {
        $user = $this->enroll($role);
        if ($role === EmployeeRole::Staff) {
            $user->forceFill(['email_two_factor_enabled_at' => now()])->save();
        }
        $this->postJson($this->url('finish'), $this->assertion())->assertForbidden();
        $this->assertGuest();
        $this->withSession(['auth_security.passwordless_mfa_proof' => ['user_id' => $user->id + 1, 'expires_at' => now()->addMinute()->timestamp]]);
        $this->postJson($this->url('finish'), $this->assertion())->assertForbidden();
        $this->withSession(['auth_security.passwordless_mfa_proof' => ['user_id' => $user->id, 'expires_at' => now()->subSecond()->timestamp]]);
        $this->postJson($this->url('finish'), $this->assertion())->assertForbidden();
        $this->post('https://'.self::HOST.route('auth.otp.send', [], false), ['email' => $user->email, 'passkey' => '1'])->assertRedirect();
        $code = Notification::sent($user, AuthenticationOtpNotification::class)->last()->code;
        $this->post('https://'.self::HOST.route('auth.otp.verify.submit', [], false), ['code' => $code])->assertRedirect(route('auth.passkeys.login'));
        $this->postJson($this->url('finish'), $this->assertion())->assertOk()->assertJsonPath('redirect', route('portal.'.$portal))->assertSessionMissing('auth_security.passwordless_mfa_proof');
        $this->assertAuthenticatedAs($user);
    }

    public function test_wrong_origin_missing_user_verification_replay_and_rotated_password_are_rejected(): void
    {
        $user = $this->enroll();
        $this->postJson($this->url('finish'), $this->assertion('https://tpzerp.cloud'))->assertForbidden();
        $this->postJson($this->url('finish'), $this->assertion(flags: 1))->assertForbidden();
        $payload = $this->assertion();
        $this->postJson($this->url('finish'), $this->assertion())->assertOk();
        Auth::forgetGuards();
        $this->app['session']->flush();
        $this->postJson($this->url('finish'), $payload)->assertForbidden();
        $user->update(['password' => 'new-demo-password']);
        $this->postJson($this->url('finish'), $this->assertion())->assertForbidden();
        $this->assertGuest();
    }

    public function test_other_hosts_and_unauthorized_enrollment_are_blocked(): void
    {
        $this->postJson('https://tpzerp.cloud/admin/login/passkey/start')->assertNotFound();
        $this->postJson($this->url('enroll'), ['code' => '000000'])->assertUnauthorized();
        $this->assertDatabaseCount('user_passkeys', 0);
    }

    public function test_management_requires_fresh_confirmation_and_only_removes_own_key(): void
    {
        $user = $this->enroll();
        $this->actingAs($user);
        $this->get($this->url('manage'))->assertOk()->assertSee('Manage passkeys')->assertDontSee($this->encode($this->id));
        $this->postJson($this->url('authorize'), ['password' => 'invalid'])->assertForbidden();
        $this->postJson($this->url('remove'), ['id' => UserPasskey::sole()->id, 'code' => '000000'])->assertForbidden();
        $this->travel(61)->seconds();
        $this->postJson($this->url('authorize'), ['password' => 'password'])->assertOk();
        $code = Notification::sent($user, AuthenticationOtpNotification::class)->last()->code;
        $this->postJson($this->url('remove'), ['id' => UserPasskey::sole()->id, 'code' => $code])->assertOk();
        $this->assertDatabaseCount('user_passkeys', 0);
    }

    public function test_login_page_offers_password_fallback_without_a_challenge(): void
    {
        $this->get($this->url('login'))->assertOk()->assertSee('Use a password instead')->assertSee('Verify email first');
        $this->postJson($this->url('finish'))->assertForbidden();
        $this->assertGuest();
    }
}
