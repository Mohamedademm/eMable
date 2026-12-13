<?php

declare(strict_types=1);

namespace App\Identity\Ui\Controller;

use App\Identity\Application\ActiveOrganization;
use App\Identity\Domain\EmailAddress;
use App\Identity\Domain\User;
use App\Identity\Infrastructure\Doctrine\Repository\MembershipRepository;
use App\Identity\Infrastructure\Doctrine\Repository\ResetPasswordRequestRepository;
use App\Identity\Infrastructure\Doctrine\Repository\UserRepository;
use App\Identity\Infrastructure\Security\Voter\UserVoter;
use App\Identity\Ui\Form\ChangeEmailFormType;
use App\Identity\Ui\Form\ChangePasswordFormType;
use App\Identity\Ui\Form\CloseAccountFormType;
use App\Identity\Ui\Form\ProfileFormType;
use App\Identity\Ui\Mailer\IdentityMailer;
use App\Shared\Infrastructure\Audit\AuditLogger;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use SymfonyCasts\Bundle\VerifyEmail\Exception\VerifyEmailExceptionInterface;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelperInterface;

/**
 * Compte : profil (nom, langue, notifications), mot de passe, changement d'e-mail
 * (re-verification de la NOUVELLE adresse avant activation), fermeture (anonymisation + audit).
 *
 * Chaque formulaire poste vers sa propre route ; en cas d'erreur la page complete est
 * re-affichee avec le formulaire en erreur (422).
 */
