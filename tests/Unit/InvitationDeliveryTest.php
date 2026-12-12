<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Mail\InvitationSecrets;
use App\Adapter\Mail\LaravelInvitationMail;
use App\Adapter\Queue\PrivateInvitationDelivery;
use Fight\AccessControl\Application\AccessControl\CredentialDelivery\Service\CredentialDeliveryInvocation;
use Fight\AccessControl\Application\AccessControl\CredentialDelivery\Service\CredentialDeliveryOutcome;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\DeliverUserInvitation;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\EncryptedCredentialMaterial;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\CommandHandler;
use Fight\Common\Domain\Messaging\Command\CommandMessage;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Mail\Factory;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Encryption\Encrypter;
use Illuminate\Mail\Message;
use Illuminate\Mail\SentMessage;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage as TransportMessage;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

final class InvitationDeliveryTest extends TestCase
{
    public function test_delivery_cipher_recovers_the_generated_credential_only_after_decryption(): void
    {
        $secrets = new InvitationSecrets(new Encrypter(str_repeat('K', 32), 'aes-256-cbc'));
        $credential = $secrets->generate()->toString();
        $encrypted = $secrets->encrypt($credential);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $credential);
        self::assertStringNotContainsString($credential, $encrypted);
        self::assertSame($credential, $secrets->decrypt(EncryptedCredentialMaterial::fromString($encrypted)));
    }

    public function test_mail_uses_the_configured_https_origin_and_transport(): void
    {
        $invocation = self::invitation();
        $factory = self::createMock(Factory::class);
        $smtp = self::createMock(Mailer::class);
        $factory->expects(self::once())->method('mailer')->with('private')->willReturn($smtp);
        $smtp->expects(self::once())->method('raw')->willReturnCallback(static function (string $text, callable $build): SentMessage {
            self::assertStringContainsString('https://app.example.test/activate#delivery=opaque-delivery&credential=synthetic-proof', $text);
            $from = new Address('from@example.test');
            $email = new Email()->from($from)->text($text);
            $build(new Message($email));
            self::assertSame('admin@example.test', $email->getTo()[0]->getAddress());
            self::assertSame('Activate your Fight administrator account', $email->getSubject());

            return new SentMessage(new TransportMessage($email, new Envelope($from, $email->getTo())));
        });

        self::assertSame(CredentialDeliveryOutcome::DELIVERED, new LaravelInvitationMail($factory, self::config())->deliver($invocation));
    }

    public function test_insecure_origin_and_non_smtp_mail_never_render_the_invitation(): void
    {
        $factory = self::createMock(Factory::class);
        $factory->expects(self::never())->method('mailer');
        $config = self::config();
        $config->set('app.url', 'http://app.example.test');
        $mail = new LaravelInvitationMail($factory, $config);
        self::assertSame(CredentialDeliveryOutcome::RETRYABLE_FAILURE, $mail->deliver(self::invitation()));
        $config->set('app.url', 'https://app.example.test');
        $config->set('mail.mailers.private.transport', 'log');
        self::assertSame(CredentialDeliveryOutcome::RETRYABLE_FAILURE, $mail->deliver(self::invitation()));
        self::assertSame(CredentialDeliveryOutcome::PERMANENT_FAILURE, $mail->deliver(self::invitation(ActivationOrigin::REGISTRATION)));
    }

    public function test_mail_transport_failure_leaves_work_retryable_without_the_original_error(): void
    {
        $factory = self::createStub(Factory::class);
        $factory->method('mailer')->willThrowException(new RuntimeException('private downstream details'));
        self::assertSame(CredentialDeliveryOutcome::RETRYABLE_FAILURE, new LaravelInvitationMail($factory, self::config())->deliver(self::invitation()));
    }

    public function test_worker_cannot_be_registered_without_naming_its_packaged_command(): void
    {
        $this->expectExceptionMessage('specific packaged command');
        PrivateInvitationDelivery::commandRegistration();
    }

    public function test_worker_redacts_unexpected_failures_and_accepts_stale_signals(): void
    {
        $handler = self::createStub(CommandHandler::class);
        $handler->method('handle')->willThrowException(new StateConflict('already handled'));
        $message = CommandMessage::create(new DeliverUserInvitation(SystemId::generate(), UserId::generate(), ActivationDeliveryId::generate()));
        new PrivateInvitationDelivery($handler)->handle($message);

        $failed = self::createStub(CommandHandler::class);
        $failed->method('handle')->willThrowException(new RuntimeException('private query details'));
        try {
            new PrivateInvitationDelivery($failed)->handle($message);
            self::fail('Expected a safe worker failure.');
        } catch (RuntimeException $error) {
            self::assertSame('Invitation worker failed; consult the safe delivery status.', $error->getMessage());
            self::assertNull($error->getPrevious());
        }
    }

    private static function invitation(ActivationOrigin $origin = ActivationOrigin::PRIVATE_INVITATION): CredentialDeliveryInvocation
    {
        return new CredentialDeliveryInvocation('activation', 'opaque-delivery', EmailAddress::fromString('admin@example.test'), 'synthetic-proof', $origin);
    }

    private static function config(): Repository
    {
        $config = new Repository();
        $config->set('app.url', 'https://app.example.test');
        $config->set('mail.default', 'private');
        $config->set('mail.mailers.private', ['transport' => 'smtp', 'timeout' => 10]);

        return $config;
    }
}
