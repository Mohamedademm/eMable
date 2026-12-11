<?php

declare(strict_types=1);

namespace App\Tests\Functional\Identity;

use App\Identity\Domain\Membership;
use App\Identity\Domain\Organization;
use App\Identity\Domain\OrganizationRole;
use App\Identity\Domain\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use OTPHP\TOTP;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Base des tests fonctionnels Identity, sur la base de TEST (emable_test, jamais la production).
 *
 * - Un seul noyau pour tout le test (disableReboot) : la connexion DBAL et sa transaction survivent
 *   aux requetes ; tout est annule en fin de test (aucune donnee ne persiste).
 * - Entre deux requetes, Symfony reinitialise les services (gestionnaire d'entites vide, journal des
 *   e-mails vide) : les e-mails sont donc lus JUSTE apres la requete qui les met en file.
 * - Limiteurs de debit et cache anti-rejeu TOTP vides au debut de chaque test (tests independants).
 * - Adresses en @example.test uniquement ; mot de passe FICTIF propre aux tests.
 */
abstract class IdentityWebTestCase extends WebTestCase
{
    /** Mot de passe fictif des tests (pas un secret, jamais utilise hors tests). */
    protected const PASSWORD = 'Test-only-Pa55phrase-k9Xq';

    protected KernelBrowser $client;
    protected EntityManagerInterface $em;
    protected Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->client->followRedirects(false);

        $container = static::getContainer();
        foreach (['cache.rate_limiter', 'cache.app'] as $pool) {
            $cache = $container->has($pool) ? $container->get($pool) : null;
            if ($cache instanceof CacheItemPoolInterface) {
                $cache->clear();
            }
        }

