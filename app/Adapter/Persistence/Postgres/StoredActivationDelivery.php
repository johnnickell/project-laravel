<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Postgres;

use DateTimeImmutable;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDelivery;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryClaimToken;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryFailure;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\EncryptedCredentialMaterial;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Domain\Value\Internet\EmailAddress;

/**
 * Maps the released delivery state without serializing the aggregate.
 */
final class StoredActivationDelivery extends ActivationDelivery
{
    /** @param array<string, mixed> $data */
    public static function hydrate(ActivationDeliveryId $id, UserId $user, DateTimeImmutable $expires, array $data): self
    {
        return new self(
            $id,
            $user,
            EmailAddress::fromString($data['email']),
            $data['material'] === null ? null : EncryptedCredentialMaterial::fromString($data['material']),
            $expires,
            new DateTimeImmutable($data['due']),
            CredentialDeliveryStatus::from($data['status']),
            $data['claim'] === null ? null : CredentialDeliveryClaimToken::fromString($data['claim']),
            StoredActivationGrant::date($data['claimed']),
            StoredActivationGrant::date($data['lease']),
            $data['attempts'],
            StoredActivationGrant::date($data['attempted']),
            StoredActivationGrant::date($data['outcome']),
            $data['failure'] === null ? null : CredentialDeliveryFailure::from($data['failure'])
        );
    }

    /** @return array<string, string|int|null> */
    public static function fields(ActivationDelivery $delivery): array
    {
        return [
            'email'     => $delivery->getEmail()->toString(),
            'material'  => $delivery->getEncryptedMaterial()?->reveal(),
            'due'       => StoredActivationGrant::timestamp($delivery->getDueAt()),
            'status'    => $delivery->getStatus()->value,
            'claim'     => $delivery->getClaimToken()?->toString(),
            'claimed'   => StoredActivationGrant::timestamp($delivery->getClaimedAt()),
            'lease'     => StoredActivationGrant::timestamp($delivery->getLeaseUntil()),
            'attempts'  => $delivery->getAttemptCount(),
            'attempted' => StoredActivationGrant::timestamp($delivery->getLastAttemptAt()),
            'outcome'   => StoredActivationGrant::timestamp($delivery->getLastOutcomeAt()),
            'failure'   => $delivery->getLastFailure()?->value
        ];
    }
}
