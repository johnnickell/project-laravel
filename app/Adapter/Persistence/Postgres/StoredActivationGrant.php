<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Postgres;

use App\Adapter\Models\ActivationGrantRecord;
use DateTimeImmutable;
use DateTimeZone;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrant;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\User\UserId;

/**
 * Maps durable invitation authority and its owned delivery together.
 */
final class StoredActivationGrant extends ActivationGrant
{
    public static function hydrate(ActivationGrantRecord $row): self
    {
        $data = json_decode($row->state, true, flags: JSON_THROW_ON_ERROR);
        $user = UserId::fromString($row->user_id);
        $expires = new DateTimeImmutable($row->expires_at);

        return new self(
            ActivationOrigin::from($data['origin']),
            ActivationGrantId::fromString($row->id),
            $user,
            $row->digest,
            $expires,
            StoredActivationDelivery::hydrate(ActivationDeliveryId::fromString($row->delivery_id), $user, $expires, $data['delivery']),
            self::date($data['consumed']),
            self::date($data['revoked']),
            (int) $row->revision,
            $row->bootstrap
        );
    }

    /** @return array<string, string|int|bool|null> */
    public static function fields(ActivationGrant $grant): array
    {
        $work = $grant->getDelivery();

        return [
            'id'              => $grant->getId()->toString(),
            'user_id'         => $grant->getUserId()->toString(),
            'delivery_id'     => $work->getId()->toString(),
            'digest'          => $grant->getCredentialHash(),
            'revision'        => $grant->getRevision(),
            'expires_at'      => self::timestamp($grant->getExpiresAt()),
            'next_attempt_at' => self::timestamp($work->getNextAttemptAt()),
            'bootstrap'       => $grant->isBootstrap(),
            'recoverable'     => $grant->isIssued() && $work->isExpirableAt($grant->getExpiresAt()),
            'state'           => json_encode([
                'origin'   => $grant->getOrigin()->value,
                'consumed' => self::timestamp($grant->getConsumedAt()),
                'revoked'  => self::timestamp($grant->getRevokedAt()),
                'delivery' => StoredActivationDelivery::fields($work)
            ], JSON_THROW_ON_ERROR)
        ];
    }

    public static function timestamp(?DateTimeImmutable $at): ?string
    {
        return $at?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP');
    }

    public static function date(?string $value): ?DateTimeImmutable
    {
        return $value === null ? null : new DateTimeImmutable($value);
    }
}