        $this->em = $container->get(EntityManagerInterface::class);
        $this->connection = $this->em->getConnection();
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        while ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        parent::tearDown();
    }

    // --- Donnees -------------------------------------------------------------------------

    /**
     * @param list<string> $platformRoles
     */
    protected function createUser(string $email, bool $verified = true, array $platformRoles = []): User
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        $now = new \DateTimeImmutable();
        $user = new User($email, $now);
        $user->setPassword($hasher->hashPassword($user, self::PASSWORD));
        if ($verified) {
            $user->markVerified($now);
        }
        foreach ($platformRoles as $role) {
            $user->grantPlatformRole($role);
        }
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    protected function createOrganization(string $slug): Organization
    {
        $organization = new Organization('Agence '.$slug, $slug, new \DateTimeImmutable());
        $this->em->persist($organization);
        $this->em->flush();

        return $organization;
    }

    protected function addMember(User $user, Organization $organization, OrganizationRole $role): Membership
    {
        $user = $this->em->getReference(User::class, $user->getId());
        $organization = $this->em->getReference(Organization::class, $organization->getId());
        \assert(null !== $user && null !== $organization);
        $membership = new Membership($user, $organization, $role, new \DateTimeImmutable());
        $this->em->persist($membership);
        $this->em->flush();

        return $membership;
    }

    /**
     * Lecture directe en SQL (hors filtre d'organisation, hors gestionnaire d'entites) : etat reel en base.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>|false
     */
    protected function row(string $sql, array $params = []): array|false
    {
        return $this->connection->fetchAssociative($sql, $params);
    }

    /**
     * @param array<string, mixed> $params
     */
    protected function countRows(string $sql, array $params = []): int
    {
        return (int) $this->connection->fetchOne($sql, $params);
    }

    protected function auditCount(string $action, ?string $actorId = null, ?string $organizationId = null): int
    {
        $sql = 'SELECT COUNT(*) FROM audit_log WHERE action = :action';
        $params = ['action' => $action];
        if (null !== $actorId) {
            $sql .= ' AND actor_id = :actor';
            $params['actor'] = $actorId;
        }
        if (null !== $organizationId) {
            $sql .= ' AND organization_id = :organization';
            $params['organization'] = $organizationId;
        }

        return $this->countRows($sql, $params);
    }

    // --- Navigation ----------------------------------------------------------------------

    protected function submitLogin(string $email, string $password = self::PASSWORD): void
    {
        $crawler = $this->client->request('GET', '/fr/login');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form[action="/fr/login"]')->form([
            '_username' => $email,
            '_password' => $password,
        ]));
    }

    /**
     * Connexion complete (sans 2e facteur) : retourne la page atteinte apres les redirections.
     */
    protected function login(string $email, string $password = self::PASSWORD): Crawler
    {
        $this->submitLogin($email, $password);

        return $this->followAll();
    }

    protected function followAll(): Crawler
    {
        $crawler = $this->client->getCrawler();
        for ($i = 0; $i < 8 && $this->client->getResponse()->isRedirection(); ++$i) {
            $crawler = $this->client->followRedirect();
        }

        return $crawler;
    }

    protected function currentPath(): string
    {
        return $this->client->getRequest()->getPathInfo();
    }

    protected function logout(): void
    {
        $crawler = $this->client->request('GET', '/fr/account');
        $this->client->submit($crawler->filter('form[action="/logout"]')->form());
        $this->followAll();
    }

    protected function isLoggedIn(): bool
    {
        $this->client->request('GET', '/fr/account');

        return $this->client->getResponse()->isSuccessful();
    }

    /**
     * Soumet un formulaire identifie par son selecteur sur la page courante.
     *
     * @param array<string, mixed> $values
     */
    protected function submitForm(Crawler $crawler, string $selector, array $values = []): void
    {
        $node = $crawler->filter($selector);
        self::assertCount(1, $node, \sprintf('Formulaire "%s" introuvable.', $selector));
        $this->client->submit($node->form($values));
    }

    // --- E-mails (file Messenger en memoire) -----------------------------------------------

    /**
     * @return list<Email>
     */
    protected function queuedEmails(): array
    {
        return array_values(array_filter(self::getMailerMessages(), static fn (object $m): bool => $m instanceof Email));
    }

    protected function linkFrom(Email $email, string $linkId): string
    {
        $link = (new Crawler((string) $email->getHtmlBody()))->filter('#'.$linkId);
        self::assertCount(1, $link, \sprintf('Lien #%s absent de l\'e-mail.', $linkId));

        return (string) $link->attr('href');
    }

    /**
     * Soumet le formulaire d'inscription (e-mail seul, aucun mot de passe) et retourne le lien signe de
     * l'e-mail mis en file, ou null si aucun e-mail de verification n'est parti.
     */
    protected function register(string $email): ?string
    {
        $crawler = $this->client->request('GET', '/fr/register');
        self::assertResponseIsSuccessful();
        $this->submitForm($crawler, 'form[name="registration_form"]', ['registration_form[email]' => $email]);
        self::assertResponseRedirects('/fr/register/check-email');

        foreach ($this->queuedEmails() as $mail) {
            if ($this->trans('email.verify_email.subject') === $mail->getSubject()) {
                return $this->linkFrom($mail, 'verify-link');
            }
        }

        return null;
    }

    /**
     * Ouvre le lien signe (GET) et retourne la page "Choisissez votre mot de passe".
     */
    protected function openSetPasswordPage(string $link): Crawler
    {
        $crawler = $this->client->request('GET', $link);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('form[name="set_password_form"]'));

        return $crawler;
    }

    /**
     * Soumet le formulaire de choix du mot de passe de la page courante (POST vers la meme URL signee).
     */
    protected function submitSetPassword(Crawler $crawler, string $password, ?string $confirmation = null): void
    {
        $this->submitForm($crawler, 'form[name="set_password_form"]', [
            'set_password_form[plainPassword][first]' => $password,
            'set_password_form[plainPassword][second]' => $confirmation ?? $password,
        ]);
    }

    /**
     * Etat reel du compte en base : [verified_at, password].
     *
     * @return array{verified_at: ?string, password: string}
     */
    protected function accountState(string $email): array
    {
        $row = $this->row('SELECT verified_at, password FROM app_user WHERE email = :e', ['e' => $email]);
        self::assertIsArray($row);

        return ['verified_at' => $row['verified_at'], 'password' => (string) $row['password']];
    }

    protected static function recipient(Email $email): string
    {
        return $email->getTo()[0]->getAddress();
    }

    // --- Session du navigateur de test ------------------------------------------------------

    /**
     * Jeton CSRF VALIDE dans la session du navigateur, pour une action dont la page n'a jamais ete
     * affichee (ex. ligne d'une autre agence) : prouve que c'est la barriere d'acces, et non le CSRF,
     * qui refuse la requete.
     */
    protected function csrfToken(string $tokenId): string
    {
        return $this->withBrowserSession(static function () use ($tokenId): string {
            return static::getContainer()->get(CsrfTokenManagerInterface::class)->getToken($tokenId)->getValue();
        });
    }

    /**
     * Ecrit directement dans la session du navigateur (simulation d'une session alteree).
     */
    protected function setSessionValue(string $key, mixed $value): void
    {
        $this->withBrowserSession(static function (SessionInterface $session) use ($key, $value): void {
            $session->set($key, $value);
        });
    }

    /**
     * @template T
     *
     * @param callable(SessionInterface): T $callback
     *
     * @return T
     */
    private function withBrowserSession(callable $callback): mixed
    {
        $container = static::getContainer();
        $cookie = $this->client->getCookieJar()->get('MOCKSESSID');
        self::assertNotNull($cookie, 'Aucune session ouverte dans le navigateur de test.');

        $session = $container->get('session.factory')->createSession();
        $session->setId($cookie->getValue());
        $session->start();

        $request = Request::create('/');
        $request->setSession($session);
        $stack = $container->get(RequestStack::class);
        $stack->push($request);
        try {
            $result = $callback($session);
        } finally {
            $stack->pop();
        }
        $session->save();

        return $result;
    }

    // --- Divers --------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $parameters
     */
    protected function trans(string $key, array $parameters = [], string $domain = 'messages', string $locale = 'fr'): string
    {
        return static::getContainer()->get(TranslatorInterface::class)->trans($key, $parameters, $domain, $locale);
    }

    protected static function totpCode(string $secret): string
    {
        if ('' === $secret) {
            self::fail('Cle TOTP vide.');
        }

        return TOTP::createFromSecret($secret, new NativeClock())->now();
    }

    /**
     * Page HTML sans les parties qui changent a chaque requete (nonce CSP, jetons) : comparaison stricte.
     */
    protected static function stableHtml(string $html): string
    {
        $html = (string) preg_replace('/nonce="[^"]*"/', 'nonce=""', $html);
        $html = (string) preg_replace('/<meta name="csp-nonce" content="[^"]*">/', '<meta name="csp-nonce" content="">', $html);
        $html = (string) preg_replace('/name="(_token|_csrf_token|[a-z_]+\[_token\])" value="[^"]*"/', 'name="$1" value=""', $html);

        return $html;
    }

    protected function flashText(Crawler $crawler): string
    {
        return implode(' | ', $crawler->filter('.alert')->each(static fn (Crawler $n): string => trim($n->text())));
    }
}
