<?php

declare(strict_types=1);

namespace App\Identity\Ui\Controller;

use App\Identity\Domain\EmailAddress;
use App\Identity\Domain\User;
use App\Identity\Infrastructure\Doctrine\Repository\UserRepository;
use App\Identity\Ui\Form\EmailRequestFormType;
use App\Identity\Ui\Form\RegistrationFormType;
use App\Identity\Ui\Form\SetPasswordFormType;
use App\Identity\Ui\Mailer\IdentityMailer;
use App\Shared\Infrastructure\Audit\AuditLogger;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Uid\Uuid;
use SymfonyCasts\Bundle\VerifyEmail\Exception\VerifyEmailExceptionInterface;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelperInterface;

/**
 * Inscription -> e-mail (lien signe, 1 h) -> CHOIX DU MOT DE PASSE par le proprietaire de la boite -> connexion.
 *
 * Le mot de passe n'est jamais demande a l'inscription : c'est la personne qui prouve controler l'adresse
 * (en cliquant le lien recu) qui le choisit. Un tiers qui inscrit l'adresse d'autrui ne peut donc ni fixer
 * le mot de passe ni verifier le compte (anti pre-detournement). Jusqu'a ce choix, le compte est non verifie
 * et son mot de passe est inutilisable (empreinte d'octets aleatoires que personne ne connait).
 *
 * Anti-enumeration : la reponse est IDENTIQUE que l'adresse existe ou non (meme redirection,
 * meme page, un e-mail dans les deux cas : lien pour un nouveau compte ou un compte non verifie,
 * avertissement "compte existant" sinon). L'empreinte aleatoire est calculee dans tous les cas
 * (cout comparable).
 */
