<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Console;

use App\Identity\Domain\Exception\IdentityError;
use App\Identity\Domain\RoleCatalog;
use App\Identity\Domain\User;
use App\Identity\Infrastructure\Doctrine\Repository\UserRepository;
use App\Shared\Infrastructure\Audit\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Cree un administrateur. Le mot de passe est TOUJOURS demande de facon interactive
 * (masque, avec confirmation) : jamais en argument/option (historique shell, liste des processus).
 * Le MFA (TOTP) devra etre active a la premiere connexion (obligatoire pour les admins).
 */
#[AsCommand(name: 'app:user:create-admin', description: 'Create a platform administrator (password asked interactively).')]
final class CreateAdminCommand extends Command
{
    public const MIN_PASSWORD_LENGTH = 12;

    public function __construct(
        private readonly UserRepository $users,
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly AuditLogger $auditLogger,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('email', InputArgument::REQUIRED, 'E-mail of the administrator')
            ->addOption('super', null, InputOption::VALUE_NONE, 'Grant ROLE_SUPER_ADMIN instead of ROLE_ADMIN');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!$input->isInteractive()) {
            $io->error('This command must be run interactively (the password is never accepted as an argument).');

            return Command::FAILURE;
        }

        $email = $input->getArgument('email');
        try {
            $user = new User(\is_string($email) ? $email : '', $this->clock->now());
        } catch (IdentityError) {
            $io->error('Invalid e-mail address.');

            return Command::INVALID;
        }

        if (null !== $this->users->findOneByEmail($user->getEmail())) {
            $io->error('A user with this e-mail already exists.');

            return Command::FAILURE;
        }

        $password = $this->askPassword($io, $input, 'Password (min. '.self::MIN_PASSWORD_LENGTH.' characters)');
        if (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
            $io->error('Password is too short.');

            return Command::INVALID;
        }
        if (!hash_equals($password, $this->askPassword($io, $input, 'Repeat the password'))) {
            $io->error('Passwords do not match.');

            return Command::INVALID;
        }

        $role = $input->getOption('super') ? RoleCatalog::ROLE_SUPER_ADMIN : RoleCatalog::ROLE_ADMIN;
        $now = $this->clock->now();
        $user->setPassword($this->passwordHasher->hashPassword($user, $password));
        $user->grantPlatformRole($role);
        $user->markVerified($now);

        $this->entityManager->persist($user);
        $this->auditLogger->record(
            'identity.admin.created',
            subjectType: 'user',
            subjectId: $user->getId()->toRfc4122(),
            context: ['role' => $role, 'via' => 'console'],
        );
        $this->entityManager->flush();

        $io->success(\sprintf('Administrator %s created with %s. TOTP enrollment is required at first login.', $user->getEmail(), $role));

        return Command::SUCCESS;
    }

    private function askPassword(SymfonyStyle $io, InputInterface $input, string $label): string
    {
        $question = new Question($label);
        // Terminal reel : saisie masquee. Flux injecte (tests via CommandTester) : pas de masquage,
        // car sous Windows le masquage lance hiddeninput.exe qui lit la console, pas le flux.
        $question->setHidden(!($input instanceof StreamableInputInterface && null !== $input->getStream()));
        $question->setHiddenFallback(false);
        $question->setTrimmable(false);

        $answer = $io->askQuestion($question);

        // Non tronque (les espaces du mot de passe comptent) : on retire seulement la fin de ligne.
        return \is_string($answer) ? rtrim($answer, "\r\n") : '';
    }
}
