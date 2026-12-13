<?php

declare(strict_types=1);

namespace App\Admin\Users\Application;

use App\Identity\Domain\User;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * E-mail d'alerte envoye a un utilisateur dont la plateforme a reinitialise le second facteur (L3-g). Dans SA langue ;
 * jamais de secret ni de lien dans le message (il previent, il ne permet rien). Mis en file par Messenger comme les
 * autres e-mails ; l'objet ne contient aucune donnee personnelle.
 */
class UserAdminMailer
{
    /** Adresse reservee (RFC 2606) tant que MAILER_FROM n'est pas defini : jamais une vraie boite. */
    private const FALLBACK_FROM = 'no-reply@emable.example';

    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly TranslatorInterface $translator,
        #[Autowire('%env(default::MAILER_FROM)%')]
        private readonly ?string $from = null,
    ) {
    }

    public function sendMfaResetNotice(User $user): void
    {
        $locale = $user->getLocale();
        $email = (new TemplatedEmail())
            ->from(new Address(null !== $this->from && '' !== $this->from ? $this->from : self::FALLBACK_FROM, 'eMable'))
            ->to($user->getEmail())
            ->subject($this->translator->trans('email.admin_mfa_reset.subject', [], 'messages', $locale))
            ->htmlTemplate('admin/users/email/mfa_reset.html.twig')
            ->locale($locale)
            ->context(['locale' => $locale]);

        $this->mailer->send($email);
    }
}
