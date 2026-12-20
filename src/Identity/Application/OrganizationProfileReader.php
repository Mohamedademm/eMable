<?php

declare(strict_types=1);

namespace App\Identity\Application;

use App\Identity\Domain\Organization;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Lecture PUBLIQUE des profils d'agence (L4-j). Seules les agences dont l'administrateur a ACTIVE le profil existent pour le public :
 * toute autre agence (profil desactive, jamais active, slug inconnu) est indiscernable d'une agence inexistante (null / absente des listes).
 */
final class OrganizationProfileReader
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public function findEnabledBySlug(string $slug): ?OrganizationProfileView
    {
        if (1 !== preg_match(Organization::SLUG_PATTERN, $slug) || \strlen($slug) > 80) {
            return null;
        }

        $row = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT o.id, o.slug, o.name, o.public_description, o.public_areas, o.logo_key FROM organization o WHERE o.slug = :slug AND o.public_profile_enabled',
            ['slug' => $slug],
        );

        return false === $row ? null : self::view($row);
    }

    /**
     * Identifiant interne d'une agence au profil actif (pour relire SES annonces publiees) ; null sinon. N'est jamais expose au public.
     */
    public function findEnabledIdBySlug(string $slug): ?string
    {
        if (1 !== preg_match(Organization::SLUG_PATTERN, $slug) || \strlen($slug) > 80) {
            return null;
        }
        $id = $this->entityManager->getConnection()->fetchOne(
            'SELECT o.id FROM organization o WHERE o.slug = :slug AND o.public_profile_enabled',
            ['slug' => $slug],
        );

        return false === $id ? null : (string) $id;
    }

    /**
     * Agences au profil actif, par ordre alphabetique (accueil). Borne : jamais plus de $limit.
     *
     * @return list<OrganizationProfileView>
     */
    public function listEnabled(int $limit = 6): array
    {
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT o.id, o.slug, o.name, o.public_description, o.public_areas, o.logo_key FROM organization o WHERE o.public_profile_enabled ORDER BY o.name, o.id LIMIT :limit',
            ['limit' => max(1, min($limit, 24))],
            ['limit' => \Doctrine\DBAL\ParameterType::INTEGER],
        );

        return array_map(self::view(...), $rows);
    }

    /**
     * Fichier du logo d'une agence au profil actif (cle de stockage, type) ; null sinon.
     *
     * @return array{key: string, mime: string}|null
     */
    public function findEnabledLogo(string $slug): ?array
    {
        if (1 !== preg_match(Organization::SLUG_PATTERN, $slug) || \strlen($slug) > 80) {
            return null;
        }
        $row = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT o.logo_key, o.logo_mime_type FROM organization o WHERE o.slug = :slug AND o.public_profile_enabled AND o.logo_key IS NOT NULL',
            ['slug' => $slug],
        );

        return false === $row ? null : ['key' => (string) $row['logo_key'], 'mime' => (string) $row['logo_mime_type']];
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function view(array $row): OrganizationProfileView
    {
        return new OrganizationProfileView(
            slug: (string) $row['slug'],
            name: (string) $row['name'],
            description: isset($row['public_description']) ? (string) $row['public_description'] : null,
            areas: isset($row['public_areas']) ? (string) $row['public_areas'] : null,
            hasLogo: isset($row['logo_key']),
        );
    }
}
