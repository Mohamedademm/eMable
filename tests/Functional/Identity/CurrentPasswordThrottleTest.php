<?php

declare(strict_types=1);

namespace App\Tests\Functional\Identity;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Lot 2.0 : le mot de passe ACTUEL demande par les formulaires du compte est protege contre la force brute
 * (5 essais / 15 min par utilisateur) : une session volee ne permet pas de le deviner.
 */
final class CurrentPasswordThrottleTest extends IdentityWebTestCase
{
    private const NEW_PASSWORD = 'Other-test-Pa55phrase-Zq81';

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function sensitiveForms(): iterable
    {
        yield 'mot de passe' => ['#password-form', 'change_password_form'];
        yield 'e-mail' => ['#email-form', 'change_email_form'];
        yield 'fermeture' => ['#close-form', 'close_account_form'];
    }

    #[DataProvider('sensitiveForms')]
    public function testSixthAttemptIsRefusedEvenWithTheRightPassword(string $selector, string $name): void
    {
        $user = $this->createUser('brute.force@example.test');
        $userId = $user->getId()->toRfc4122();
        $crawler = $this->login('brute.force@example.test');

        for ($i = 1; $i <= 5; ++$i) {
            $this->submitSensitive($crawler, $selector, $name, 'wrong-password-'.$i);
            self::assertResponseStatusCodeSame(422);
            $crawler = $this->client->getCrawler();
            self::assertStringContainsString($this->trans('account.password.current_invalid'), $crawler->filter('#'.$name.'_currentPassword_error')->text());
        }

        // 6e essai avec le BON mot de passe : refuse par la limitation, aucun effet.
        $this->submitSensitive($crawler, $selector, $name, self::PASSWORD);
        self::assertResponseStatusCodeSame(422);
        $crawler = $this->client->getCrawler();
        self::assertStringContainsString($this->trans('identity.mfa.too_many_attempts'), $crawler->filter('#'.$name.'_currentPassword_error')->text());

        $row = $this->row('SELECT email, pending_email, password, closed_at FROM app_user WHERE id = :id', ['id' => $userId]);
        self::assertIsArray($row);
        self::assertSame('brute.force@example.test', $row['email']);
        self::assertNull($row['pending_email'], 'Aucun changement d\'e-mail demande.');
        self::assertNull($row['closed_at'], 'Compte non ferme.');
        self::assertSame($user->getPassword(), $row['password'], 'Mot de passe inchange.');
        self::assertSame(0, $this->auditCount('identity.user.password_changed'));
        self::assertSame(0, $this->auditCount('identity.user.closed'));
        self::assertSame(0, $this->auditCount('identity.user.email_change_requested'));
    }

    public function testASuccessResetsTheCounter(): void
    {
        $this->createUser('reset.counter@example.test');
        $crawler = $this->login('reset.counter@example.test');

        for ($i = 1; $i <= 4; ++$i) {
            $this->submitSensitive($crawler, '#email-form', 'change_email_form', 'wrong-password-'.$i);
            $crawler = $this->client->getCrawler();
        }
        // 5e essai correct : accepte, compteur remis a zero.
        $this->submitSensitive($crawler, '#email-form', 'change_email_form', self::PASSWORD);
        self::assertResponseRedirects('/fr/account');
        $crawler = $this->followAll();

        // Cinq nouveaux essais faux sont de nouveau tous traites comme "faux" (pas encore bloques).
        for ($i = 1; $i <= 5; ++$i) {
            $this->submitSensitive($crawler, '#email-form', 'change_email_form', 'wrong-again-'.$i);
            $crawler = $this->client->getCrawler();
            self::assertStringContainsString($this->trans('account.password.current_invalid'), $crawler->filter('#change_email_form_currentPassword_error')->text(), 'Essai '.$i);
        }
    }

    public function testTheBudgetIsPerUser(): void
    {
        $this->createUser('victim@example.test');
        $this->createUser('other@example.test');
        $crawler = $this->login('victim@example.test');
        for ($i = 1; $i <= 6; ++$i) {
            $this->submitSensitive($crawler, '#email-form', 'change_email_form', 'wrong-password-'.$i);
            $crawler = $this->client->getCrawler();
        }
        $this->logout();

        $crawler = $this->login('other@example.test');
        $this->submitSensitive($crawler, '#email-form', 'change_email_form', self::PASSWORD);
        self::assertResponseRedirects('/fr/account');
    }

    private function submitSensitive(Crawler $crawler, string $selector, string $name, string $currentPassword): void
    {
        $values = [$name.'[currentPassword]' => $currentPassword];
        switch ($name) {
            case 'change_password_form':
                $values[$name.'[plainPassword][first]'] = self::NEW_PASSWORD;
                $values[$name.'[plainPassword][second]'] = self::NEW_PASSWORD;
                break;
            case 'change_email_form':
                $values[$name.'[newEmail]'] = 'brand.new@example.test';
                break;
            case 'close_account_form':
                $values[$name.'[confirm]'] = true;
                break;
        }
        $this->submitForm($crawler, $selector, $values);
    }
}
