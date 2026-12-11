<?php

declare(strict_types=1);

namespace App\Tests\Integration\Identity;

use App\Identity\Application\ActiveOrganization;
use App\Identity\Domain\Invitation;
use App\Identity\Domain\Organization;
use App\Identity\Domain\OrganizationRole;
use App\Identity\Domain\User;
use App\Identity\Infrastructure\Doctrine\ActiveOrganizationFilterSubscriber;
use App\Shared\Infrastructure\Doctrine\OrganizationFilterControl;
use App\Tests\Integration\DatabaseTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * L'organisation active en session n'est qu'une preference : l'abonne verifie
 * l'adhesion reelle avant d'ouvrir le filtre, sinon il le ferme.
 */
final class ActiveOrganizationFilterSubscriberTest extends DatabaseTestCase
{
    private Organization $agencyA;
    private Organization $agencyB;
    private User $alice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agencyA = $this->newOrganization('actif-a');
        $this->agencyB = $this->newOrganization('actif-b');
        $this->alice = $this->newUser('alice');
        $this->newMembership($this->alice, $this->agencyA, OrganizationRole::Manager);
        foreach ([$this->agencyA, $this->agencyB] as $agency) {
            [$invitation] = Invitation::issue($agency, 'guest@example.test', OrganizationRole::Agent, null, $this->now);
            $this->em->persist($invitation);
        }
        $this->em->flush();
        $this->em->clear();
    }

    protected function tearDown(): void
    {
        $control = self::getContainer()->get(OrganizationFilterControl::class);
        $control->disable();
        parent::tearDown();
    }

    public function testMemberSeesOnlyActiveOrganization(): void
    {
        $this->dispatch($this->alice, $this->agencyA);

        $invitations = $this->em->getRepository(Invitation::class)->findAll();
        self::assertCount(1, $invitations);
        self::assertTrue($invitations[0]->getOrganizationId()->equals($this->agencyA->getId()));
        self::assertNotNull($this->activeOrganization()->membership());
    }

    public function testForgedSessionOrganizationClosesTheFilter(): void
    {
        $request = $this->dispatch($this->alice, $this->agencyB);

        self::assertSame([], $this->em->getRepository(Invitation::class)->findAll());
        self::assertNull($this->activeOrganization()->membership());
        self::assertFalse($request->getSession()->has(ActiveOrganization::SESSION_KEY), 'forged value is cleared');
    }

    public function testAnonymousRequestClosesTheFilter(): void
    {
        $this->dispatch(null, $this->agencyA);

        self::assertSame([], $this->em->getRepository(Invitation::class)->findAll());
    }

    private function dispatch(?User $user, Organization $sessionOrganization): Request
    {
        $container = self::getContainer();

        $tokenStorage = $container->get('security.token_storage');
        $tokenStorage->setToken(null === $user ? null : new UsernamePasswordToken($user, 'main', $user->getRoles()));

        $session = new Session(new MockArraySessionStorage());
        $session->set(ActiveOrganization::SESSION_KEY, $sessionOrganization->getId()->toRfc4122());
        $request = Request::create('/fr');
        $request->setSession($session);
        $request->cookies->set($session->getName(), 'mock');

        $stack = $container->get(RequestStack::class);
        $stack->push($request);

        $subscriber = $container->get(ActiveOrganizationFilterSubscriber::class);
        $kernel = $container->get('kernel');
        $subscriber->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));

        return $request;
    }

    private function activeOrganization(): ActiveOrganization
    {
        $active = self::getContainer()->get(ActiveOrganization::class);

        return $active;
    }
}
