<?php

declare(strict_types=1);

namespace App\Tests\Integration\Identity;

use App\Identity\Infrastructure\Doctrine\Repository\UserRepository;
use App\Shared\Domain\Audit\AuditLog;
use App\Tests\Integration\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class CreateAdminCommandTest extends DatabaseTestCase
{
    private const PASSWORD = 'correct horse battery staple';

    public function testCreatesVerifiedAdminWithHashedPasswordAndAuditTrail(): void
    {
        $tester = $this->tester();
        $tester->setInputs([self::PASSWORD, self::PASSWORD]);

        $tester->execute(['email' => 'Root@Example.test']);

        $tester->assertCommandIsSuccessful();
        $user = $this->users()->findOneByEmail('root@example.test');
        self::assertNotNull($user);
        self::assertContains('ROLE_ADMIN', $user->getRoles());
        self::assertNotContains('ROLE_SUPER_ADMIN', $user->getRoles());
        self::assertTrue($user->isVerified());
        self::assertNotSame(self::PASSWORD, $user->getPassword());
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertTrue($hasher->isPasswordValid($user, self::PASSWORD));
        self::assertStringNotContainsString(self::PASSWORD, $tester->getDisplay());

        $audit = $this->em->getRepository(AuditLog::class)->findOneBy(['subjectId' => $user->getId()->toRfc4122()]);
        self::assertNotNull($audit);
        self::assertSame('identity.admin.created', $audit->getAction());
    }

    public function testSuperOptionGrantsSuperAdmin(): void
    {
        $tester = $this->tester();
        $tester->setInputs([self::PASSWORD, self::PASSWORD]);

        $tester->execute(['email' => 'root@example.test', '--super' => true]);

        $tester->assertCommandIsSuccessful();
        self::assertContains('ROLE_SUPER_ADMIN', $this->users()->findOneByEmail('root@example.test')?->getRoles() ?? []);
    }

    public function testPasswordIsNeverAcceptedAsAnArgument(): void
    {
        $application = new Application(self::$kernel ?? self::bootKernel());
        $definition = $application->find('app:user:create-admin')->getDefinition();
        $names = [...array_keys($definition->getArguments()), ...array_keys($definition->getOptions())];

        self::assertSame([], preg_grep('/pass/i', $names));
    }

    public function testRefusesNonInteractiveRun(): void
    {
        $tester = $this->tester();

        $status = $tester->execute(['email' => 'root@example.test'], ['interactive' => false]);

        self::assertSame(Command::FAILURE, $status);
        self::assertNull($this->users()->findOneByEmail('root@example.test'));
    }

    public function testRejectsMismatchedOrShortPasswords(): void
    {
        $tester = $this->tester();
        $tester->setInputs([self::PASSWORD, 'something else entirely']);
        self::assertSame(Command::INVALID, $tester->execute(['email' => 'root@example.test']));

        $tester->setInputs(['short', 'short']);
        self::assertSame(Command::INVALID, $tester->execute(['email' => 'root@example.test']));

        self::assertNull($this->users()->findOneByEmail('root@example.test'));
    }

    public function testRejectsDuplicateEmail(): void
    {
        $this->newUser('root');
        $this->em->flush();

        $tester = $this->tester();
        $tester->setInputs([self::PASSWORD, self::PASSWORD]);

        self::assertSame(Command::FAILURE, $tester->execute(['email' => 'ROOT@example.test']));
    }

    private function tester(): CommandTester
    {
        $application = new Application(self::$kernel ?? self::bootKernel());

        return new CommandTester($application->find('app:user:create-admin'));
    }

    private function users(): UserRepository
    {
        $users = self::getContainer()->get(UserRepository::class);

        return $users;
    }
}
