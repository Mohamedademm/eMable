<?php

declare(strict_types=1);

namespace App\Identity\Ui\Controller;

use App\Identity\Application\ActiveOrganization;
use App\Identity\Domain\Exception\IdentityError;
use App\Identity\Domain\Invitation;
use App\Identity\Infrastructure\Doctrine\Repository\InvitationRepository;
use App\Identity\Infrastructure\Doctrine\Repository\MembershipRepository;
use App\Shared\Infrastructure\Audit\AuditLogger;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

/**
 * Acceptation d'une invitation. Le jeton du lien (256 bits) est deplace en session puis retire
 * de l'URL ; l'acceptation exige d'etre connecte avec l'adresse INVITEE (verifie par le domaine),
 * un jeton non expire (7 j), non revoque et non deja utilise (usage unique).
 */
#[Route('/{_locale}/invitations', requirements: ['_locale' => self::LOCALES])]
final class InvitationController extends IdentityController
{
    use TargetPathTrait;

    public const CSRF_ACCEPT = 'invitation_accept';
    private const FIREWALL = 'main';
    private const SESSION_TOKEN = 'identity.invitation.token';

    public function __construct(
        private readonly InvitationRepository $invitations,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/{token}', name: 'app_invitation_open', requirements: ['token' => '[a-f0-9]{64}'], methods: ['GET'])]
    public function open(Request $request, string $token): Response
    {
        $session = $request->getSession();
        $session->set(self::SESSION_TOKEN, $token);

        // Invite pas encore connecte : apres la connexion, retour sur l'invitation (URL interne, sans le jeton).
        if (null === $this->getUser()) {
            $this->saveTargetPath($session, self::FIREWALL, $this->generateUrl('app_invitation_show'));
        }

        return $this->redirectToRoute('app_invitation_show');
    }

    #[Route('', name: 'app_invitation_show', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function show(Request $request): Response
    {
        $invitation = $this->invitationFromSession($request);
        $user = $this->currentUser();
        $now = $this->clock->now();

        $problem = match (true) {
            null === $invitation => 'org.invitation.invalid',
            null !== $invitation->getRevokedAt() => 'identity.invitation.revoked',
            null !== $invitation->getAcceptedAt() => 'identity.invitation.already_accepted',
            $invitation->isExpired($now) => 'identity.invitation.expired',
            $invitation->getEmail() !== $user->getEmail() => 'identity.invitation.email_mismatch',
            default => null,
        };

        return $this->render('identity/invitation/show.html.twig', [
            'invitation' => null === $problem ? $invitation : null,
            'problem' => $problem,
        ], new Response(status: null === $problem ? Response::HTTP_OK : Response::HTTP_GONE));
    }

    #[Route('/accept', name: 'app_invitation_accept', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function accept(
        Request $request,
        EntityManagerInterface $entityManager,
        MembershipRepository $memberships,
        ActiveOrganization $activeOrganization,
        AuditLogger $audit,
    ): Response {
        $this->assertCsrf($request, self::CSRF_ACCEPT);
        $user = $this->currentUser();
        $token = $request->getSession()->get(self::SESSION_TOKEN);
        $invitation = \is_string($token) ? $this->invitations->findOneByToken($token) : null;
        if (!\is_string($token) || null === $invitation) {
            throw $this->createNotFoundException();
        }

        if (null !== $memberships->findOneForUserAndOrganization($user->getId(), $invitation->getOrganizationId())) {
            $request->getSession()->remove(self::SESSION_TOKEN);
            $this->addFlash('error', 'org.invitation.already_member');

            return $this->redirectToRoute('app_organizations');
        }

        try {
            $membership = $invitation->accept($token, $user, $this->clock->now());
        } catch (IdentityError $error) {
            $this->addFlash('error', $error->getErrorCode());

            return $this->redirectToRoute('app_invitation_show');
        }

        $entityManager->persist($membership);
        $audit->record('identity.invitation.accepted', $user->getId(), $invitation->getOrganizationId(), 'invitation', $invitation->getId()->toRfc4122(), [
            'membership_id' => $membership->getId()->toRfc4122(),
            'role' => $membership->getRole()->value,
        ]);
        try {
            $entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            $this->addFlash('error', 'org.invitation.already_member');

            return $this->redirectToRoute('app_organizations');
        }

        $request->getSession()->remove(self::SESSION_TOKEN);
        $activeOrganization->set($membership);
        $this->addFlash('success', 'org.invitation.accepted');

        return $this->redirectToRoute('app_organization_members');
    }

    private function invitationFromSession(Request $request): ?Invitation
    {
        $token = $request->getSession()->get(self::SESSION_TOKEN);

        return \is_string($token) ? $this->invitations->findOneByToken($token) : null;
    }
}
