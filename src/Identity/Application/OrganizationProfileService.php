<?php

declare(strict_types=1);

namespace App\Identity\Application;

use App\Identity\Domain\Organization;
use App\Identity\Domain\User;
use App\Shared\Infrastructure\Audit\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Modification du profil public d'une agence (L4-j). L'AUTORISATION (permission org.update sur CETTE organisation) est verifiee par
 * l'appelant (controleur, Voter) ; ce service normalise les textes, range le logo, ecrit la ligne d'audit avant/apres dans la meme
 * transaction que la modification.
 *
 * Un profil jamais active n'est jamais publie : l'activation est un parametre explicite (`$enabled`), faux par defaut dans le formulaire.
 */
final class OrganizationProfileService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly OrganizationLogoProcessor $logos,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * @param string|null $logoBytes  contenu d'un nouveau logo (controle par le port) ; null = inchange
     * @param bool        $removeLogo retire le logo existant (ignore si un nouveau logo est fourni)
     *
     * @throws OrganizationProfileError
     * @throws \App\Shared\Domain\DomainError logo refuse
     */
    public function update(User $actor, Organization $organization, bool $enabled, ?string $description, ?string $areas, ?string $logoBytes = null, bool $removeLogo = false): void
    {
        $description = self::clean($description, true);
        $areas = self::clean($areas, false);
        if (null !== $description && mb_strlen($description) > Organization::PUBLIC_DESCRIPTION_MAX) {
            throw OrganizationProfileError::descriptionTooLong();
        }
        if (null !== $areas && mb_strlen($areas) > Organization::PUBLIC_AREAS_MAX) {
            throw OrganizationProfileError::areasTooLong();
        }

        $before = [
            'enabled' => $organization->isPublicProfileEnabled(),
            'description_length' => mb_strlen($organization->getPublicDescription() ?? ''),
            'areas' => $organization->getPublicAreas() ?? '',
            'has_logo' => null !== $organization->getLogoKey(),
        ];

        $oldLogo = $organization->getLogoKey();
        $newLogo = null !== $logoBytes ? $this->logos->store($logoBytes) : null;
        $organization->changePublicProfile($enabled, $description, $areas);
        if (null !== $newLogo) {
            $organization->changeLogo($newLogo->key, $newLogo->mimeType);
        } elseif ($removeLogo) {
            $organization->removeLogo();
        }

        $this->audit->record('identity.organization.profile_updated', $actor->getId(), $organization->getId(), 'organization', $organization->getId()->toRfc4122(), [
            'before' => $before,
            'after' => [
                'enabled' => $enabled,
                'description_length' => mb_strlen($description ?? ''),
                'areas' => $areas ?? '',
                'has_logo' => null !== $organization->getLogoKey(),
            ],
        ]);

        try {
            $this->entityManager->flush();
        } catch (\Throwable $e) {
            // Rien n'est enregistre : le nouveau fichier n'a pas de ligne, on ne laisse pas d'orphelin.
            if (null !== $newLogo) {
                $this->logos->discard($newLogo->key);
            }

            throw $e;
        }

        // Ligne validee : l'ancien fichier n'est plus reference.
        if (null !== $oldLogo && $oldLogo !== $organization->getLogoKey()) {
            $this->logos->discard($oldLogo);
        }
    }

    /**
     * Texte libre : retours a la ligne normalises, caracteres de controle retires ; sur une seule ligne si !$multiline.
     */
    private static function clean(?string $value, bool $multiline): ?string
    {
        if (null === $value) {
            return null;
        }
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        if (!$multiline) {
            $value = (string) preg_replace('/\s+/u', ' ', $value);
        }
        $value = trim((string) preg_replace($multiline ? '/[^\P{C}\n]/u' : '/\p{C}/u', '', $value));

        return '' === $value ? null : $value;
    }
}
