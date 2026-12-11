<?php

declare(strict_types=1);

namespace App\Shared\Domain;

use Symfony\Component\Uid\Uuid;

/**
 * Donnee appartenant a une organisation (agence).
 *
 * Contrat : l'entite mappe une association ManyToOne nommee "organization"
 * (colonne organization_id) OU un champ "organizationId". Le filtre SQL
 * Doctrine d'organisation s'appuie sur ce contrat (double barriere avec les Voters).
 */
interface OrganizationOwned
{
    public const ORGANIZATION_ASSOCIATION = 'organization';
    public const ORGANIZATION_FIELD = 'organizationId';

    public function getOrganizationId(): Uuid;
}
