<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Identity\Domain\User;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

/**
 * Oracle temporel au login (verdict Lot 1) : pour une adresse INCONNUE, Symfony echoue avant tout
 * hachage, donc la reponse est nettement plus rapide que pour une adresse connue (le hachage du mot de
 * passe coute des dizaines de millisecondes) et revele l'existence du compte.
 *
 * Ici, quand l'utilisateur est introuvable, on paie le MEME cout de hachage (algorithme "auto" du projet,
 * meme facteur de cout) sur le mot de passe saisi, puis on laisse l'exception d'origine suivre son cours :
 * le message d'erreur reste generique. Priorite 300 : apres le limiteur (2080), le CSRF (512) et le
 * chargeur d'utilisateur (1024), AVANT UserCheckerListener (256) qui leve UserNotFoundException.
 */
final class UnknownUserTimingSubscriber implements EventSubscriberInterface
{
    public const PRIORITY = 300;

    private const PADDING = 'unknown-user-timing-padding';

    public function __construct(private readonly PasswordHasherFactoryInterface $hasherFactory)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [CheckPassportEvent::class => ['onCheckPassport', self::PRIORITY]];
    }

    public function onCheckPassport(CheckPassportEvent $event): void
    {
        $passport = $event->getPassport();
        if (!$passport->hasBadge(PasswordCredentials::class)) {
            return;
        }

        try {
            $passport->getUser();
        } catch (UserNotFoundException) {
            // Meme algorithme et meme cout que pour un vrai compte ; le resultat est jete.
            // Texte fixe : un mot de passe tres long ne doit pas declencher une erreur differente.
            $this->hasherFactory->getPasswordHasher(User::class)->hash(self::PADDING);
        }
    }
}
