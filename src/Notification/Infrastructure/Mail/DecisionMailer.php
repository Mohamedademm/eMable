<?php

declare(strict_types=1);

namespace App\Notification\Infrastructure\Mail;

use App\Notification\Domain\Notification;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * E-mail d'une decision de moderation (L3-d) : gabarit templates/email/moderation/decision.html.twig, rendu dans la
 * LANGUE DE L'UTILISATEUR (User::getLocale), puis mis en file par le Mailer (SendEmailMessage, transport async).
 *
 * L'objet du message est une phrase fixe traduite (cle "email.moderation.<decision>.subject") : jamais de motif,
 * de titre ni d'adresse dedans. Le motif n'apparait que dans le corps, echappe par Twig.
 */
final class DecisionMailer
{
    /** Adresse reservee (RFC 2606) tant que MAILER_FROM n'est pas defini : jamais une vraie boite. */
    private const FALLBACK_FROM = 'no-reply@emable.example';
    private const SUPPORTED_LOCALES = ['fr', 'ar', 'en'];

    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly TranslatorInterface $translator,
        private readonly UrlGeneratorInterface $urls,
        #[Autowire('%env(default::MAILER_FROM)%')]
        private readonly ?string $from = null,
    ) {
    }

    /**
     * @throws \Symfony\Component\Mailer\Exception\TransportExceptionInterface la relance est a la charge de Messenger
     */
    public function send(Notification $notification): void
    {
        $user = $notification->getUser();
        $locale = \in_array($user->getLocale(), self::SUPPORTED_LOCALES, true) ? $user->getLocale() : 'fr';
        $decision = substr($notification->getType(), \strlen('listing.'));
        $payload = $notification->getPayload();

        $email = (new TemplatedEmail())
            ->from(new Address(null !== $this->from && '' !== $this->from ? $this->from : self::FALLBACK_FROM, 'eMable'))
            ->to($user->getEmail())
            ->subject($this->translator->trans('email.moderation.'.$decision.'.subject', [], 'messages', $locale))
            ->htmlTemplate('email/moderation/decision.html.twig')
            ->locale($locale)
            ->context([
                'locale' => $locale,
                'decision' => $decision,
                'reference' => $payload['reference'] ?? '',
                'reason' => $payload['reason'] ?? null,
                'listings_url' => $this->urls->generate('app_my_listings', ['_locale' => $locale], UrlGeneratorInterface::ABSOLUTE_URL),
            ]);

        $this->mailer->send($email);
    }
}
