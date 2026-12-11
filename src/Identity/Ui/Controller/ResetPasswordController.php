<?php

declare(strict_types=1);

namespace App\Identity\Ui\Controller;

use App\Identity\Domain\EmailAddress;
use App\Identity\Domain\User;
use App\Identity\Infrastructure\Doctrine\Repository\UserRepository;
use App\Identity\Ui\Form\EmailRequestFormType;
use App\Identity\Ui\Form\ResetPasswordFormType;
use App\Identity\Ui\Mailer\IdentityMailer;
use App\Shared\Infrastructure\Audit\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use SymfonyCasts\Bundle\ResetPassword\Exception\ResetPasswordExceptionInterface;
use SymfonyCasts\Bundle\ResetPassword\Model\ResetPasswordToken;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;

/**
 * Mot de passe oublie (symfonycasts/reset-password-bundle, depot Doctrine reel).
 *
 * Anti-enumeration : meme redirection et meme page "verifiez vos e-mails" que l'adresse
 * existe ou non, que la limite soit atteinte ou non (jeton factice pour l'expiration affichee).
 * Le jeton du lien est deplace en session puis retire de l'URL (pas de fuite par Referer/historique).
 */
#[Route('/{_locale}/reset-password', requirements: ['_locale' => self::LOCALES])]
final class ResetPasswordController extends IdentityController
{
    private const SESSION_PUBLIC_TOKEN = 'identity.reset_password.public_token';
    private const SESSION_TOKEN_OBJECT = 'identity.reset_password.token_object';

    public function __construct(
        private readonly ResetPasswordHelperInterface $resetPasswordHelper,
        private readonly EntityManagerInterface $entityManager,
        private readonly UserRepository $users,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly IdentityMailer $mailer,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('', name: 'app_forgot_password_request', methods: ['GET', 'POST'])]
    public function request(Request $request, RateLimiterFactoryInterface $passwordResetRequestLimiter): Response
    {
        $form = $this->createForm(EmailRequestFormType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $email = EmailAddress::normalize((string) $form->get('email')->getData());
            $limiter = $passwordResetRequestLimiter->create('ip-'.($request->getClientIp() ?? 'unknown'));
            $token = null;
            if ($limiter->consume()->isAccepted()) {
                $token = $this->sendResetEmail($email);
            }

            $request->getSession()->set(self::SESSION_TOKEN_OBJECT, $token ?? $this->resetPasswordHelper->generateFakeResetToken());

            return $this->redirectToRoute('app_check_email');
        }

        return $this->render('identity/reset_password/request.html.twig', [
            'form' => $form,
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route('/check-email', name: 'app_check_email', methods: ['GET'])]
    public function checkEmail(Request $request): Response
    {
        $token = $request->getSession()->get(self::SESSION_TOKEN_OBJECT);
        if (!$token instanceof ResetPasswordToken) {
            $token = $this->resetPasswordHelper->generateFakeResetToken();
        }

        return $this->render('identity/reset_password/check_email.html.twig', [
            'reset_token' => $token,
        ]);
    }

    #[Route('/reset/{token}', name: 'app_reset_password', requirements: ['token' => '[A-Za-z0-9]{1,100}'], defaults: ['token' => null], methods: ['GET', 'POST'])]
    public function reset(Request $request, ?string $token = null): Response
    {
        $session = $request->getSession();
        if (null !== $token) {
            $session->set(self::SESSION_PUBLIC_TOKEN, $token);

            return $this->redirectToRoute('app_reset_password');
        }

        $token = $session->get(self::SESSION_PUBLIC_TOKEN);
        if (!\is_string($token) || '' === $token) {
            throw $this->createNotFoundException();
        }

        try {
            $user = $this->resetPasswordHelper->validateTokenAndFetchUser($token);
        } catch (ResetPasswordExceptionInterface) {
            $this->cleanSession($request);
            $this->addFlash('error', 'identity.reset.invalid');

            return $this->redirectToRoute('app_forgot_password_request');
        }

        if (!$user instanceof User || $user->isClosed()) {
            $this->cleanSession($request);
            $this->addFlash('error', 'identity.reset.invalid');

            return $this->redirectToRoute('app_forgot_password_request');
        }

        $form = $this->createForm(ResetPasswordFormType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            // Jeton a usage unique : retire avant le changement.
            $this->resetPasswordHelper->removeResetRequest($token);

            $user->setPassword($this->passwordHasher->hashPassword($user, (string) $form->get('plainPassword')->getData()));
            // Le lien recu prouve la maitrise de l'adresse.
            $user->markVerified($this->clock->now());
            $this->audit->record('identity.user.password_reset', $user->getId(), subjectType: 'user', subjectId: $user->getId()->toRfc4122());
            $this->entityManager->flush();

            $this->cleanSession($request);
            $this->addFlash('success', 'identity.reset.success');

            return $this->redirectToRoute('app_login');
        }

        return $this->render('identity/reset_password/reset.html.twig', [
            'form' => $form,
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    private function sendResetEmail(string $email): ?ResetPasswordToken
    {
        $user = $this->users->findOneByEmail($email);
        if (null === $user || $user->isClosed()) {
            return null;
        }

        try {
            $resetToken = $this->resetPasswordHelper->generateResetToken($user);
        } catch (ResetPasswordExceptionInterface) {
            // Demande trop rapprochee (throttle du bundle) : rien de plus, meme reponse.
            return null;
        }

        $this->mailer->send($user->getEmail(), IdentityMailer::RESET_PASSWORD, $user->getLocale(), [
            'reset_url' => $this->generateUrl('app_reset_password', [
                '_locale' => $user->getLocale(),
                'token' => $resetToken->getToken(),
            ], UrlGeneratorInterface::ABSOLUTE_URL),
            'expires_key' => $resetToken->getExpirationMessageKey(),
            'expires_data' => $resetToken->getExpirationMessageData(),
        ]);
        $this->audit->record('identity.user.password_reset_requested', $user->getId(), subjectType: 'user', subjectId: $user->getId()->toRfc4122());
        $this->entityManager->flush();

        $resetToken->clearToken();

        return $resetToken;
    }

    private function cleanSession(Request $request): void
    {
        $session = $request->getSession();
        $session->remove(self::SESSION_PUBLIC_TOKEN);
        $session->remove(self::SESSION_TOKEN_OBJECT);
    }
}
