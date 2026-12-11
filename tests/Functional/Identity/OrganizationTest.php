<?php

declare(strict_types=1);

namespace App\Tests\Functional\Identity;

use App\Identity\Domain\Invitation;
use App\Identity\Domain\Organization;
use App\Identity\Domain\OrganizationRole;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Agences : creation (createur = owner), invitation (jeton 256 bits hache, 7 jours, usage unique,
 * liee a l'adresse invitee), acceptation, changement de role, retrait, dernier owner protege,
 * selecteur d'organisation active ; chaque action sensible est auditee.
 */
final class OrganizationTest extends IdentityWebTestCase
{
    public function testCreatorBecomesOwnerAndActionIsAudited(): void
    {
        $user = $this->createUser('founder@example.test');
        $crawler = $this->login('founder@example.test');
        $crawler = $this->client->request('GET', '/fr/organizations');
        self::assertCount(1, $crawler->filter('#org-empty'));

        $this->submitForm($crawler, '#org-create-form', ['organization_form[name]' => '  Immobilière Étoile  ']);
        self::assertResponseRedirects('/fr/organization/members');
        $crawler = $this->followAll();

        self::assertSame('Immobilière Étoile', $crawler->filter('#org-name')->text());
        self::assertStringContainsString($this->trans('org.created'), $this->flashText($crawler));
        $org = $this->row('SELECT id, slug FROM organization WHERE name = :n', ['n' => 'Immobilière Étoile']);
        self::assertIsArray($org);
        self::assertSame('immobiliere-etoile', $org['slug']);
        self::assertSame('owner', $this->row('SELECT role FROM membership WHERE user_id = :u AND organization_id = :o', [
            'u' => $user->getId()->toRfc4122(), 'o' => $org['id'],
        ])['role'] ?? null);
        self::assertSame('owner', $crawler->filter('#members [data-role]')->attr('data-role'));
        self::assertSame(1, $this->auditCount('identity.organization.created', $user->getId()->toRfc4122(), (string) $org['id']));
    }

    public function testCrossSiteOrganizationCreationIsRefused(): void
    {
        $this->createUser('csrf.org@example.test');
        $this->login('csrf.org@example.test');

        $this->client->request('POST', '/fr/organizations', ['organization_form' => ['name' => 'Forged', '_token' => 'forged']]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString($this->trans('form.csrf_invalid'), (string) $this->client->getResponse()->getContent());
        self::assertSame(0, $this->countRows("SELECT COUNT(*) FROM organization WHERE name = 'Forged'"));
    }

    /**
     * Une seule cle parametree par phrase (ordre des mots libre en AR/RTL) et aucun texte en dur :
     * le texte de chaque paragraphe est exactement la traduction de sa cle, fuseau "(UTC)" compris.
     */
    public function testInvitationEmailUsesOneParameterizedKeyPerSentence(): void
    {
        $org = $this->createOrganization('agence-mail');
        $this->addMember($this->createUser('owner.mail@example.test'), $org, OrganizationRole::Owner);

        $this->loginAndActivate('owner.mail@example.test', $org);
        $crawler = $this->client->request('GET', '/fr/organization/members');
        $this->submitForm($crawler, '#invitation-form', [
            'invitation_form[email]' => 'mail.invitee@example.test',
            'invitation_form[role]' => 'agent',
        ]);
        $emails = $this->queuedEmails();
        self::assertCount(1, $emails);
        $html = new Crawler((string) $emails[0]->getHtmlBody());

        $expiresAt = $this->row('SELECT expires_at FROM invitation WHERE organization_id = :o', ['o' => $org->getId()->toRfc4122()])['expires_at'] ?? null;
        self::assertIsString($expiresAt);
        $date = (new \DateTimeImmutable($expiresAt, new \DateTimeZone('UTC')))->format('Y-m-d H:i');

        self::assertSame($this->trans('email.invitation.role', ['role' => $this->trans('org.role.agent')]), $html->filter('#invitation-role')->text());
        self::assertSame($this->trans('email.invitation.expires', ['date' => $date]), $html->filter('#invitation-expires')->text());
    }

    public function testInvitationLifecycle(): void
    {
        $org = $this->createOrganization('agence-invite');
        $owner = $this->createUser('owner.invite@example.test');
        $this->addMember($owner, $org, OrganizationRole::Owner);
        $invitee = $this->createUser('invitee@example.test');

        // 1. Envoi par le owner.
        $this->loginAndActivate('owner.invite@example.test', $org);
        $crawler = $this->client->request('GET', '/fr/organization/members');
        $this->submitForm($crawler, '#invitation-form', [
            'invitation_form[email]' => 'Invitee@Example.test',
            'invitation_form[role]' => 'agent',
        ]);
        self::assertResponseRedirects('/fr/organization/members');
        $emails = $this->queuedEmails();
        self::assertCount(1, $emails);
        self::assertSame('invitee@example.test', self::recipient($emails[0]));
        $link = $this->linkFrom($emails[0], 'invitation-link');
        self::assertMatchesRegularExpression('#/fr/invitations/[a-f0-9]{64}$#', $link);
        $token = substr($link, -64);

        // Jeton 32 octets, seule son empreinte SHA-256 est stockee ; expiration a 7 jours.
        $stored = $this->row('SELECT id, token_hash, email, role, created_at, expires_at FROM invitation WHERE organization_id = :o', ['o' => $org->getId()->toRfc4122()]);
        self::assertIsArray($stored);
        self::assertSame(hash('sha256', $token), $stored['token_hash']);
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM invitation WHERE token_hash = :t', ['t' => $token]));
        self::assertSame('invitee@example.test', $stored['email']);
        self::assertSame('agent', $stored['role']);
        $ttl = (new \DateTimeImmutable((string) $stored['expires_at']))->getTimestamp() - (new \DateTimeImmutable((string) $stored['created_at']))->getTimestamp();
        self::assertSame(7 * 86400, $ttl);
        self::assertSame(1, $this->auditCount('identity.invitation.sent', $owner->getId()->toRfc4122(), $org->getId()->toRfc4122()));
        $crawler = $this->followAll();
        self::assertCount(1, $crawler->filter('[data-invitation="'.$stored['id'].'"]'));

        // 2. L'invite ouvre le lien sans etre connecte -> connexion -> retour sur l'invitation.
        $this->logout();
        $this->client->request('GET', $link);
        self::assertResponseRedirects('/fr/invitations');
        $crawler = $this->login('invitee@example.test');
        self::assertSame('/fr/invitations', $this->currentPath());
        self::assertSame('Agence agence-invite', $crawler->filter('#invitation-organization')->text());

        // 3. Acceptation : adhesion creee avec le role prevu, organisation active, audit.
        $this->submitForm($crawler, '#invitation-accept-form');
        self::assertResponseRedirects('/fr/organization/members');
        $crawler = $this->followAll();
        self::assertSame('Agence agence-invite', $crawler->filter('#org-name')->text());
        self::assertSame('agent', $this->row('SELECT role FROM membership WHERE user_id = :u AND organization_id = :o', [
            'u' => $invitee->getId()->toRfc4122(), 'o' => $org->getId()->toRfc4122(),
        ])['role'] ?? null);
        self::assertSame(1, $this->auditCount('identity.invitation.accepted', $invitee->getId()->toRfc4122(), $org->getId()->toRfc4122()));
        self::assertNotNull($this->row('SELECT accepted_at FROM invitation WHERE id = :id', ['id' => $stored['id']])['accepted_at'] ?? null);

        // 4. Usage unique : le meme lien est refuse ensuite.
        $this->client->request('GET', $link);
        $crawler = $this->followAll();
        self::assertResponseStatusCodeSame(410);
        self::assertSame($this->trans('identity.invitation.already_accepted'), trim($crawler->filter('#invitation-problem')->text()));
    }

    public function testInvitationIsBoundToTheInvitedEmail(): void
    {
        $org = $this->createOrganization('agence-bound');
        [$invitation, $token] = Invitation::issue($this->ref($org), 'right.person@example.test', OrganizationRole::Agent, null, new \DateTimeImmutable());
        $this->em->persist($invitation);
        $this->em->flush();
        $intruder = $this->createUser('wrong.person@example.test');

        $this->login('wrong.person@example.test');
        $this->client->request('GET', '/fr/invitations/'.$token);
        $crawler = $this->followAll();
        self::assertResponseStatusCodeSame(410);
        self::assertSame($this->trans('identity.invitation.email_mismatch'), trim($crawler->filter('#invitation-problem')->text()));
        self::assertCount(0, $crawler->filter('#invitation-accept-form'));

        // Meme en forgeant la requete d'acceptation (jeton CSRF valide) : refuse, aucune adhesion.
        $this->client->request('POST', '/fr/invitations/accept', ['_token' => $this->csrfToken('invitation_accept')]);
        $this->followAll();
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM membership WHERE user_id = :u', ['u' => $intruder->getId()->toRfc4122()]));
        self::assertSame(0, $this->auditCount('identity.invitation.accepted'));
    }

    public function testExpiredInvitationIsRefused(): void
    {
        $org = $this->createOrganization('agence-expired');
        [$invitation, $token] = Invitation::issue($this->ref($org), 'late@example.test', OrganizationRole::Agent, null, new \DateTimeImmutable('-8 days'));
        $this->em->persist($invitation);
        $this->em->flush();
        $this->createUser('late@example.test');

        $this->login('late@example.test');
        $this->client->request('GET', '/fr/invitations/'.$token);
        $crawler = $this->followAll();
        self::assertResponseStatusCodeSame(410);
        self::assertSame($this->trans('identity.invitation.expired'), trim($crawler->filter('#invitation-problem')->text()));
    }

    public function testAgentCannotInvite(): void
    {
        $org = $this->createOrganization('agence-agent');
        $this->addMember($this->createUser('boss@example.test'), $org, OrganizationRole::Owner);
        $this->addMember($this->createUser('agent.only@example.test'), $org, OrganizationRole::Agent);

        $this->loginAndActivate('agent.only@example.test', $org);
        $crawler = $this->client->request('GET', '/fr/organization/members');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#invitation-form'));

        $this->client->request('POST', '/fr/organization/invitations', ['invitation_form' => [
            'email' => 'friend@example.test',
            'role' => 'agent',
            '_token' => $this->csrfToken('invitation_create'),
        ]]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM invitation'));
        self::assertQueuedEmailCount(0);
    }

    public function testManagerCannotInviteAnOwner(): void
    {
        $org = $this->createOrganization('agence-mgr');
        $this->addMember($this->createUser('owner.mgr@example.test'), $org, OrganizationRole::Owner);
        $this->addMember($this->createUser('manager.mgr@example.test'), $org, OrganizationRole::Manager);

        $this->loginAndActivate('manager.mgr@example.test', $org);
        $crawler = $this->client->request('GET', '/fr/organization/members');
        $offered = $crawler->filter('#invitation_form_role option')->each(static fn (Crawler $o): string => (string) $o->attr('value'));
        self::assertSame(['agent', 'assistant'], $offered);

        $this->client->request('POST', '/fr/organization/invitations', ['invitation_form' => [
            'email' => 'coup@example.test',
            'role' => 'owner',
            '_token' => $this->csrfToken('invitation_create'),
        ]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM invitation'));
    }

    public function testOwnerChangesRoleAndRemovesMemberWithAudit(): void
    {
        $org = $this->createOrganization('agence-roles');
        $owner = $this->createUser('owner.roles@example.test');
        $this->addMember($owner, $org, OrganizationRole::Owner);
        $agent = $this->addMember($this->createUser('agent.roles@example.test'), $org, OrganizationRole::Agent);
        $agentId = $agent->getId()->toRfc4122();

        $this->loginAndActivate('owner.roles@example.test', $org);
        $crawler = $this->client->request('GET', '/fr/organization/members');
        $this->submitForm($crawler, '[data-membership="'.$agentId.'"] form.member__role', ['role' => 'manager']);
        self::assertResponseRedirects('/fr/organization/members');
        $crawler = $this->followAll();
        self::assertSame('manager', $crawler->filter('[data-membership="'.$agentId.'"] [data-role]')->attr('data-role'));
        self::assertSame('manager', $this->row('SELECT role FROM membership WHERE id = :id', ['id' => $agentId])['role'] ?? null);
        $audit = $this->row("SELECT context FROM audit_log WHERE action = 'identity.member.role_changed' AND subject_id = :id", ['id' => $agentId]);
        self::assertIsArray($audit);
        // jsonb (PostgreSQL) ne conserve pas l'ordre des cles : comparaison cle par cle.
        self::assertEquals(['from' => 'agent', 'to' => 'manager'], json_decode((string) $audit['context'], true));

        $this->submitForm($crawler, '[data-membership="'.$agentId.'"] form.member__remove');
        self::assertResponseRedirects('/fr/organization/members');
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM membership WHERE id = :id', ['id' => $agentId]));
        self::assertSame(1, $this->auditCount('identity.member.removed', $owner->getId()->toRfc4122(), $org->getId()->toRfc4122()));
    }

    public function testLastOwnerCannotBeRemovedNorDemoted(): void
    {
        $org = $this->createOrganization('agence-owners');
        $ownerOne = $this->addMember($this->createUser('owner.one@example.test'), $org, OrganizationRole::Owner);
        $ownerTwo = $this->addMember($this->createUser('owner.two@example.test'), $org, OrganizationRole::Owner);
        $oneId = $ownerOne->getId()->toRfc4122();
        $twoId = $ownerTwo->getId()->toRfc4122();

        $this->loginAndActivate('owner.one@example.test', $org);
        $crawler = $this->client->request('GET', '/fr/organization/members');
        // Deux owners : quitter est possible -> formulaires captures AVANT que owner.one devienne le dernier.
        $leaveForm = $crawler->filter('[data-membership="'.$oneId.'"] form.member__remove')->form();
        $demoteForm = $crawler->filter('[data-membership="'.$oneId.'"] form.member__role')->form(['role' => 'manager']);

        $this->submitForm($crawler, '[data-membership="'.$twoId.'"] form.member__remove');
        self::assertResponseRedirects('/fr/organization/members');
        $crawler = $this->followAll();
        // Dernier owner : aucun bouton pour se retirer ou se retrograder.
        self::assertCount(0, $crawler->filter('[data-membership="'.$oneId.'"] form'));

        $this->client->submit($leaveForm);
        self::assertResponseStatusCodeSame(403);
        $this->client->submit($demoteForm);
        self::assertResponseStatusCodeSame(403);

        self::assertSame('owner', $this->row('SELECT role FROM membership WHERE id = :id', ['id' => $oneId])['role'] ?? null);
        self::assertSame(1, $this->countRows("SELECT COUNT(*) FROM membership WHERE organization_id = :o AND role = 'owner'", ['o' => $org->getId()->toRfc4122()]));
        self::assertSame(0, $this->auditCount('identity.member.left'));
    }

    public function testOrganizationSwitcherChangesActiveOrganization(): void
    {
        $alpha = $this->createOrganization('alpha-switch');
        $beta = $this->createOrganization('beta-switch');
        $user = $this->createUser('multi@example.test');
        $this->addMember($user, $alpha, OrganizationRole::Owner);
        $this->addMember($user, $beta, OrganizationRole::Agent);

        $this->login('multi@example.test');
        $this->client->request('GET', '/fr/organization/members');
        self::assertResponseRedirects('/fr/organizations');

        $this->loginAndActivate(null, $alpha);
        $crawler = $this->client->request('GET', '/fr/organization/members');
        self::assertSame('Agence alpha-switch', $crawler->filter('#org-name')->text());

        $this->loginAndActivate(null, $beta);
        $crawler = $this->client->request('GET', '/fr/organization/members');
        self::assertSame('Agence beta-switch', $crawler->filter('#org-name')->text());
        $crawler = $this->client->request('GET', '/fr/organizations');
        self::assertCount(1, $crawler->filter('[data-organization="'.$beta->getId()->toRfc4122().'"] [aria-current]'));
        self::assertCount(0, $crawler->filter('[data-organization="'.$alpha->getId()->toRfc4122().'"] [aria-current]'));
    }

    private function loginAndActivate(?string $email, Organization $organization): void
    {
        if (null !== $email) {
            $this->login($email);
        }
        $crawler = $this->client->request('GET', '/fr/organizations');
        $this->submitForm($crawler, '[data-organization="'.$organization->getId()->toRfc4122().'"] form');
        self::assertResponseRedirects('/fr/organization/members');
    }

    private function ref(Organization $organization): Organization
    {
        $ref = $this->em->getReference(Organization::class, $organization->getId());
        \assert($ref instanceof Organization);

        return $ref;
    }
}
