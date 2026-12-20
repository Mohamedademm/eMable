<?php

declare(strict_types=1);

namespace App\Identity\Ui\Controller;

use App\Identity\Application\ActiveOrganization;
use App\Identity\Domain\Invitation;
use App\Identity\Domain\Membership;
use App\Identity\Domain\Organization;
use App\Identity\Domain\OrganizationRole;
use App\Identity\Domain\Permission;
use App\Identity\Domain\RoleCatalog;
use App\Identity\Infrastructure\Doctrine\Repository\InvitationRepository;
use App\Identity\Infrastructure\Doctrine\Repository\MembershipRepository;
use App\Identity\Infrastructure\Doctrine\Repository\OrganizationRepository;
use App\Identity\Infrastructure\Security\Voter\MembershipRoleChange;
use App\Identity\Infrastructure\Security\Voter\MembershipVoter;
use App\Identity\Ui\Form\InvitationFormType;
use App\Identity\Ui\Form\OrganizationFormType;
use App\Identity\Ui\Mailer\IdentityMailer;
use App\Shared\Infrastructure\Audit\AuditLogger;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Symfony\Component\Uid\Uuid;

/**
 * Agences : creation (createur = owner), selecteur d'organisation active, membres
 * (liste, changement de role, retrait), invitations (envoi, revocation).
 *
 * Double barriere (L1-b) : les membres/invitations sont charges via le filtre SQL de
 * l'organisation ACTIVE (une ligne d'une autre agence => 404), puis chaque action est
 * autorisee par un Voter (OrganizationVoter / MembershipVoter => 403).
 */
#[Route('/{_locale}', requirements: ['_locale' => self::LOCALES])]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
final class OrganizationController extends IdentityController
{
    public const CSRF_ACTIVATE = 'organization_activate';
    public const CSRF_ROLE = 'membership_role';
    public const CSRF_REMOVE = 'membership_remove';
    public const CSRF_REVOKE = 'invitation_revoke';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MembershipRepository $memberships,
        private readonly InvitationRepository $invitations,
        private readonly ActiveOrganization $activeOrganization,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/organizations', name: 'app_organizations', methods: ['GET'])]
    public function index(): Response
    {
        return $this->renderOrganizations();
    }

