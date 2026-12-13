<?php

declare(strict_types=1);

namespace App\Identity\Ui\Controller;

use App\Identity\Domain\User;
use App\Identity\Infrastructure\Security\TotpSecretCipher;
use App\Identity\Ui\Form\TotpCodeFormType;
use App\Shared\Infrastructure\Audit\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * MFA TOTP (scheb/2fa) : activation en 2 temps.
 *
 * 1. "Commencer" : un secret est genere et stocke, MFA PAS encore actif ; la page affiche la cle
 *    a saisir et le lien otpauth:// (aucun service externe de QR code).
 * 2. "Confirmer" : un code valide calcule par l'application active le MFA et genere 10 codes de
 *    secours, affiches UNE fois (seules leurs empreintes sont stockees), reponse non mise en cache.
 *
 * Les rôles de MFA_REQUIRED_ROLES ne peuvent pas desactiver le MFA.
 */
#[Route('/{_locale}/account/security', requirements: ['_locale' => self::LOCALES])]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
final class MfaController extends IdentityController
{
    public const CSRF_START = 'mfa_start';
    public const CSRF_CONFIRM = 'mfa_confirm';
    public const CSRF_BACKUP_CODES = 'mfa_backup_codes';
    public const CSRF_DISABLE = 'mfa_disable';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TotpAuthenticatorInterface $totpAuthenticator,
        private readonly TotpSecretCipher $secretCipher,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
        private readonly FormFactoryInterface $formFactory,
    ) {
    }

    #[Route('', name: 'app_mfa', methods: ['GET'])]
    public function index(): Response
    {
        return $this->renderSecurity($this->currentUser());
    }

    #[Route('/totp/start', name: 'app_mfa_start', methods: ['POST'])]
    public function start(Request $request): Response
    {
        $this->assertCsrf($request, self::CSRF_START);
        $user = $this->currentUser();

        if ($user->isTotpAuthenticationEnabled()) {
            // Redemarrer l'enrolement desactiverait le MFA actif : refuse.
            $this->addFlash('error', 'identity.mfa.already_enabled');

            return $this->redirectToRoute('app_mfa');
        }

        // Le secret n'est jamais stocke en clair (L3-l) ; sans cle valide, exception : l'activation est refusee (echec ferme).
        $user->startTotpEnrollment($this->secretCipher->encrypt($this->totpAuthenticator->generateSecret()));
        $this->audit->record('identity.mfa.enrollment_started', $user->getId(), subjectType: 'user', subjectId: $user->getId()->toRfc4122());
        $this->entityManager->flush();

        return $this->redirectToRoute('app_mfa');
    }

    #[Route('/totp/confirm', name: 'app_mfa_confirm', methods: ['POST'])]
    public function confirm(Request $request, RateLimiterFactoryInterface $mfaSetupLimiter): Response
    {
        $user = $this->currentUser();
        if (!$user->hasPendingTotpEnrollment()) {
            return $this->redirectToRoute('app_mfa');
        }

        $form = $this->codeForm('mfa_confirm_form', self::CSRF_CONFIRM, 'app_mfa_confirm');
        $form->handleRequest($request);
        if (!$this->isValidCode($form, $user, $mfaSetupLimiter)) {
            return $this->renderSecurity($user, ['confirm' => $form], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $user->confirmTotp($this->clock->now());
        $codes = $user->regenerateBackupCodes();
        $this->audit->record('identity.mfa.enabled', $user->getId(), subjectType: 'user', subjectId: $user->getId()->toRfc4122());
        $this->entityManager->flush();

        return $this->noStore($this->render('identity/mfa/backup_codes.html.twig', ['codes' => $codes]));
    }

    #[Route('/backup-codes', name: 'app_mfa_backup_codes', methods: ['POST'])]
    public function regenerateBackupCodes(Request $request, RateLimiterFactoryInterface $mfaSetupLimiter): Response
    {
        $user = $this->currentUser();
        if (!$user->isTotpAuthenticationEnabled()) {
            return $this->redirectToRoute('app_mfa');
        }

        $form = $this->codeForm('mfa_backup_form', self::CSRF_BACKUP_CODES, 'app_mfa_backup_codes');
        $form->handleRequest($request);
        if (!$this->isValidCode($form, $user, $mfaSetupLimiter)) {
            return $this->renderSecurity($user, ['backup' => $form], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $codes = $user->regenerateBackupCodes();
        $this->audit->record('identity.mfa.backup_codes_regenerated', $user->getId(), subjectType: 'user', subjectId: $user->getId()->toRfc4122());
        $this->entityManager->flush();

        return $this->noStore($this->render('identity/mfa/backup_codes.html.twig', ['codes' => $codes]));
    }

    #[Route('/totp/disable', name: 'app_mfa_disable', methods: ['POST'])]
    public function disable(Request $request, RateLimiterFactoryInterface $mfaSetupLimiter): Response
    {
        $user = $this->currentUser();
        if ($user->requiresMfa()) {
            $this->addFlash('error', 'identity.mfa.required_for_role');

            return $this->redirectToRoute('app_mfa');
        }
        if (!$user->isTotpAuthenticationEnabled() && !$user->hasPendingTotpEnrollment()) {
            return $this->redirectToRoute('app_mfa');
        }

        $form = $this->codeForm('mfa_disable_form', self::CSRF_DISABLE, 'app_mfa_disable', true);
        $form->handleRequest($request);
        if (!$this->isValidCode($form, $user, $mfaSetupLimiter)) {
            return $this->renderSecurity($user, ['disable' => $form], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $user->disableTotp();
        $this->audit->record('identity.mfa.disabled', $user->getId(), subjectType: 'user', subjectId: $user->getId()->toRfc4122());
        $this->entityManager->flush();
        $this->addFlash('success', 'identity.mfa.disabled');

        return $this->redirectToRoute('app_mfa');
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private function isValidCode(FormInterface $form, User $user, RateLimiterFactoryInterface $limiterFactory): bool
    {
        if (!$form->isSubmitted() || !$form->isValid()) {
            return false;
        }

        if (!$limiterFactory->create('user-'.$user->getId()->toRfc4122())->consume()->isAccepted()) {
            $form->addError(new FormError('identity.mfa.too_many_attempts', 'identity.mfa.too_many_attempts'));

            return false;
        }

        if (!$this->totpAuthenticator->checkCode($user, (string) $form->get('code')->getData())) {
            $form->get('code')->addError(new FormError('identity.mfa.code_invalid', 'identity.mfa.code_invalid'));

            return false;
        }

        return true;
    }

    /**
     * @return FormInterface<array{code: string}|null>
     */
    private function codeForm(string $name, string $csrfTokenId, string $route, bool $withPassword = false): FormInterface
    {
        // Nom DISTINCT par formulaire : sinon les champs des 3 formulaires de la page partagent le meme id HTML
        // (totp_code_form_code...) et les <label for> / aria-describedby pointent vers le mauvais champ.
        return $this->formFactory->createNamed($name, TotpCodeFormType::class, null, [
            'csrf_token_id' => $csrfTokenId,
            'with_password' => $withPassword,
            'action' => $this->generateUrl($route),
        ]);
    }

    /**
     * @param array<string, FormInterface<mixed>> $overrides
     */
    private function renderSecurity(User $user, array $overrides = [], int $status = Response::HTTP_OK): Response
    {
        $pending = $user->hasPendingTotpEnrollment();
        $stored = $pending ? $user->getTotpAuthenticationConfiguration()?->getSecret() : null;
        $secret = null !== $stored ? $this->secretCipher->decrypt($stored) : null;

        return $this->noStore($this->render('identity/mfa/index.html.twig', [
            'pending' => $pending,
            'enabled' => $user->isTotpAuthenticationEnabled(),
            'mfa_required' => $user->requiresMfa(),
            'backup_code_count' => $user->countBackupCodes(),
            // Cle groupee par 4 pour la saisie manuelle ; lien otpauth:// pour les applications.
            'secret' => null !== $secret ? trim(chunk_split($secret, 4, ' ')) : null,
            'otpauth_uri' => $pending ? $this->totpAuthenticator->getQRContent($user) : null,
            'confirm_form' => $pending ? ($overrides['confirm'] ?? $this->codeForm('mfa_confirm_form', self::CSRF_CONFIRM, 'app_mfa_confirm')) : null,
            'backup_form' => $user->isTotpAuthenticationEnabled() ? ($overrides['backup'] ?? $this->codeForm('mfa_backup_form', self::CSRF_BACKUP_CODES, 'app_mfa_backup_codes')) : null,
            'disable_form' => !$user->requiresMfa() && ($user->isTotpAuthenticationEnabled() || $pending)
                ? ($overrides['disable'] ?? $this->codeForm('mfa_disable_form', self::CSRF_DISABLE, 'app_mfa_disable', true))
                : null,
        ], new Response(status: $status)));
    }
}
