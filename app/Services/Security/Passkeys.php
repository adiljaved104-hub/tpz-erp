<?php

namespace App\Services\Security;

use App\Models\User;
use App\Models\UserPasskey;
use Illuminate\Http\Request;
use Symfony\Component\Serializer\SerializerInterface;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;

final class Passkeys
{
    private const HOST = 'staging.tpzerp.cloud';

    private readonly SerializerInterface $serializer;

    private readonly CeremonyStepManagerFactory $ceremony;

    public function __construct()
    {
        $this->serializer = (new WebauthnSerializerFactory(AttestationStatementSupportManager::create()))->create();
        $this->ceremony = new CeremonyStepManagerFactory;
        $this->ceremony->setAllowedOrigins(['https://'.self::HOST]);
    }

    public static function enabled(Request $request): bool
    {
        return $request->getSchemeAndHttpHost() === 'https://'.self::HOST
            && rtrim(config('app.url'), '/') === 'https://'.self::HOST
            && config('session.driver') !== 'cookie';
    }

    private function handle(User $user): string
    {
        return hash_hmac('sha256', self::HOST.':'.$user->id, config('app.key'), true);
    }

    public function options(?User $user, string $challenge): array
    {
        return json_decode($this->serializer->serialize($this->requestOptions($user, $challenge), 'json'), true, flags: JSON_THROW_ON_ERROR);
    }

    private function requestOptions(?User $user, string $challenge): PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions
    {
        return $user ? PublicKeyCredentialCreationOptions::create(
            PublicKeyCredentialRpEntity::create('TPZ ERP Staging', self::HOST),
            PublicKeyCredentialUserEntity::create($user->email, $this->handle($user), $user->email),
            $challenge,
            [PublicKeyCredentialParameters::create('public-key', -7), PublicKeyCredentialParameters::create('public-key', -257)],
            AuthenticatorSelectionCriteria::create(userVerification: 'required', residentKey: 'required'),
            'none',
            timeout: 60000,
        ) : PublicKeyCredentialRequestOptions::create($challenge, self::HOST, userVerification: 'required', timeout: 60000);

    }

    public function credential(#[\SensitiveParameter] string $payload): PublicKeyCredential
    {
        return $this->serializer->deserialize($payload, PublicKeyCredential::class, 'json');
    }

    public function register(User $user, PublicKeyCredential $credential, string $challenge): UserPasskey
    {
        if (! $credential->response instanceof AuthenticatorAttestationResponse) {
            throw new \UnexpectedValueException;
        }
        $options = $this->requestOptions($user, $challenge);
        $record = AuthenticatorAttestationResponseValidator::create($this->ceremony->creationCeremony())
            ->check($credential->response, $options, self::HOST);
        if (! hash_equals($record->publicKeyCredentialId, $credential->rawId)) {
            throw new \UnexpectedValueException;
        }

        return UserPasskey::create([
            'user_id' => $user->id,
            'credential_digest' => hash('sha256', $credential->rawId),
            'record' => $this->stored($record, $user),
        ]);
    }

    private function stored(CredentialRecord $record, User $user): array
    {
        return ['public' => $this->serializer->serialize($record, 'json'), 'password_version' => hash('sha256', $user->getAuthPassword())];
    }

    public function verify(User $user, UserPasskey $key, PublicKeyCredential $credential, string $challenge): void
    {
        if (! $credential->response instanceof AuthenticatorAssertionResponse
            || ! hash_equals($key->record['password_version'], hash('sha256', $user->getAuthPassword()))) {
            throw new \UnexpectedValueException;
        }
        $record = $this->serializer->deserialize($key->record['public'], CredentialRecord::class, 'json');
        if (! hash_equals($record->publicKeyCredentialId, $credential->rawId) || ! hash_equals($record->userHandle, $this->handle($user))) {
            throw new \UnexpectedValueException;
        }
        $options = $this->requestOptions(null, $challenge);
        $updated = AuthenticatorAssertionResponseValidator::create($this->ceremony->requestCeremony())
            ->check($record, $credential->response, $options, self::HOST, null);
        $key->update(['record' => $this->stored($updated, $user)]);
    }
}
