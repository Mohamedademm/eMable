<?php

declare(strict_types=1);

namespace App\DataFixtures;

use App\Identity\Domain\Membership;
use App\Identity\Domain\Organization;
use App\Identity\Domain\OrganizationRole;
use App\Identity\Domain\RoleCatalog;
use App\Identity\Domain\User;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Donnees FICTIVES de demonstration (dev/test uniquement : le bundle n'est pas charge en prod).
 *
 * - 2 agences (Alpha, Beta), comptes en @example.test (RFC 2606, jamais une vraie boite) ;
 * - mot de passe de demo commun DEMO_PASSWORD, documente dans README (section Demo) : ce n'est
 *   PAS un secret et il ne doit jamais etre utilise hors poste de developpement ;
 * - l'admin n'a PAS de MFA : a la premiere connexion il est force d'activer le TOTP.
 *
 * Chargement : php bin/console doctrine:fixtures:load --purge-exclusions=audit_log
 * (audit_log est append-only : le trigger PostgreSQL refuse le DELETE de la purge).
 * Les referentiels vides par la purge sont recharges par ReferenceDataFixtures.
 */
final class DemoIdentityFixtures extends Fixture
{
    public const DEMO_PASSWORD = 'demo-only-not-a-real-password';

    /** e-mail => [rôle plateforme ou null, [slug agence => rôle]] */
    public const ACCOUNTS = [
        'admin@example.test' => [RoleCatalog::ROLE_ADMIN, []],
        'owner.alpha@example.test' => [null, ['alpha' => OrganizationRole::Owner]],
        'manager.alpha@example.test' => [null, ['alpha' => OrganizationRole::Manager]],
        'agent.alpha@example.test' => [null, ['alpha' => OrganizationRole::Agent]],
        'assistant.alpha@example.test' => [null, ['alpha' => OrganizationRole::Assistant]],
        'owner.beta@example.test' => [null, ['beta' => OrganizationRole::Owner]],
        'manager.beta@example.test' => [null, ['beta' => OrganizationRole::Manager]],
        'particulier@example.test' => [null, []],
    ];

    public const ORGANIZATIONS = [
        'alpha' => 'Agence Alpha (demo)',
        'beta' => 'Agence Beta (demo)',
    ];

    public function __construct(
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly ClockInterface $clock,
    ) {
    }

    public function load(ObjectManager $manager): void
    {
        $now = $this->clock->now();

        $organizations = [];
        foreach (self::ORGANIZATIONS as $slug => $name) {
            $organizations[$slug] = new Organization($name, 'demo-'.$slug, $now);
            $manager->persist($organizations[$slug]);
        }

        foreach (self::ACCOUNTS as $email => [$platformRole, $memberships]) {
            $user = new User($email, $now);
            $user->setPassword($this->passwordHasher->hashPassword($user, self::DEMO_PASSWORD));
            $user->markVerified($now);
            if (null !== $platformRole) {
                $user->grantPlatformRole($platformRole);
            }
            $manager->persist($user);

            foreach ($memberships as $slug => $role) {
                $manager->persist(new Membership($user, $organizations[$slug], $role, $now));
            }
        }

        $manager->flush();
    }
}
