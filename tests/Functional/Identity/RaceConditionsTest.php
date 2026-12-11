<?php

declare(strict_types=1);

namespace App\Tests\Functional\Identity;

use App\Identity\Domain\Organization;
use App\Identity\Domain\OrganizationRole;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\Uid\Uuid;

/**
 * Lot 2.0 : courses entre deux requetes. Le controle applicatif (Voter, findOneByEmail) a deja PASSE quand
 * l'autre requete valide son changement ; seule la base peut alors refuser, et l'application doit repondre
 * proprement (message, aucun etat a moitie ecrit) au lieu d'une erreur 500.
 *
 * La "requete concurrente" est simulee a l'instant exact ou l'ORM va ecrire (evenement onFlush), sur la
 * meme connexion : la base voit donc exactement l'etat qu'elle verrait apres l'autre validation.
 */
final class RaceConditionsTest extends IdentityWebTestCase
{
    public function testDemotingAnOwnerWhoseCoOwnerJustLeftIsRefusedCleanly(): void
    {
        $org = $this->createOrganization('course-role');
        $first = $this->createUser('first.owner@example.test');
        $second = $this->createUser('second.owner@example.test');
        $mine = $this->addMember($first, $org, OrganizationRole::Owner);
        $theirs = $this->addMember($second, $org, OrganizationRole::Owner);
        $this->loginAndActivate('first.owner@example.test', $org);
        $crawler = $this->client->request('GET', '/fr/organization/members');
        self::assertResponseIsSuccessful();

        // Le second owner quitte l'agence juste avant l'ecriture : "first" ne sera plus que owner.
        $this->onNextFlush("DELETE FROM membership WHERE id = '".$theirs->getId()->toRfc4122()."'");
        // "first" se retrograde lui-meme (autorise tant qu'un autre owner existe, ce que le Voter voit).
        $form = $crawler->filter('form[action$="/'.$mine->getId()->toRfc4122().'/role"]');
        self::assertCount(1, $form, 'Formulaire de changement de role de soi-meme introuvable.');
        $this->client->submit($form->form(['role' => OrganizationRole::Manager->value]));

        self::assertResponseRedirects('/fr/organization/members');
        self::assertStringContainsString($this->trans('identity.membership.last_owner'), $this->flashText($this->followAll()));
        $row = $this->row('SELECT role FROM membership WHERE id = :id', ['id' => $mine->getId()->toRfc4122()]);
        self::assertSame(['role' => 'owner'], $row);
        self::assertSame(0, $this->auditCount('identity.member.role_changed'), 'Aucune ligne d\'audit pour un changement refuse.');
    }

    public function testLeavingAnAgencyWhoseCoOwnerJustLeftIsRefusedCleanly(): void
    {
        $org = $this->createOrganization('course-leave');
        $first = $this->createUser('leaver.one@example.test');
        $second = $this->createUser('leaver.two@example.test');
        $mine = $this->addMember($first, $org, OrganizationRole::Owner);
        $theirs = $this->addMember($second, $org, OrganizationRole::Owner);
        $this->loginAndActivate('leaver.one@example.test', $org);
        $crawler = $this->client->request('GET', '/fr/organization/members');

        $this->onNextFlush("DELETE FROM membership WHERE id = '".$theirs->getId()->toRfc4122()."'");
        $form = $crawler->filter('form[action$="/'.$mine->getId()->toRfc4122().'/remove"]');
        self::assertCount(1, $form, 'Formulaire "quitter l\'agence" introuvable.');
        $this->client->submit($form->form());

        self::assertResponseRedirects('/fr/organization/members');
        self::assertStringContainsString($this->trans('identity.membership.last_owner'), $this->flashText($this->followAll()));
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM membership WHERE id = :id', ['id' => $mine->getId()->toRfc4122()]));
        self::assertSame(0, $this->auditCount('identity.member.left'));
    }

