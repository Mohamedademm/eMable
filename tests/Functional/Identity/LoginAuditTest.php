<?php

declare(strict_types=1);

namespace App\Tests\Functional\Identity;

use App\Identity\Domain\RoleCatalog;
use App\Identity\Infrastructure\Security\TotpSecretCipher;

/**
 * Lot 2.0 : audit des connexions (succes, echec, blocage), du 2e facteur et des refus MFA des admins.
 * Le journal ne contient jamais de mot de passe, de code ni d'adresse saisie en clair.
 */
final class LoginAuditTest extends IdentityWebTestCase
{
    public function testSuccessfulLoginIsAuditedWithTheActor(): void
    {
        $user = $this->createUser('audit.ok@example.test');
        $this->login('audit.ok@example.test');

        self::assertSame(1, $this->auditCount('identity.login.succeeded', $user->getId()->toRfc4122()));
        $row = $this->row("SELECT subject_type, subject_id, context, ip_address FROM audit_log WHERE action = 'identity.login.succeeded'");
        self::assertIsArray($row);
        self::assertSame('user', $row['subject_type']);
        self::assertSame($user->getId()->toRfc4122(), $row['subject_id']);
        self::assertSame('main', json_decode((string) $row['context'], true)['firewall'] ?? null);
        self::assertNotNull($row['ip_address']);
    }

    public function testFailedLoginForAKnownAccountIsAuditedWithoutLeakingTheAddressOrPassword(): void
    {
        $user = $this->createUser('audit.fail@example.test');
        $this->login('audit.fail@example.test', 'Wrong-Pa55phrase-must-not-be-logged');

        self::assertSame(1, $this->auditCount('identity.login.failed', $user->getId()->toRfc4122()));
        self::assertSame(0, $this->auditCount('identity.login.succeeded'));
        $context = (string) $this->connection->fetchOne("SELECT context::text FROM audit_log WHERE action = 'identity.login.failed'");
        self::assertStringContainsString('bad_credentials', $context);
        self::assertStringNotContainsString('audit.fail@example.test', $context);
        self::assertStringNotContainsString('Wrong-Pa55phrase', $context);
        $all = (string) $this->connection->fetchOne('SELECT string_agg(context::text, \' \') FROM audit_log');
        self::assertStringNotContainsString('Wrong-Pa55phrase', $all);
    }

    public function testFailedLoginForAnUnknownAddressIsAuditedWithoutActorAndWithoutTheAddress(): void
    {
        $this->login('nobody.here@example.test', 'whatever-password');

        self::assertSame(1, $this->auditCount('identity.login.failed'));
        $row = $this->row("SELECT actor_id, subject_id, context::text AS context FROM audit_log WHERE action = 'identity.login.failed'");
        self::assertIsArray($row);
        self::assertNull($row['actor_id']);
        self::assertNull($row['subject_id']);
        self::assertStringNotContainsString('nobody.here', (string) $row['context']);
        // Empreinte HMAC presente (permet de correler des essais), mais pas l'adresse.
        self::assertMatchesRegularExpression('/"identifier_fingerprint": "[0-9a-f]{16}"/', (string) $row['context']);
    }

    public function testFingerprintCorrelatesAttemptsOnTheSameAddressWithoutRevealingIt(): void
    {
        $this->login('Same.Address@example.test', 'one');
        $this->login('same.address@EXAMPLE.test', 'two');
        $this->login('another@example.test', 'three');

        $fingerprints = $this->connection->fetchFirstColumn("SELECT context->>'identifier_fingerprint' FROM audit_log WHERE action = 'identity.login.failed' ORDER BY occurred_at, id");
        self::assertCount(3, $fingerprints);
        self::assertSame($fingerprints[0], $fingerprints[1]);
        self::assertNotSame($fingerprints[0], $fingerprints[2]);
    }

