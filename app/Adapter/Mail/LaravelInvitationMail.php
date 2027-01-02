<?php

declare(strict_types=1);

namespace App\Adapter\Mail;

use Fight\AccessControl\Application\AccessControl\CredentialDelivery\Service\CredentialDeliveryInvocation;
use Fight\AccessControl\Application\AccessControl\CredentialDelivery\Service\CredentialDeliveryOutcome;
use Fight\AccessControl\Application\AccessControl\CredentialDelivery\Service\CredentialDeliveryProvider;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantRepository;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Mail\Factory;
use Illuminate\Mail\Message;
use Throwable;

/**
 * Sends private invitation mail using a deployment-selected, finite-time SMTP mailer.
 */
final readonly class LaravelInvitationMail implements CredentialDeliveryProvider
{
    public function __construct(
        private Factory $mail,
        private Repository $config,
        private ActivationGrantRepository $grants
    ) {
    }

    public function deliver(CredentialDeliveryInvocation $invocation): CredentialDeliveryOutcome
    {
        if ($invocation->getPurpose() !== 'activation' || $invocation->getActivationOrigin() !== ActivationOrigin::PRIVATE_INVITATION) {
            return CredentialDeliveryOutcome::PERMANENT_FAILURE;
        }
        $origin = (string) $this->config->get('app.url');
        $parts = parse_url($origin);
        $mailer = (string) $this->config->get('mail.default');
        if (
            ($parts['scheme'] ?? null) !== 'https' || ! isset($parts['host']) || isset($parts['user'])
            || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || ! in_array($parts['path'] ?? '', ['', '/'], true)
            || $this->config->get('mail.mailers.'.$mailer.'.transport') !== 'smtp'
            || $this->config->get('mail.mailers.'.$mailer.'.url')
            || $this->config->get('mail.mailers.'.$mailer.'.timeout') !== 10
        ) {
            return CredentialDeliveryOutcome::RETRYABLE_FAILURE;
        }
        try {
            $deliveryId = ActivationDeliveryId::fromString($invocation->getIdempotencyId());
            $grant = $this->grants->getByDeliveryId($deliveryId);
            $delivery = $grant?->getDelivery();
            if (
                $grant?->getOrigin() !== ActivationOrigin::PRIVATE_INVITATION
                || $delivery?->getStatus() !== CredentialDeliveryStatus::CLAIMED
                || ! $delivery->getId()->equals($deliveryId)
                || $delivery->getEmail()->canonical() !== $invocation->getEmail()->canonical()
            ) {
                return CredentialDeliveryOutcome::RETRYABLE_FAILURE;
            }
            $link = rtrim($origin, '/').'/activate#'.http_build_query([
                'user_id'    => $grant->getUserId()->toString(),
                'credential' => $invocation->getCredential()
            ], encoding_type: PHP_QUERY_RFC3986);
            [$intro, $subject] = $grant->isBootstrap() ? [
                'You have been invited to set up the first administrator account.',
                'Activate your Fight administrator account'
            ] : [
                'You have been invited to join Fight.',
                'Activate your Fight account'
            ];
            $sent = $this->mail->mailer($mailer)->raw(
                $intro."\n\nActivate your account: ".$link,
                static function (Message $message) use ($invocation, $subject): void {
                    $message->to($invocation->getEmail()->toString())->subject($subject);
                }
            );

            return $sent === null ? CredentialDeliveryOutcome::RETRYABLE_FAILURE : CredentialDeliveryOutcome::DELIVERED;
        } catch (Throwable) {
            return CredentialDeliveryOutcome::RETRYABLE_FAILURE;
        }
    }
}
