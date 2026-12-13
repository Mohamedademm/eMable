<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin\Shell;

use App\Identity\Domain\RoleCatalog;
use App\Identity\Domain\User;
use App\Identity\Infrastructure\Security\TotpSecretCipher;
use App\Tests\Functional\Identity\IdentityWebTestCase;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;

/**
 * Base des tests fonctionnels du back-office (Lot 3), sur la base de TEST (transaction annulee a la fin, aucun e-mail reel).
 *
 * `loginUser()` pose un jeton deja authentifie dans la session du navigateur de test : un utilisateur dont le MFA est
 * ACTIF y est donc « apres le 2e facteur » ; un utilisateur sans MFA actif est connecte SANS 2e facteur, exactement
 * l'etat que AdminMfaGuard doit refuser. Les parcours de connexion reels (mot de passe puis code) sont couverts par MfaTest.
 */
abstract class AdminWebTestCase extends IdentityWebTestCase
{
    /** Cle TOTP FICTIVE des tests (publique, ne protege rien). */
    protected const TOTP_SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    protected const UUID_SAMPLE = '0198f000-0000-7000-8000-000000000001';

    /**
     * @param list<string> $platformRoles
     */
    protected function createPlatformUser(string $email, array $platformRoles, bool $withMfa = true): User
    {
        $user = $this->createUser($email, true, $platformRoles);
        if ($withMfa) {
            $cipher = static::getContainer()->get(TotpSecretCipher::class);
            $user->startTotpEnrollment($cipher->encrypt(self::TOTP_SECRET));
            $user->confirmTotp(new \DateTimeImmutable());
            $this->em->flush();
        }

        return $user;
    }

    protected function loginAs(User $user): void
    {
        $this->client->loginUser($user, 'main');
    }

    /**
     * Routes du back-office telles que declarees au routeur (nom `admin_*`) : nom => [chemin, methodes, route].
     *
     * @return array<string, Route>
     */
    protected function adminRoutes(): array
    {
        $routes = [];
        foreach (static::getContainer()->get(RouterInterface::class)->getRouteCollection()->all() as $name => $route) {
            if (str_starts_with($name, 'admin_')) {
                $routes[$name] = $route;
            }
        }
        ksort($routes);
        self::assertNotSame([], $routes, 'Aucune route admin_* au routeur.');

        return $routes;
    }

    /**
     * URL concrete d'une route : chaque variable recoit un exemple qui respecte son exigence (langue, UUID, cle...).
     */
    protected function sampleUrl(string $name, Route $route): string
    {
        $params = [];
        preg_match_all('/\{(\w+)\}/', $route->getPath(), $variables);
        foreach ($variables[1] as $variable) {
            $requirement = $route->getRequirement($variable) ?? '[^/]+';
            $candidates = ['fr', self::UUID_SAMPLE, 'monetization', 'app.default_locale', '1', 'x'];
            $chosen = null;
            foreach ($candidates as $candidate) {
                if (1 === preg_match('#^(?:'.$requirement.')$#D', $candidate)) {
                    $chosen = $candidate;
                    break;
                }
            }
            self::assertNotNull($chosen, \sprintf('Aucun exemple pour {%s} de la route %s.', $variable, $name));
            $params[$variable] = $chosen;
        }

        return static::getContainer()->get(RouterInterface::class)->generate($name, $params);
    }

    /**
     * L3-o : page rendue sans style en ligne, gestionnaire on*=, javascript: ni script sans nonce.
     */
    protected function assertNoInlineCode(string $html, string $context): void
    {
        self::assertSame(0, preg_match('/<[a-z][^>]*\sstyle\s*=/i', $html), $context.' : attribut style');
        self::assertSame(0, preg_match('/<style\b(?![^>]*nonce=)/i', $html), $context.' : <style> sans nonce');
        self::assertSame(0, preg_match('/<[a-z][^>]*\son[a-z]+\s*=/i', $html), $context.' : gestionnaire on*=');
        self::assertSame(0, preg_match('/javascript\s*:/i', $html), $context.' : javascript:');
        self::assertSame(0, preg_match('/<script\b(?![^>]*nonce=)(?![^>]*\ssrc=)[^>]*>/i', $html), $context.' : <script> en ligne sans nonce');
    }

    /**
     * @return list<string>
     */
    protected static function platformRoles(): array
    {
        return RoleCatalog::PLATFORM_ROLES;
    }
}
