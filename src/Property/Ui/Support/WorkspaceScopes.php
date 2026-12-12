<?php

declare(strict_types=1);

namespace App\Property\Ui\Support;

use App\Identity\Domain\Permission;
use App\Identity\Domain\User;
use App\Identity\Infrastructure\Doctrine\Repository\MembershipRepository;
use App\Property\Application\ActorAccess;

/**
 * Espaces dans lesquels l'utilisateur travaille. Les agences viennent de SES adhesions (jamais d'un identifiant envoye
 * par le navigateur) ; creer dans une agence exige listing.create dans CETTE agence (OrganizationVoter via ActorAccess).
 */
final class WorkspaceScopes
{
    public function __construct(
        private readonly MembershipRepository $memberships,
        private readonly ActorAccess $access,
    ) {
    }

    /**
     * Tous les espaces visibles de l'utilisateur : lui-meme puis chaque agence dont il est membre.
     *
     * @return list<WorkspaceScope>
     */
    public function visible(User $user): array
    {
        $scopes = [new WorkspaceScope(WorkspaceScope::ME, null)];
        foreach ($this->memberships->findAllForUser($user) as $membership) {
            $scopes[] = new WorkspaceScope($membership->getOrganizationId()->toRfc4122(), $membership->getOrganization());
        }

        return $scopes;
    }

    /**
     * Espaces dans lesquels il peut creer une annonce (soi-meme + agences ou son role porte listing.create).
     *
     * @return list<WorkspaceScope>
     */
    public function creatable(User $user): array
    {
        return array_values(array_filter(
            $this->visible($user),
            fn (WorkspaceScope $scope): bool => $scope->isPersonal()
                || $this->access->isGranted($user, Permission::ListingCreate->value, $scope->organization),
        ));
    }

    public function findVisible(User $user, string $key): ?WorkspaceScope
    {
        foreach ($this->visible($user) as $scope) {
            if ($scope->key === $key) {
                return $scope;
            }
        }

        return null;
    }

    public function findCreatable(User $user, string $key): ?WorkspaceScope
    {
        foreach ($this->creatable($user) as $scope) {
            if ($scope->key === $key) {
                return $scope;
            }
        }

        return null;
    }
}
