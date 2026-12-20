<?php

declare(strict_types=1);

namespace App\Tests\Functional\Identity;

use App\Identity\Domain\Organization;
use App\Identity\Domain\OrganizationRole;

/**
 * L4 : la page des membres de l'agence mene au profil public de l'agence, uniquement pour qui peut le modifier
 * (permission org.update = proprietaire). Le lien est du confort : l'ecran reste protege cote serveur.
 */
final class OrganizationProfileLinkTest extends IdentityWebTestCase
{
    public function testOnlyTheOwnerSeesTheLinkToTheAgencyProfileAndItLeadsThere(): void
    {
        $org = $this->createOrganization('agence-lien-profil');
        $this->addMember($this->createUser('owner.lien@example.test'), $org, OrganizationRole::Owner);
        $this->addMember($this->createUser('manager.lien@example.test'), $org, OrganizationRole::Manager);
        $this->addMember($this->createUser('agent.lien@example.test'), $org, OrganizationRole::Agent);
        $profile = '/fr/organizations/'.$org->getId()->toRfc4122().'/profile';

        $this->loginAndActivate('owner.lien@example.test', $org);
        $crawler = $this->client->request('GET', '/fr/organization/members');
        self::assertResponseIsSuccessful();
        $link = $crawler->filter('a#org-profile-link');
        self::assertCount(1, $link);
        self::assertSame($profile, $link->attr('href'));
        self::assertSame($this->trans('org.profile.title'), trim($link->text()));
        $this->client->click($link->link());
        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->client->getCrawler()->filter('form[name="organization_profile_form"]'));
        $this->logout();

        foreach (['manager.lien@example.test', 'agent.lien@example.test'] as $email) {
            $this->loginAndActivate($email, $org);
            $crawler = $this->client->request('GET', '/fr/organization/members');
            self::assertResponseIsSuccessful($email);
            self::assertCount(0, $crawler->filter('a#org-profile-link'), $email);
            self::assertStringNotContainsString($profile, (string) $this->client->getResponse()->getContent(), $email);
            $this->client->request('GET', $profile);
            self::assertResponseStatusCodeSame(403, $email);
            $this->logout();
        }
    }

    private function loginAndActivate(string $email, Organization $organization): void
    {
        $this->login($email);
        $crawler = $this->client->request('GET', '/fr/organizations');
        $this->submitForm($crawler, '[data-organization="'.$organization->getId()->toRfc4122().'"] form');
        self::assertResponseRedirects('/fr/organization/members');
    }
}
