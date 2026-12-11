<?php

declare(strict_types=1);

namespace App\Identity\Ui\Mailer;

use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * E-mails transactionnels du module Identity. Envoi via Messenger (asynchrone, L1-d) :
 * le gabarit est rendu ici, dans la langue du destinataire, puis mis en file.
 *
 * Gabarits : templates/email/identity/{name}.html.twig ; sujet : cle "email.{name}.subject".
 */
final class IdentityMailer
{
    public const VERIFY_EMAIL = 'verify_email';
    public const ACCOUNT_EXISTS = 'account_exists';
    public const RESET_PASSWORD = 'reset_password';
    public const EMAIL_CHANGE_VERIFY = 'email_change_verify';
    public const EMAIL_CHANGE_NOTICE = 'email_change_notice';
    public const INVITATION = 'invitation';

    private const TEMPLATES = [
        self::VERIFY_EMAIL,
        self::ACCOUNT_EXISTS,
        self::RESET_PASSWORD,
        self::EMAIL_CHANGE_VERIFY,
        self::EMAIL_CHANGE_NOTICE,
        self::INVITATION,
    ];

    /** Adresse reservee (RFC 2606) tant que MAILER_FROM n'est pas defini : jamais une vraie boite. */
    private const FALLBACK_FROM = 'no-reply@emable.example';

    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly TranslatorInterface $translator,
        #[Autowire('%env(default::MAILER_FROM)%')]
        private readonly ?string $from = null,
    ) {
    }

    /**
     * @param array<string, mixed>  $context           variables du gabarit (jamais de secret autre que le lien a usage unique)
     * @param array<string, scalar> $subjectParameters
     */
    public function send(string $to, string $name, string $locale, array $context = [], array $subjectParameters = []): void
    {
        if (!\in_array($name, self::TEMPLATES, true)) {
            throw new \InvalidArgumentException(\sprintf('Unknown identity e-mail "%s".', $name));
        }

        $email = (new TemplatedEmail())
            ->from(new Address(null !== $this->from && '' !== $this->from ? $this->from : self::FALLBACK_FROM, 'eMable'))
            ->to($to)
            ->subject($this->translator->trans('email.'.$name.'.subject', $subjectParameters, 'messages', $locale))
            ->htmlTemplate('email/identity/'.$name.'.html.twig')
            ->locale($locale)
            ->context([...$context, 'locale' => $locale]);

        $this->mailer->send($email);
    }
}