    #[Route('/organizations', name: 'app_organization_create', methods: ['POST'])]
    public function create(Request $request, OrganizationRepository $organizations): Response
    {
        $user = $this->currentUser();
        $form = $this->createForm(OrganizationFormType::class, null, ['action' => $this->generateUrl('app_organization_create')]);
        $form->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            return $this->renderOrganizations($form, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $name = trim((string) $form->get('name')->getData());
        $now = $this->clock->now();
        $organization = new Organization($name, $this->uniqueSlug($name, $organizations), $now);
        $membership = new Membership($user, $organization, OrganizationRole::Owner, $now);
        $this->entityManager->persist($organization);
        $this->entityManager->persist($membership);
        $this->audit->record('identity.organization.created', $user->getId(), $organization->getId(), 'organization', $organization->getId()->toRfc4122(), [
            'slug' => $organization->getSlug(),
        ]);
        $this->entityManager->flush();

        $this->activeOrganization->set($membership);
        $this->addFlash('success', 'org.created');

        return $this->redirectToRoute('app_organization_members');
    }

    /**
     * Selecteur d'organisation active : exige une adhesion (sinon 404, aucune information).
     */
    #[Route('/organizations/{id}/activate', name: 'app_organization_activate', requirements: ['id' => self::UUID], methods: ['POST'])]
    public function activate(Request $request, string $id): Response
    {
        $this->assertCsrf($request, self::CSRF_ACTIVATE);
        $membership = $this->memberships->findOneForUserAndOrganization($this->currentUser()->getId(), Uuid::fromString($id));
        if (null === $membership) {
            throw $this->createNotFoundException();
        }

        $this->activeOrganization->set($membership);
        $this->addFlash('success', 'org.activated');

        return $this->redirectToRoute('app_organization_members');
    }

    #[Route('/organization/members', name: 'app_organization_members', methods: ['GET'])]
    public function members(): Response
    {
        $actor = $this->activeOrganization->membership();
        if (null === $actor) {
            $this->addFlash('error', 'org.none_active');

            return $this->redirectToRoute('app_organizations');
        }

        return $this->renderMembers($actor);
    }

    #[Route('/organization/members/{id}/role', name: 'app_membership_role', requirements: ['id' => self::UUID], methods: ['POST'])]
    public function changeRole(Request $request, string $id): Response
    {
        $this->assertCsrf($request, self::CSRF_ROLE.$id);
        $target = $this->findMembershipInActiveOrganization($id);
        $newRole = OrganizationRole::tryFrom($request->request->getString('role'));
        if (null === $newRole) {
            $this->addFlash('error', 'identity.validation.choice');

            return $this->redirectToRoute('app_organization_members');
        }

        $this->denyAccessUnlessGranted(MembershipVoter::CHANGE_ROLE, new MembershipRoleChange($target, $newRole));

        $previous = $target->getRole();
        $target->changeRole($newRole);
        $this->audit->record('identity.member.role_changed', $this->currentUser()->getId(), $target->getOrganizationId(), 'membership', $target->getId()->toRfc4122(), [
            'from' => $previous->value,
            'to' => $newRole->value,
        ]);
        try {
            $this->entityManager->flush();
        } catch (DriverException $e) {
            // Course avec un autre retrait d'owner : le garde-fou PostgreSQL a refuse (rien n'est ecrit).
            if (!MembershipRepository::isLastOwnerViolation($e)) {
                throw $e;
            }
            $this->addFlash('error', 'identity.membership.last_owner');

            return $this->redirectToRoute('app_organization_members');
        }
        $this->addFlash('success', 'org.member.role_changed');

        return $this->redirectToRoute('app_organization_members');
    }

    #[Route('/organization/members/{id}/remove', name: 'app_membership_remove', requirements: ['id' => self::UUID], methods: ['POST'])]
    public function remove(Request $request, string $id): Response
    {
        $this->assertCsrf($request, self::CSRF_REMOVE.$id);
        $target = $this->findMembershipInActiveOrganization($id);
        $this->denyAccessUnlessGranted(MembershipVoter::REMOVE, $target);

        $user = $this->currentUser();
        $isSelf = $target->getUser()->getId()->equals($user->getId());
        $this->audit->record($isSelf ? 'identity.member.left' : 'identity.member.removed', $user->getId(), $target->getOrganizationId(), 'membership', $target->getId()->toRfc4122(), [
            'user_id' => $target->getUser()->getId()->toRfc4122(),
            'role' => $target->getRole()->value,
        ]);
        $this->entityManager->remove($target);
        try {
            $this->entityManager->flush();
        } catch (DriverException $e) {
            if (!MembershipRepository::isLastOwnerViolation($e)) {
                throw $e;
            }
            $this->addFlash('error', 'identity.membership.last_owner');

            return $this->redirectToRoute('app_organization_members');
        }

        if ($isSelf) {
            $this->activeOrganization->clear();
            $this->addFlash('success', 'org.member.left');

            return $this->redirectToRoute('app_organizations');
        }

        $this->addFlash('success', 'org.member.removed');

        return $this->redirectToRoute('app_organization_members');
    }

    #[Route('/organization/invitations', name: 'app_invitation_create', methods: ['POST'])]
    public function invite(Request $request, RateLimiterFactoryInterface $invitationSendLimiter, IdentityMailer $mailer): Response
    {
        $actor = $this->activeOrganization->membership();
        if (null === $actor) {
            throw $this->createNotFoundException();
        }
        $organization = $actor->getOrganization();
        $this->denyAccessUnlessGranted(Permission::OrgInvitationsManage->value, $organization);

        $form = $this->invitationForm($actor);
        $form->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            return $this->renderMembers($actor, $form, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $role = $form->get('role')->getData();
        // Re-verification serveur : jamais un role superieur a ce que l'acteur peut attribuer.
        if (!$role instanceof OrganizationRole || !RoleCatalog::canAssignOrganizationRole($actor->getRole(), $role)) {
            throw $this->createAccessDeniedException();
        }

        $user = $this->currentUser();
        if (!$invitationSendLimiter->create('user-'.$user->getId()->toRfc4122())->consume()->isAccepted()) {
            $this->addFlash('error', 'org.invitation.too_many');

            return $this->redirectToRoute('app_organization_members');
        }

        $now = $this->clock->now();
        [$invitation, $token] = Invitation::issue($organization, (string) $form->get('email')->getData(), $role, $user, $now);

        foreach ($this->memberships->findByOrganization($organization) as $membership) {
            if ($membership->getUser()->getEmail() === $invitation->getEmail()) {
                $this->addFlash('error', 'org.invitation.already_member');

                return $this->redirectToRoute('app_organization_members');
            }
        }
        // Une seule invitation en attente par adresse : les precedentes sont revoquees.
        foreach ($this->invitations->findPendingForOrganization($organization, $now) as $pending) {
            if ($pending->getEmail() === $invitation->getEmail()) {
                $pending->revoke($now);
            }
        }

        $this->entityManager->persist($invitation);
        $this->audit->record('identity.invitation.sent', $user->getId(), $organization->getId(), 'invitation', $invitation->getId()->toRfc4122(), [
            'role' => $role->value,
        ]);
        $this->entityManager->flush();

        $locale = $request->getLocale();
        $mailer->send($invitation->getEmail(), IdentityMailer::INVITATION, $locale, [
            'organization_name' => $organization->getName(),
            'role' => $role->value,
            'invitation_url' => $this->generateUrl('app_invitation_open', ['_locale' => $locale, 'token' => $token], UrlGeneratorInterface::ABSOLUTE_URL),
            'expires_at' => $invitation->getExpiresAt(),
        ], ['organization' => $organization->getName()]);

        $this->addFlash('success', 'org.invitation.sent');

        return $this->redirectToRoute('app_organization_members');
    }

    #[Route('/organization/invitations/{id}/revoke', name: 'app_invitation_revoke', requirements: ['id' => self::UUID], methods: ['POST'])]
    public function revoke(Request $request, string $id): Response
    {
        $this->assertCsrf($request, self::CSRF_REVOKE.$id);
        $invitation = $this->invitations->findOneBy(['id' => Uuid::fromString($id)]);
        $actor = $this->activeOrganization->membership();
        if (null === $invitation || null === $actor || !$invitation->getOrganizationId()->equals($actor->getOrganizationId())) {
            throw $this->createNotFoundException();
        }
        $this->denyAccessUnlessGranted(Permission::OrgInvitationsManage->value, $invitation);

        $invitation->revoke($this->clock->now());
        $this->audit->record('identity.invitation.revoked', $this->currentUser()->getId(), $invitation->getOrganizationId(), 'invitation', $invitation->getId()->toRfc4122());
        $this->entityManager->flush();
        $this->addFlash('success', 'org.invitation.revoked');

        return $this->redirectToRoute('app_organization_members');
    }

    /**
     * Charge une adhesion de l'organisation active UNIQUEMENT : findOneBy() passe toujours par
     * SQL (filtre applique), et l'organisation est re-verifiee. Autre agence => 404.
     */
    private function findMembershipInActiveOrganization(string $id): Membership
    {
        $actor = $this->activeOrganization->membership();
        $target = $this->memberships->findOneBy(['id' => Uuid::fromString($id)]);
        if (null === $actor || null === $target || !$target->getOrganizationId()->equals($actor->getOrganizationId())) {
            throw $this->createNotFoundException();
        }

        return $target;
    }

    /**
     * @param FormInterface<mixed>|null $createForm
     */
    private function renderOrganizations(?FormInterface $createForm = null, int $status = Response::HTTP_OK): Response
    {
        $active = $this->activeOrganization->membership();

        return $this->render('identity/organization/index.html.twig', [
            'memberships' => $this->memberships->findAllForUser($this->currentUser()),
            'active_organization_id' => $active?->getOrganizationId()->toRfc4122(),
            'create_form' => $createForm ?? $this->createForm(OrganizationFormType::class, null, ['action' => $this->generateUrl('app_organization_create')]),
        ], new Response(status: $status));
    }

    /**
     * @param FormInterface<mixed>|null $invitationForm
     */
    private function renderMembers(Membership $actor, ?FormInterface $invitationForm = null, int $status = Response::HTTP_OK): Response
    {
        $organization = $actor->getOrganization();
        $this->denyAccessUnlessGranted(Permission::OrgMembersView->value, $organization);
        $canInvite = $this->isGranted(Permission::OrgInvitationsManage->value, $organization);

        $members = [];
        foreach ($this->memberships->findByOrganization($organization) as $membership) {
            $roles = [];
            foreach (OrganizationRole::cases() as $role) {
                if ($this->isGranted(MembershipVoter::CHANGE_ROLE, new MembershipRoleChange($membership, $role))) {
                    $roles[] = $role;
                }
            }
            $members[] = [
                'membership' => $membership,
                'is_self' => $membership->getId()->equals($actor->getId()),
                'assignable_roles' => $roles,
                'can_remove' => $this->isGranted(MembershipVoter::REMOVE, $membership),
            ];
        }

        return $this->render('identity/organization/members.html.twig', [
            'organization' => $organization,
            'actor' => $actor,
            'members' => $members,
            'can_invite' => $canInvite,
            // Lien vers le profil public de l'agence : meme permission que l'ecran lui-meme (org.update, proprietaire).
            'can_edit_profile' => $this->isGranted(Permission::OrgUpdate->value, $organization),
            'invitations' => $canInvite ? $this->invitations->findPendingForOrganization($organization, $this->clock->now()) : [],
            'invitation_form' => $canInvite ? ($invitationForm ?? $this->invitationForm($actor)) : null,
        ], new Response(status: $status));
    }

    /**
     * @return FormInterface<mixed>
     */
    private function invitationForm(Membership $actor): FormInterface
    {
        $assignable = array_values(array_filter(
            OrganizationRole::cases(),
            static fn (OrganizationRole $role): bool => RoleCatalog::canAssignOrganizationRole($actor->getRole(), $role),
        ));

        return $this->createForm(InvitationFormType::class, null, [
            'assignable_roles' => $assignable,
            'action' => $this->generateUrl('app_invitation_create'),
        ]);
    }

    private function uniqueSlug(string $name, OrganizationRepository $organizations): string
    {
        $base = (new AsciiSlugger())->slug($name)->lower()->toString();
        $base = substr(trim((string) preg_replace('/[^a-z0-9]+/', '-', $base), '-'), 0, 60);
        $base = '' !== trim($base, '-') ? rtrim($base, '-') : 'agence';

        $slug = $base;
        for ($i = 0; null !== $organizations->findOneBySlug($slug); ++$i) {
            $slug = $base.'-'.bin2hex(random_bytes(3));
            if ($i > 5) {
                throw new \RuntimeException('Unable to allocate an organization slug.');
            }
        }

        return $slug;
    }
}