#[Route('/{_locale}', requirements: ['_locale' => self::LOCALES])]
final class RegistrationController extends IdentityController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserRepository $users,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly VerifyEmailHelperInterface $verifyEmailHelper,
        private readonly IdentityMailer $mailer,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/register', name: 'app_register', methods: ['GET', 'POST'])]
    public function register(
        Request $request,
        RateLimiterFactoryInterface $registrationLimiter,
        RateLimiterFactoryInterface $verificationEmailResendLimiter,
    ): Response {
        if (null !== $this->getUser()) {
            return $this->redirectToRoute('app_account');
        }

        $form = $this->createForm(RegistrationFormType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            // Limite depassee : meme reponse (aucune information), aucun compte ni e-mail.
            $ip = $request->getClientIp() ?? 'unknown';
            if ($registrationLimiter->create('ip-'.$ip)->consume()->isAccepted()) {
                $email = EmailAddress::normalize((string) $form->get('email')->getData());
                $this->handleRegistration(
                    $email,
                    $request->getLocale(),
                    $verificationEmailResendLimiter->create('ip-'.$ip.'-'.hash('sha256', $email)),
                );
            }

            return $this->redirectToRoute('app_register_check_email');
        }

        return $this->render('identity/registration/register.html.twig', [
            'form' => $form,
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route('/register/check-email', name: 'app_register_check_email', methods: ['GET'])]
    public function checkEmail(): Response
    {
        return $this->render('identity/registration/check_email.html.twig');
    }

    /**
     * Lien de l'e-mail : utilisable sans etre connecte (autre navigateur), l'identite est portee
     * par la signature (id + adresse) et son expiration.
     *
     * GET : page "Choisissez votre mot de passe" ; le compte reste NON verifie. POST (meme URL signee,
     * signature revalidee) : le compte n'est verifie, avec le mot de passe choisi, que si le formulaire
     * est valide. Un compte deja verifie ne reouvre jamais le formulaire : le lien est a usage unique.
     */
    #[Route('/verify/email', name: 'app_verify_email', methods: ['GET', 'POST'])]
    public function verify(Request $request): Response
    {
        $user = $this->findUserFromQuery($request);
        if (null === $user) {
            return $this->invalidLink();
        }

        try {
            $this->verifyEmailHelper->validateEmailConfirmationFromRequest($request, $user->getId()->toRfc4122(), $user->getEmail());
        } catch (VerifyEmailExceptionInterface) {
            return $this->invalidLink();
        }

        // Lien deja utilise (compte verifie) : message neutre, aucun changement possible.
        if ($user->isVerified()) {
            return $this->invalidLink();
        }

        $form = $this->createForm(SetPasswordFormType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $subject = $user->getId()->toRfc4122();
            $user->setPassword($this->passwordHasher->hashPassword($user, (string) $form->get('plainPassword')->getData()));
            $user->markVerified($this->clock->now());
            $this->audit->record('identity.user.email_verified', $user->getId(), subjectType: 'user', subjectId: $subject);
            $this->audit->record('identity.user.password_set', $user->getId(), subjectType: 'user', subjectId: $subject);
            $this->entityManager->flush();

            $this->addFlash('success', 'identity.verify.success');

            return $this->redirectToRoute('app_login');
        }

        return $this->render('identity/registration/set_password.html.twig', [
            'form' => $form,
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route('/verify/resend', name: 'app_verify_resend', methods: ['GET', 'POST'])]
    public function resend(Request $request, RateLimiterFactoryInterface $verificationEmailResendLimiter): Response
    {
        $form = $this->createForm(EmailRequestFormType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $email = EmailAddress::normalize((string) $form->get('email')->getData());
            $limiter = $verificationEmailResendLimiter->create('ip-'.($request->getClientIp() ?? 'unknown').'-'.hash('sha256', $email));
            if ($limiter->consume()->isAccepted()) {
                $user = $this->users->findOneByEmail($email);
                if (null !== $user && !$user->isVerified() && !$user->isClosed()) {
                    $this->sendVerification($user);
                }
            }

            // Reponse identique dans tous les cas (anti-enumeration).
            return $this->redirectToRoute('app_register_check_email');
        }

        return $this->render('identity/registration/resend.html.twig', [
            'form' => $form,
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    private function invalidLink(): Response
    {
        $this->addFlash('error', 'identity.verify.invalid');

        return $this->redirectToRoute('app_verify_resend');
    }

    private function handleRegistration(string $email, string $locale, LimiterInterface $resendLimiter): void
    {
        $existing = $this->users->findOneByEmail($email);
        if (null !== $existing) {
            // Aucun mot de passe n'est modifie ici, jamais. Empreinte jetee : meme cout que pour un nouveau compte.
            $this->unusablePasswordHash($existing);
            $this->notifyExistingAccount($existing, $resendLimiter);

            return;
        }

        $user = new User($email, $this->clock->now());
        $user->changeLocale($locale);
        $user->setPassword($this->unusablePasswordHash($user));
        $this->entityManager->persist($user);
        $this->audit->record('identity.user.registered', $user->getId(), subjectType: 'user', subjectId: $user->getId()->toRfc4122());

        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            // Inscription concurrente de la meme adresse : meme reponse, rien d'autre.
            return;
        }

        $this->sendVerification($user);
    }

    /**
     * Mot de passe d'un compte pas encore active : empreinte de 32 octets aleatoires que personne ne connait
     * (hex, pour eviter toute troncature par le hacheur). Le vrai mot de passe est choisi apres le clic du lien.
     */
    private function unusablePasswordHash(User $user): string
    {
        return $this->passwordHasher->hashPassword($user, bin2hex(random_bytes(32)));
    }

    private function notifyExistingAccount(User $user, LimiterInterface $resendLimiter): void
    {
        if ($user->isClosed()) {
            return;
        }
        if (!$user->isVerified()) {
            // Nouveau lien (anti-spam par adresse + IP), mot de passe inchange.
            if ($resendLimiter->consume()->isAccepted()) {
                $this->sendVerification($user);
            }

            return;
        }

        $this->mailer->send($user->getEmail(), IdentityMailer::ACCOUNT_EXISTS, $user->getLocale(), [
            'login_url' => $this->generateUrl('app_login', ['_locale' => $user->getLocale()], UrlGeneratorInterface::ABSOLUTE_URL),
            'reset_url' => $this->generateUrl('app_forgot_password_request', ['_locale' => $user->getLocale()], UrlGeneratorInterface::ABSOLUTE_URL),
        ]);
    }

    private function sendVerification(User $user): void
    {
        $id = $user->getId()->toRfc4122();
        $signature = $this->verifyEmailHelper->generateSignature(
            'app_verify_email',
            $id,
            $user->getEmail(),
            ['id' => $id, '_locale' => $user->getLocale()],
        );

        $this->mailer->send($user->getEmail(), IdentityMailer::VERIFY_EMAIL, $user->getLocale(), [
            'signed_url' => $signature->getSignedUrl(),
            'expires_key' => $signature->getExpirationMessageKey(),
            'expires_data' => $signature->getExpirationMessageData(),
        ]);
    }

    private function findUserFromQuery(Request $request): ?User
    {
        $id = $request->query->getString('id');
        if (!Uuid::isValid($id)) {
            return null;
        }
        $user = $this->users->find(Uuid::fromString($id));

        return null !== $user && !$user->isClosed() ? $user : null;
    }
}
