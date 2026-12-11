<?php

declare(strict_types=1);

namespace App\Identity\Application;

use App\Identity\Domain\Membership;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Uid\Uuid;

/**
 * Organisation active de la session (selecteur d'organisation).
 *
 * La valeur en session n'est qu'une PREFERENCE : a chaque requete,
 * ActiveOrganizationFilterSubscriber verifie l'adhesion avant d'ouvrir le filtre.
 * set() exige une Membership, c'est-a-dire la preuve que l'utilisateur est membre.
 */
final class ActiveOrganization
{
    public const SESSION_KEY = 'identity.active_organization';

    private ?Membership $resolved = null;

    public function __construct(private readonly RequestStack $requestStack)
    {
    }

    /**
     * Identifiant demande en session (non verifie). N'ouvre pas de session pour un visiteur anonyme.
     */
    public function requestedOrganizationId(): ?Uuid
    {
        $request = $this->requestStack->getMainRequest();
        if (null === $request || !$request->hasPreviousSession()) {
            return null;
        }

        $value = $request->getSession()->get(self::SESSION_KEY);

        return \is_string($value) && Uuid::isValid($value) ? Uuid::fromString($value) : null;
    }

    public function set(Membership $membership): void
    {
        $this->requestStack->getSession()->set(self::SESSION_KEY, $membership->getOrganizationId()->toRfc4122());
        $this->resolved = $membership;
    }

    public function clear(): void
    {
        $this->resolved = null;
        $request = $this->requestStack->getMainRequest();
        if (null !== $request && $request->hasSession()) {
            $request->getSession()->remove(self::SESSION_KEY);
        }
    }

    /**
     * Adhesion verifiee pour la requete courante (renseignee par l'abonne), sinon null.
     */
    public function membership(): ?Membership
    {
        return $this->resolved;
    }

    /**
     * @internal reserve a ActiveOrganizationFilterSubscriber
     */
    public function resolve(?Membership $membership): void
    {
        $this->resolved = $membership;
    }
}