    public function testClosingTheAccountWhoseCoOwnerJustLeftIsRefusedCleanly(): void
    {
        $org = $this->createOrganization('course-close');
        $first = $this->createUser('closer.one@example.test');
        $second = $this->createUser('closer.two@example.test');
        $this->addMember($first, $org, OrganizationRole::Owner);
        $theirs = $this->addMember($second, $org, OrganizationRole::Owner);
        $crawler = $this->login('closer.one@example.test');

        $this->onNextFlush("DELETE FROM membership WHERE id = '".$theirs->getId()->toRfc4122()."'");
        $this->submitForm($crawler, '#close-form', [
            'close_account_form[currentPassword]' => self::PASSWORD,
            'close_account_form[confirm]' => true,
        ]);

        self::assertResponseRedirects('/fr/account');
        self::assertStringContainsString($this->trans('account.close.last_owner'), $this->flashText($this->followAll()));
        $row = $this->row('SELECT email, closed_at FROM app_user WHERE id = :id', ['id' => $first->getId()->toRfc4122()]);
        self::assertSame(['email' => 'closer.one@example.test', 'closed_at' => null], $row);
        self::assertSame(0, $this->auditCount('identity.user.closed'));
        self::assertTrue($this->isLoggedIn());
    }

    public function testEmailChangeWhenTheAddressWasTakenInTheMeantimeIsRefusedCleanly(): void
    {
        $user = $this->createUser('changer@example.test');
        $userId = $user->getId()->toRfc4122();
        $crawler = $this->login('changer@example.test');
        $this->submitForm($crawler, '#email-form', [
            'change_email_form[newEmail]' => 'contested@example.test',
            'change_email_form[currentPassword]' => self::PASSWORD,
        ]);
        $link = null;
        foreach ($this->queuedEmails() as $email) {
            if ('contested@example.test' === self::recipient($email)) {
                $link = $this->linkFrom($email, 'verify-link');
            }
        }
        self::assertNotNull($link);

        // Quelqu'un d'autre obtient l'adresse entre le controle "adresse libre" et l'ecriture.
        $other = Uuid::v7()->toRfc4122();
        $this->onNextFlush("INSERT INTO app_user (id, email, roles, backup_code_hashes, created_at) VALUES ('".$other."', 'contested@example.test', '[]', '[]', now())");
        $this->client->request('GET', $link);

        self::assertResponseRedirects('/fr/login');
        self::assertStringContainsString($this->trans('account.email.unavailable'), $this->flashText($this->followAll()));
        $row = $this->row('SELECT email, pending_email FROM app_user WHERE id = :id', ['id' => $userId]);
        self::assertSame(['email' => 'changer@example.test', 'pending_email' => null], $row, 'Adresse inchangee et demande annulee.');
        self::assertSame(0, $this->auditCount('identity.user.email_changed'));
        self::assertFalse($this->isLoggedIn(), 'Session fermee : l\'entite en session ne doit pas diverger de la base.');
    }

    private function loginAndActivate(string $email, Organization $organization): void
    {
        $this->login($email);
        $crawler = $this->client->request('GET', '/fr/organizations');
        $this->submitForm($crawler, '[data-organization="'.$organization->getId()->toRfc4122().'"] form');
        self::assertResponseRedirects('/fr/organization/members');
    }

    /**
     * Execute ce SQL une seule fois, juste avant la prochaine ecriture de l'ORM (apres tous les controles).
     */
    private function onNextFlush(string $sql): void
    {
        $connection = $this->connection;
        $listener = new class($connection, $sql) {
            private bool $done = false;

            public function __construct(private readonly Connection $connection, private readonly string $sql)
            {
            }

            public function onFlush(OnFlushEventArgs $args): void
            {
                if (!$this->done) {
                    $this->done = true;
                    $this->connection->executeStatement($this->sql);
                }
            }
        };
        $this->em->getEventManager()->addEventListener(Events::onFlush, $listener);
    }
}
