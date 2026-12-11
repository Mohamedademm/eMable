<?php

declare(strict_types=1);

namespace App\Tests\Functional\Identity;

use App\Identity\Application\ActiveOrganization;
use App\Identity\Domain\Invitation;
use App\Identity\Domain\Membership;
use App\Identity\Domain\Organization;
use App\Identity\Domain\OrganizationRole;

/**
 * ACCES CROISES (L1-b) : un manager de l'agence A ne peut ni LIRE ni MODIFIER les membres et
 * invitations de l'agence B, meme avec un jeton CSRF valide et des identifiants exacts (404/403),
 * et sans aucun effet en base.
 */
final class CrossOrganizationAccessTest extends IdentityWebTestCase
{
    private Organization $orgA;
    private Organization $orgB;
    private Membership $agentB;
    private Membership $ownerB;
    private Invitation $invitationB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->orgA = $this->createOrganization('agence-a');
        $this->orgB = $this->createOrganization('agence-b');
        $this->addMember($this->createUser('owner.a@example.test'), $this->orgA, OrganizationRole::Owner);
        $this->addMember($this->createUser('manager.a@example.test'), $this->orgA, OrganizationRole::Manager);
        $this->addMember($this->createUser('agent.a@example.test'), $this->orgA, OrganizationRole::Agent);
        $this->ownerB = $this->addMember($this->createUser('owner.b@example.test'), $this->orgB, OrganizationRole::Owner);
        $this->agentB = $this->addMember($this->createUser('agent.b@example.test'), $this->orgB, OrganizationRole::Agent);

        $orgB = $this->em->getReference(Organization::class, $this->orgB->getId());
        \assert(null !== $orgB);
        [$this->invitationB] = Invitation::issue($orgB, 'pending.b@example.test', OrganizationRole::Agent, null, new \DateTimeImmutable());
        $this->em->persist($this->invitationB);
        $this->em->flush();

        $this->login('manager.a@example.test');
        $this->activate($this->orgA);
    }

    public function testManagerOfASeesOnlyMembersAndInvitationsOfA(): void
    {
        $crawler = $this->client->request('GET', '/fr/organization/members');
        self::assertResponseIsSuccessful();
        self::assertSame('Agence agence-a', $crawler->filter('#org-name')->text());

        $html = (string) $this->client->getResponse()->getContent();
        foreach (['owner.a@example.test', 'manager.a@example.test', 'agent.a@example.test'] as $email) {
            self::assertStringContainsString($email, $html);
        }
        foreach (['owner.b@example.test', 'agent.b@example.test', 'pending.b@example.test', 'Agence agence-b'] as $leak) {
            self::assertStringNotContainsString($leak, $html);
        }
        self::assertCount(3, $crawler->filter('#members [data-membership]'));
        self::assertCount(0, $crawler->filter('[data-membership="'.$this->agentB->getId()->toRfc4122().'"]'));
    }

    public function testManagerOfACannotChangeRoleOfMemberOfB(): void
    {
        $id = $this->agentB->getId()->toRfc4122();
        $this->client->request('POST', '/fr/organization/members/'.$id.'/role', [
            '_token' => $this->csrfToken('membership_role'.$id),
            'role' => 'assistant',
        ]);

        self::assertResponseStatusCodeSame(404);
        self::assertSame('agent', $this->row('SELECT role FROM membership WHERE id = :id', ['id' => $id])['role'] ?? null);
        self::assertSame(0, $this->auditCount('identity.member.role_changed'));
    }

    public function testManagerOfACannotRemoveMemberOfB(): void
    {
        $id = $this->agentB->getId()->toRfc4122();
        $this->client->request('POST', '/fr/organization/members/'.$id.'/remove', [
            '_token' => $this->csrfToken('membership_remove'.$id),
        ]);

        self::assertResponseStatusCodeSame(404);
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM membership WHERE id = :id', ['id' => $id]));
        self::assertSame(0, $this->auditCount('identity.member.removed'));
    }

    public function testManagerOfACannotRevokeInvitationOfB(): void
    {
        $id = $this->invitationB->getId()->toRfc4122();
        $this->client->request('POST', '/fr/organization/invitations/'.$id.'/revoke', [
            '_token' => $this->csrfToken('invitation_revoke'.$id),
        ]);

        self::assertResponseStatusCodeSame(404);
        $row = $this->row('SELECT revoked_at FROM invitation WHERE id = :id', ['id' => $id]);
        self::assertIsArray($row);
        self::assertNull($row['revoked_at']);
        self::assertSame(0, $this->auditCount('identity.invitation.revoked'));
    }

    public function testManagerOfACannotActivateB(): void
    {
        $this->client->request('POST', '/fr/organizations/'.$this->orgB->getId()->toRfc4122().'/activate', [
            '_token' => $this->csrfToken('organization_activate'),
        ]);

        self::assertResponseStatusCodeSame(404);
        // L'organisation active reste A.
        $crawler = $this->client->request('GET', '/fr/organization/members');
        self::assertSame('Agence agence-a', $crawler->filter('#org-name')->text());
    }

    public function testForgedSessionPointingToBRevealsNothing(): void
    {
        $this->setSessionValue(ActiveOrganization::SESSION_KEY, $this->orgB->getId()->toRfc4122());

        $this->client->request('GET', '/fr/organization/members');
        self::assertResponseRedirects('/fr/organizations');
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('agent.b@example.test', $html);

        // Et les actions sur B restent refusees.
        $id = $this->agentB->getId()->toRfc4122();
        $this->client->request('POST', '/fr/organization/members/'.$id.'/remove', [
            '_token' => $this->csrfToken('membership_remove'.$id),
        ]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM membership WHERE id = :id', ['id' => $id]));
    }

    public function testInvitationSentFromAIsAttachedToAOnly(): void
    {
        $crawler = $this->client->request('GET', '/fr/organization/members');
        $this->submitForm($crawler, '#invitation-form', [
            'invitation_form[email]' => 'recruit@example.test',
            'invitation_form[role]' => 'agent',
        ]);
        self::assertResponseRedirects('/fr/organization/members');

        $row = $this->row('SELECT organization_id FROM invitation WHERE email = :e', ['e' => 'recruit@example.test']);
        self::assertIsArray($row);
        self::assertSame($this->orgA->getId()->toRfc4122(), $row['organization_id']);
        // Agence B inchangee : ses 2 membres (dont son owner) et sa seule invitation.
        $orgB = ['o' => $this->orgB->getId()->toRfc4122()];
        self::assertSame(2, $this->countRows('SELECT COUNT(*) FROM membership WHERE organization_id = :o', $orgB));
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM invitation WHERE organization_id = :o', $orgB));
        self::assertSame('owner', $this->row('SELECT role FROM membership WHERE id = :id', ['id' => $this->ownerB->getId()->toRfc4122()])['role'] ?? null);
    }

    private function activate(Organization $organization): void
    {
        $crawler = $this->client->request('GET', '/fr/organizations');
        $this->submitForm($crawler, '[data-organization="'.$organization->getId()->toRfc4122().'"] form');
        self::assertResponseRedirects('/fr/organization/members');
    }
}