#[Route('/{_locale}/account', requirements: ['_locale' => self::LOCALES])]
final class AccountController extends IdentityController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ManagerRegistry $registry,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('', name: 'app_account', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function index(): Response
    {
        return $this->renderAccount([]);
    }

    #[Route('/profile', name: 'app_account_profile', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function profile(Request $request): Response
    {
        $user = $this->currentUser();
        $this->denyAccessUnlessGranted(UserVoter::EDIT, $user);

        $form = $this->profileForm($user);
        $form->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            return $this->renderAccount(['profile' => $form], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $user->rename(\is_string($name = $form->get('displayName')->getData()) ? $name : null);
        $user->changeLocale((string) $form->get('locale')->getData());
        $user->setEmailNotifications(true === $form->get('emailNotifications')->getData());
        $this->audit->record('identity.user.profile_updated', $user->getId(), subjectType: 'user', subjectId: $user->getId()->toRfc4122(), context: [
            'locale' => $user->getLocale(),
            'email_notifications' => $user->wantsEmailNotifications(),
        ]);
        $this->entityManager->flush();

        $this->addFlash('success', 'account.profile.saved');

        return $this->redirectToRoute('app_account', ['_locale' => $user->getLocale()]);
    }

    #[Route('/password', name: 'app_account_password', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function password(Request $request): Response
    {
        $user = $this->currentUser();
        $this->denyAccessUnlessGranted(UserVoter::EDIT, $user);

        $form = $this->createForm(ChangePasswordFormType::class, null, ['action' => $this->generateUrl('app_account_password')]);
        $form->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            return $this->renderAccount(['password' => $form], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Les autres sessions sont invalidees au prochain rafraichissement (empreinte du hache en session).
        $user->setPassword($this->passwordHasher->hashPassword($user, (string) $form->get('plainPassword')->getData()));
        $this->audit->record('identity.user.password_changed', $user->getId(), subjectType: 'user', subjectId: $user->getId()->toRfc4122());
        $this->entityManager->flush();

        $this->addFlash('success', 'account.password.changed');

        return $this->redirectToRoute('app_account');
    }

    #[Route('/email', name: 'app_account_email', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function email(Request $request, UserRepository $users, VerifyEmailHelperInterface $verifyEmailHelper, IdentityMailer $mailer): Response
    {
        $user = $this->currentUser();
        $this->denyAccessUnlessGranted(UserVoter::EDIT, $user);

        $form = $this->createForm(ChangeEmailFormType::class, null, ['action' => $this->generateUrl('app_account_email')]);
        $form->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            return $this->renderAccount(['email' => $form], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $newEmail = EmailAddress::normalize((string) $form->get('newEmail')->getData());
        if ($newEmail === $user->getEmail()) {
            $this->addFlash('error', 'account.email.same');

            return $this->redirectToRoute('app_account');
        }

        // Adresse deja prise : meme reponse, aucun lien envoye (pas d'enumeration).
        if (null === $users->findOneByEmail($newEmail)) {
            $user->requestEmailChange($newEmail);
            $this->audit->record('identity.user.email_change_requested', $user->getId(), subjectType: 'user', subjectId: $user->getId()->toRfc4122());
            $this->entityManager->flush();

            $id = $user->getId()->toRfc4122();
            $signature = $verifyEmailHelper->generateSignature('app_verify_email_change', $id, $newEmail, ['id' => $id, '_locale' => $user->getLocale()]);
            $mailer->send($newEmail, IdentityMailer::EMAIL_CHANGE_VERIFY, $user->getLocale(), [
                'signed_url' => $signature->getSignedUrl(),
                'expires_key' => $signature->getExpirationMessageKey(),
                'expires_data' => $signature->getExpirationMessageData(),
            ]);
            // Alerte a l'ancienne adresse (detection d'une prise de controle).
            $mailer->send($user->getEmail(), IdentityMailer::EMAIL_CHANGE_NOTICE, $user->getLocale(), [
                'reset_url' => $this->generateUrl('app_forgot_password_request', ['_locale' => $user->getLocale()], UrlGeneratorInterface::ABSOLUTE_URL),
            ]);
        }

        $this->addFlash('success', 'account.email.change_requested');

        return $this->redirectToRoute('app_account');
    }

    /**
     * Lien recu a la NOUVELLE adresse ; signature liee a (id, adresse en attente). Exige d'etre
     * connecte au MEME compte : la confirmation prouve l'acces au compte ET a la nouvelle boite.
     * L'identifiant de connexion change : la session est fermee et une reconnexion est demandee.
     */
    #[Route('/email/verify', name: 'app_verify_email_change', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function verifyEmailChange(Request $request, UserRepository $users, VerifyEmailHelperInterface $verifyEmailHelper, Security $security): Response
    {
        $user = $this->currentUser();
        $pending = $user->getPendingEmail();
        if (null === $pending || $request->query->getString('id') !== $user->getId()->toRfc4122()) {
            $this->addFlash('error', 'identity.verify.invalid');

            return $this->redirectToRoute('app_account');
        }

        try {
            $verifyEmailHelper->validateEmailConfirmationFromRequest($request, $user->getId()->toRfc4122(), $pending);
        } catch (VerifyEmailExceptionInterface) {
            $this->addFlash('error', 'identity.verify.invalid');

            return $this->redirectToRoute('app_account');
        }

        if (null !== $users->findOneByEmail($pending)) {
            $user->cancelEmailChange();
            $this->entityManager->flush();
            $this->addFlash('error', 'account.email.unavailable');

            return $this->redirectToRoute('app_account');
        }

        $userId = $user->getId();
        $user->confirmEmailChange($this->clock->now());
        $this->audit->record('identity.user.email_changed', $userId, subjectType: 'user', subjectId: $userId->toRfc4122());
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            // Course : l'adresse a ete prise entre la verification et l'ecriture (index unique). Le gestionnaire est
            // ferme apres l'erreur : on en ouvre un neuf pour annuler la demande en attente, sans fuite d'information.
            $this->registry->resetManager();
            $fresh = $this->registry->getRepository(User::class)->find($userId);
            if ($fresh instanceof User) {
                $fresh->cancelEmailChange();
                $this->registry->getManager()->flush();
            }
            // L'entite en session a deja recu la nouvelle adresse : on ferme la session (comme apres un
            // changement reussi) plutot que de la laisser incoherente avec la base.
            $security->logout(false);
            $this->addFlash('error', 'account.email.unavailable');

            return $this->redirectToRoute('app_login');
        }

        $security->logout(false);
        $this->addFlash('success', 'account.email.changed');

        return $this->redirectToRoute('app_login');
    }

    #[Route('/close', name: 'app_account_close', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function close(
        Request $request,
        Security $security,
        MembershipRepository $memberships,
        ResetPasswordRequestRepository $resetRequests,
        ActiveOrganization $activeOrganization,
    ): Response {
        $user = $this->currentUser();
        $this->denyAccessUnlessGranted(UserVoter::CLOSE, $user);

        $form = $this->createForm(CloseAccountFormType::class, null, ['action' => $this->generateUrl('app_account_close')]);
        $form->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            return $this->renderAccount(['close' => $form], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $userMemberships = $memberships->findAllForUser($user);
        foreach ($userMemberships as $membership) {
            // Une agence ne doit jamais rester sans owner : transfert prealable obligatoire.
            if ($membership->isOwner() && $memberships->countOwners($membership->getOrganizationId()) <= 1) {
                $this->addFlash('error', 'account.close.last_owner');

                return $this->redirectToRoute('app_account');
            }
        }

        $userId = $user->getId();
        try {
            // Une seule transaction. Les adhesions partent D'ABORD (c'est la que le garde-fou PostgreSQL "dernier
            // owner" peut refuser en cas de course) ; l'utilisateur n'est anonymise qu'ensuite : un refus laisse donc
            // le compte, la session et l'etat en memoire intacts.
            $closed = $this->entityManager->wrapInTransaction(function () use ($user, $userId, $userMemberships, $resetRequests): bool {
                // Le dernier SUPER_ADMIN actif ne se supprime pas lui-meme (meme regle que sa suspension / retrogradation,
                // verifiee SOUS verrou des lignes super-admin : une fermeture et une suspension simultanees se serialisent).
                if (\in_array('ROLE_SUPER_ADMIN', $user->getPlatformRoles(), true) && !$this->anotherActiveSuperAdminRemains($userId->toRfc4122())) {
                    return false;
                }

                foreach ($userMemberships as $membership) {
                    $this->audit->record('identity.member.left', $userId, $membership->getOrganizationId(), 'membership', $membership->getId()->toRfc4122(), [
                        'reason' => 'account_closed',
                    ]);
                    $this->entityManager->remove($membership);
                }
                $resetRequests->removeRequests($user);
                $this->entityManager->flush();

                $user->closeAndAnonymize($this->clock->now());
                $this->audit->record('identity.user.closed', $userId, subjectType: 'user', subjectId: $userId->toRfc4122());
                $this->entityManager->flush();

                return true;
            });
        } catch (DriverException $e) {
            // Course avec le retrait d'un autre owner : le garde-fou PostgreSQL refuse, le compte reste ouvert.
            if (!MembershipRepository::isLastOwnerViolation($e)) {
                throw $e;
            }
            $this->addFlash('error', 'account.close.last_owner');

            return $this->redirectToRoute('app_account');
        }

        if (!$closed) {
            $this->addFlash('error', 'account.close.last_super_admin');

            return $this->redirectToRoute('app_account');
        }

        // Invalidation de la session (LogoutEvent : session detruite, jeton retire).
        $activeOrganization->clear();
        $security->logout(false);
        // Page de connexion : elle affiche le message (nouvelle session, anonyme).
        $this->addFlash('success', 'account.close.done');

        return $this->redirectToRoute('app_login');
    }

    /**
     * Verrouille TOUTES les lignes super-administrateur (meme ordre que UserAdminService : pas d'interblocage) puis dit
     * s'il en reste un autre, actif (ni ferme ni suspendu). Doit etre appelee DANS la transaction de la fermeture.
     */
    private function anotherActiveSuperAdminRemains(string $leavingId): bool
    {
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            "SELECT id, closed_at, suspended_at FROM app_user WHERE roles::jsonb @> '[\"ROLE_SUPER_ADMIN\"]'::jsonb ORDER BY id FOR UPDATE",
        );
        foreach ($rows as $row) {
            if (strtolower((string) $row['id']) !== $leavingId && null === $row['closed_at'] && null === $row['suspended_at']) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, FormInterface<mixed>> $overrides formulaires soumis en erreur
     */
    private function renderAccount(array $overrides, int $status = Response::HTTP_OK): Response
    {
        $user = $this->currentUser();

        return $this->render('identity/account/index.html.twig', [
            'profile_form' => $overrides['profile'] ?? $this->profileForm($user),
            'password_form' => $overrides['password'] ?? $this->createForm(ChangePasswordFormType::class, null, ['action' => $this->generateUrl('app_account_password')]),
            'email_form' => $overrides['email'] ?? $this->createForm(ChangeEmailFormType::class, null, ['action' => $this->generateUrl('app_account_email')]),
            'close_form' => $overrides['close'] ?? $this->createForm(CloseAccountFormType::class, null, ['action' => $this->generateUrl('app_account_close')]),
        ], new Response(status: $status));
    }

    /**
     * @return FormInterface<array{displayName: ?string, locale: string, emailNotifications: bool}>
     */
    private function profileForm(User $user): FormInterface
    {
        return $this->createForm(ProfileFormType::class, [
            'displayName' => $user->getDisplayName(),
            'locale' => $user->getLocale(),
            'emailNotifications' => $user->wantsEmailNotifications(),
        ], ['action' => $this->generateUrl('app_account_profile')]);
    }
}