    public function testLockoutIsAuditedOnceNotOncePerBlockedRequest(): void
    {
        $user = $this->createUser('audit.block@example.test');
        for ($i = 1; $i <= 5; ++$i) {
            $this->login('audit.block@example.test', 'wrong-password-'.$i);
        }
        // Les essais suivants (dont un avec le bon mot de passe) sont bloques par le limiteur.
        $this->login('audit.block@example.test');
        $this->login('audit.block@example.test', 'again-wrong');
        $this->login('audit.block@example.test');

        self::assertSame(5, $this->auditCount('identity.login.failed', $user->getId()->toRfc4122()));
        self::assertSame(1, $this->auditCount('identity.login.blocked', $user->getId()->toRfc4122()), 'Un seul blocage inscrit par fenetre.');
        self::assertSame(0, $this->auditCount('identity.login.succeeded'));
    }

    public function testAdminWithoutMfaRefusalIsAuditedOncePerRoute(): void
    {
        $admin = $this->createUser('audit.admin@example.test', true, [RoleCatalog::ROLE_ADMIN]);
        $this->login('audit.admin@example.test');

        for ($i = 0; $i < 3; ++$i) {
            $this->client->request('GET', '/admin/_probe');
            self::assertResponseStatusCodeSame(303);
        }
        $this->client->request('GET', '/fr/organizations');
        self::assertResponseStatusCodeSame(303);

        $adminId = $admin->getId()->toRfc4122();
        // 3 routes distinctes refusees (la page de destination de la connexion, la sonde admin, les agences) :
        // 1 ligne par route, pas une par requete (3 requetes vers la sonde = 1 ligne).
        self::assertSame(3, $this->auditCount('identity.mfa.access_refused', $adminId));
        $routes = $this->connection->fetchFirstColumn("SELECT context->>'route' FROM audit_log WHERE action = 'identity.mfa.access_refused'");
        self::assertCount(3, array_unique($routes));
        $context = (string) $this->connection->fetchOne("SELECT context::text FROM audit_log WHERE action = 'identity.mfa.access_refused' LIMIT 1");
        self::assertStringContainsString('mfa_required_for_role', $context);
        self::assertStringNotContainsString('/admin', $context, 'Pas d\'URL complete dans le journal.');
    }

    public function testSecondFactorSuccessAndFailureAreAudited(): void
    {
        $user = $this->createUser('audit.2fa@example.test', true, [RoleCatalog::ROLE_ADMIN]);
        $secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
        $user->startTotpEnrollment(static::getContainer()->get(TotpSecretCipher::class)->encrypt($secret));
        $user->confirmTotp(new \DateTimeImmutable());
        $this->em->flush();
        $userId = $user->getId()->toRfc4122();

        $crawler = $this->login('audit.2fa@example.test');
        self::assertSame('/fr/2fa', $this->currentPath());
        self::assertSame(1, $this->auditCount('identity.login.succeeded', $userId), 'Etape mot de passe.');

        $wrong = str_pad((string) (((int) self::totpCode($secret) + 500000) % 1000000), 6, '0', \STR_PAD_LEFT);
        $this->submitForm($crawler, 'form[action="/fr/2fa_check"]', ['_auth_code' => $wrong]);
        $crawler = $this->followAll();
        self::assertSame(1, $this->auditCount('identity.login.second_factor_failed', $userId));
        self::assertSame(0, $this->auditCount('identity.login.second_factor_succeeded', $userId));

        $this->submitForm($crawler, 'form[action="/fr/2fa_check"]', ['_auth_code' => self::totpCode($secret)]);
        $this->followAll();
        self::assertSame(1, $this->auditCount('identity.login.second_factor_succeeded', $userId));
        // Le code saisi n'est inscrit nulle part.
        $all = (string) $this->connection->fetchOne('SELECT string_agg(context::text, \' \') FROM audit_log');
        self::assertStringNotContainsString($wrong, $all);
    }
}
