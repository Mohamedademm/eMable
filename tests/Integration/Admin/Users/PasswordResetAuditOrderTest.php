<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin\Users;

use App\Admin\Users\Application\UserAdminMailer;
use App\Admin\Users\Application\UserAdminService;
use App\Identity\Ui\Mailer\IdentityMailer;
use App\Shared\Infrastructure\Audit\AuditLogger;
use App\Tests\Integration\DatabaseTestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;

/**
 * L3-g : l'audit d'un lien de reinitialisation est ecrit AVANT l'envoi. Un transport en panne (exception a l'envoi) ne
 * doit pas laisser l'action sans trace. Aucun e-mail reel : le « transport » est un double qui leve.
 */
final class PasswordResetAuditOrderTest extends DatabaseTestCase
{
    public function testTheAuditLineExistsEvenWhenTheMailTransportFails(): void
    {
        $admin = $this->newUser('reset-audit-admin');
        $admin->grantPlatformRole('ROLE_ADMIN');
        $target = $this->newUser('reset-audit-target');
        $target->markVerified($this->now);
        $this->em->flush();

        $failing = new class implements MailerInterface {
            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                throw new \RuntimeException('transport down');
            }
        };
        $container = self::getContainer();
        $service = new UserAdminService(
            $this->em,
            $container->get(AuditLogger::class),
            $container->get(ClockInterface::class),
            $container->get(ResetPasswordHelperInterface::class),
            new IdentityMailer($failing, $container->get(TranslatorInterface::class), null),
            $container->get(UserAdminMailer::class),
            $container->get(UrlGeneratorInterface::class),
            $container->get(LoggerInterface::class),
        );

        try {
            $service->sendPasswordReset($admin, $target);
            self::fail('L\'echec du transport doit remonter.');
        } catch (\RuntimeException $error) {
            self::assertSame('transport down', $error->getMessage());
        }

        self::assertSame(
            1,
            (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM audit_log WHERE action = 'admin.user.password_reset_sent' AND subject_id = ? AND actor_id = ?",
                [$target->getId()->toRfc4122(), $admin->getId()->toRfc4122()],
            ),
            'L\'audit doit etre ecrit avant l\'envoi, meme si l\'envoi echoue.',
        );
    }
}
