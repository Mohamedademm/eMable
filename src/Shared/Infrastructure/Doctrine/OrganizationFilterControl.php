<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Seul point d'entree pour piloter le filtre d'organisation.
 *
 * "Ferme" = filtre actif sans organisation : aucune donnee d'organisation visible.
 * withoutFilter() est reserve aux lectures dont l'autorisation repose sur autre chose
 * (jeton d'invitation, liste des adhesions de l'utilisateur courant) : chaque usage
 * doit etre justifie en commentaire et couvert par un test.
 */
final class OrganizationFilterControl
{
    public const NIL_ORGANIZATION = '00000000-0000-0000-0000-000000000000';

    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public function restrictTo(Uuid $organizationId): void
    {
        $this->entityManager->getFilters()
            ->enable(OrganizationFilter::NAME)
            ->setParameter(OrganizationFilter::PARAMETER, $organizationId->toRfc4122());
    }

    /**
     * Filtre actif sans organisation autorisee : ne laisse rien passer.
     */
    public function closeAll(): void
    {
        $this->entityManager->getFilters()
            ->enable(OrganizationFilter::NAME)
            ->setParameter(OrganizationFilter::PARAMETER, self::NIL_ORGANIZATION);
    }

    public function disable(): void
    {
        $filters = $this->entityManager->getFilters();
        if ($filters->isEnabled(OrganizationFilter::NAME)) {
            $filters->disable(OrganizationFilter::NAME);
        }
    }

    public function isEnabled(): bool
    {
        return $this->entityManager->getFilters()->isEnabled(OrganizationFilter::NAME);
    }

    /**
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public function withoutFilter(callable $callback): mixed
    {
        $filters = $this->entityManager->getFilters();
        if (!$filters->isEnabled(OrganizationFilter::NAME)) {
            return $callback();
        }

        $filter = $filters->getFilter(OrganizationFilter::NAME);
        // getParameter() renvoie la valeur deja citee SQL ('...') : on retire les guillemets.
        $parameter = $filter->hasParameter(OrganizationFilter::PARAMETER)
            ? trim($filter->getParameter(OrganizationFilter::PARAMETER), "'")
            : null;
        $filters->disable(OrganizationFilter::NAME);
        try {
            return $callback();
        } finally {
            $restored = $filters->enable(OrganizationFilter::NAME);
            if (null !== $parameter) {
                $restored->setParameter(OrganizationFilter::PARAMETER, $parameter);
            }
        }
    }
}
