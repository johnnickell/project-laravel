<?php

declare(strict_types=1);

namespace App\Adapter\Mail;

use Fight\AccessControl\Application\AccessControl\ActivationGrant\Service\ActivationCredentialGenerator;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\Service\InvitationDeliveryCipher;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationCredential;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\EncryptedCredentialMaterial;
use Illuminate\Contracts\Encryption\StringEncrypter;
use SensitiveParameter;

/**
 * Creates opaque credentials and protects the recoverable copy with Laravel encryption.
 */
final readonly class InvitationSecrets implements ActivationCredentialGenerator, InvitationDeliveryCipher
{
    public function __construct(private StringEncrypter $cipher)
    {
    }

    public function generate(): ActivationCredential
    {
        return ActivationCredential::fromString(bin2hex(random_bytes(32)));
    }

    public function encrypt(#[SensitiveParameter] string $plaintext): string
    {
        return $this->cipher->encryptString($plaintext);
    }

    public function decrypt(EncryptedCredentialMaterial $encryptedMaterial): string
    {
        return $this->cipher->decryptString($encryptedMaterial->reveal());
    }
}
