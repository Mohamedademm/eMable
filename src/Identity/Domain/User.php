<?php

declare(strict_types=1);

namespace App\Identity\Domain;

use App\Identity\Domain\Exception\IdentityError;
use App\Identity\Infrastructure\Doctrine\Repository\UserRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Scheb\TwoFactorBundle\Model\BackupCodeInterface;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfiguration;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfigurationInterface;
use Scheb\TwoFactorBundle\Model\Totp\TwoFactorInterface;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Compte utilisateur. E-mail stocke normalise (minuscules) => unicite insensible a la casse.
 * Rôles plateforme uniquement (les rôles d'agence sont sur Membership).
 */
#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: 'app_user')]
#[ORM\UniqueConstraint(name: 'uniq_app_user_email', columns: ['email'])]
class User implements UserInterface, PasswordAuthenticatedUserInterface, TwoFactorInterface, BackupCodeInterface, EquatableInterface
{
    public const SUPPORTED_LOCALES = ['fr', 'ar', 'en'];
    public const BACKUP_CODE_COUNT = 10;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(length: EmailAddress::MAX_LENGTH)]
    private string $email;

    #[ORM\Column(length: EmailAddress::MAX_LENGTH, nullable: true)]
    private ?string $pendingEmail = null;

    /** Hache (jamais le mot de passe en clair) ; null = compte sans connexion par mot de passe (ferme). */
    #[ORM\Column(nullable: true)]
    private ?string $password = null;

    /** @var list<string> rôles plateforme (ROLE_USER implicite) */
    #[ORM\Column(type: Types::JSON)]
    private array $roles = [];

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $verifiedAt = null;

    #[ORM\Column(length: 5, options: ['default' => 'fr'])]
    private string $locale = 'fr';

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $displayName = null;

    #[ORM\Column(options: ['default' => true])]
    private bool $emailNotifications = true;

    /** Secret TOTP CHIFFRE (L3-l, format "v1:<cle>:<base64>") : jamais en clair, ni dans l'entite ni en base. */
    #[ORM\Column(length: 512, nullable: true)]
    private ?string $totpSecret = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $totpEnabledAt = null;

    /** @var list<string> empreintes SHA-256 des codes de secours (jamais les codes) */
    #[ORM\Column(type: Types::JSON)]
    private array $backupCodeHashes = [];

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $closedAt = null;

    /** Suspension par la plateforme (L3-g) : null = compte actif. Le motif vit dans l'audit, jamais ici. */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $suspendedAt = null;

    /**
     * Revocation des sessions (L3-g) : compteur incremente par la plateforme ; une session ouverte avec une autre valeur
     * est refusee a la requete suivante (voir isEqualTo()). Un compteur plutot qu'un horodatage : deux revocations dans
     * la meme seconde restent distinctes.
     */
    #[ORM\Column(options: ['default' => 0])]
    private int $sessionVersion = 0;

    public function __construct(string $email, \DateTimeImmutable $createdAt)
    {
        $this->id = Uuid::v7();
        $this->email = EmailAddress::normalize($email);
        $this->createdAt = $createdAt;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    /**
     * @return non-empty-string
     */
    public function getUserIdentifier(): string
    {
        // Invariant garanti par EmailAddress::normalize() ; une ligne alteree en base est refusee.
        if ('' === $this->email) {
            throw new \LogicException('User without identifier.');
        }

        return $this->email;
    }

    /**
     * @return list<string>
     */
    public function getRoles(): array
    {
        return array_values(array_unique([...$this->roles, RoleCatalog::ROLE_USER]));
    }

    /**
     * @return list<string> rôles plateforme stockes (sans ROLE_USER)
     */
    public function getPlatformRoles(): array
    {
        return $this->roles;
    }

    public function grantPlatformRole(string $role): void
    {
        if (!RoleCatalog::isPlatformRole($role)) {
            throw IdentityError::unknownPlatformRole($role);
        }
        if (!\in_array($role, $this->roles, true)) {
            $this->roles[] = $role;
        }
    }

    public function revokePlatformRole(string $role): void
    {
        $this->roles = array_values(array_filter($this->roles, static fn (string $r): bool => $r !== $role));
    }

    public function requiresMfa(): bool
    {
        return RoleCatalog::requiresMfa($this->getRoles());
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    /**
     * @param string $hashedPassword empreinte produite par UserPasswordHasher (jamais le clair)
     */
    public function setPassword(string $hashedPassword): void
    {
        $this->assertOpen();
        $this->password = $hashedPassword;
    }

    public function isVerified(): bool
    {
        return null !== $this->verifiedAt;
    }

    public function getVerifiedAt(): ?\DateTimeImmutable
    {
        return $this->verifiedAt;
    }

    public function markVerified(\DateTimeImmutable $at): void
    {
        $this->verifiedAt ??= $at;
    }

    public function getPendingEmail(): ?string
    {
        return $this->pendingEmail;
    }

    /**
     * Changement d'e-mail : la nouvelle adresse n'est active qu'apres re-verification.
     */
    public function requestEmailChange(string $newEmail): void
    {
        $this->assertOpen();
        $this->pendingEmail = EmailAddress::normalize($newEmail);
    }

    public function confirmEmailChange(\DateTimeImmutable $at): void
    {
        $this->assertOpen();
        if (null === $this->pendingEmail || '' === $this->pendingEmail) {
            return;
        }
        $this->email = $this->pendingEmail;
        $this->pendingEmail = null;
        $this->verifiedAt = $at;
    }

    public function cancelEmailChange(): void
    {
        $this->pendingEmail = null;
    }

    public function getLocale(): string
    {
        return $this->locale;
    }

    public function changeLocale(string $locale): void
    {
        if (!\in_array($locale, self::SUPPORTED_LOCALES, true)) {
            throw IdentityError::unsupportedLocale($locale);
        }
        $this->locale = $locale;
    }

    public function getDisplayName(): ?string
    {
        return $this->displayName;
    }

    public function rename(?string $displayName): void
    {
        $displayName = null !== $displayName ? trim($displayName) : null;
        $this->displayName = '' === $displayName || null === $displayName ? null : mb_substr($displayName, 0, 120);
    }

    public function wantsEmailNotifications(): bool
    {
        return $this->emailNotifications;
    }

    public function setEmailNotifications(bool $enabled): void
    {
        $this->emailNotifications = $enabled;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    // --- MFA (TOTP + codes de secours) ---------------------------------------------

    /**
     * Debut d'enrolement : le secret est stocke mais le MFA n'est actif qu'apres confirmTotp().
     * $encryptedSecret est le secret DEJA chiffre (TotpSecretCipher::encrypt, L3-l) : l'entite ne voit jamais le clair.
     */
    public function startTotpEnrollment(string $encryptedSecret): void
    {
        $this->assertOpen();
        $this->totpSecret = $encryptedSecret;
        $this->totpEnabledAt = null;
    }

    public function confirmTotp(\DateTimeImmutable $at): void
    {
        if (null === $this->totpSecret) {
            throw IdentityError::totpNotEnrolled();
        }
        $this->totpEnabledAt = $at;
    }

    public function disableTotp(): void
    {
        $this->totpSecret = null;
        $this->totpEnabledAt = null;
        $this->backupCodeHashes = [];
    }

    public function hasPendingTotpEnrollment(): bool
    {
        return null !== $this->totpSecret && null === $this->totpEnabledAt;
    }

    public function isTotpAuthenticationEnabled(): bool
    {
        return null !== $this->totpSecret && null !== $this->totpEnabledAt;
    }

    public function getTotpAuthenticationUsername(): string
    {
        return $this->email;
    }

    /** Le secret de cette configuration est CHIFFRE : seul EncryptedTotpAuthenticator (et le controleur MFA) le dechiffre. */
    public function getTotpAuthenticationConfiguration(): ?TotpConfigurationInterface
    {
        if (null === $this->totpSecret) {
            return null;
        }

        return new TotpConfiguration($this->totpSecret, TotpConfiguration::ALGORITHM_SHA1, 30, 6);
    }

    /**
     * Genere de nouveaux codes de secours (64 bits d'entropie chacun), remplace les anciens
     * et renvoie les codes EN CLAIR une seule fois (a afficher puis oublier).
     *
     * @return list<string> format "xxxx-xxxx-xxxx-xxxx"
     */
    public function regenerateBackupCodes(): array
    {
        $this->assertOpen();
        $codes = [];
        $hashes = [];
        for ($i = 0; $i < self::BACKUP_CODE_COUNT; ++$i) {
            $raw = bin2hex(random_bytes(8));
            $codes[] = implode('-', str_split($raw, 4));
            $hashes[] = self::hashBackupCode($raw);
        }
        $this->backupCodeHashes = $hashes;

        return $codes;
    }

    public function countBackupCodes(): int
    {
        return \count($this->backupCodeHashes);
    }

    public function isBackupCode(string $code): bool
    {
        $candidate = self::hashBackupCode($code);
        $found = false;
        foreach ($this->backupCodeHashes as $hash) {
            // pas de sortie anticipee : temps constant vis-a-vis de la position du code
            $found = hash_equals($hash, $candidate) || $found;
        }

        return $found;
    }

    public function invalidateBackupCode(string $code): void
    {
        $candidate = self::hashBackupCode($code);
        $this->backupCodeHashes = array_values(array_filter(
            $this->backupCodeHashes,
            static fn (string $hash): bool => !hash_equals($hash, $candidate),
        ));
    }

    // --- Fermeture de compte ---------------------------------------------------------

    public function isClosed(): bool
    {
        return null !== $this->closedAt;
    }

    public function getClosedAt(): ?\DateTimeImmutable
    {
        return $this->closedAt;
    }

    /**
     * Fermeture : anonymisation irreversible des donnees personnelles. L'identifiant (UUID)
     * est conserve pour les references (audit). Adresse en .invalid (RFC 2606) : non routable.
     */
    public function closeAndAnonymize(\DateTimeImmutable $at): void
    {
        if ($this->isClosed()) {
            return;
        }
        $this->email = 'deleted-'.$this->id->toRfc4122().'@anonymized.invalid';
        $this->pendingEmail = null;
        $this->password = null;
        $this->roles = [];
        $this->displayName = null;
        $this->emailNotifications = false;
        $this->disableTotp();
        $this->closedAt = $at;
    }

    // --- Suspension et revocation des sessions (L3-g) -----------------------------------

    public function isSuspended(): bool
    {
        return null !== $this->suspendedAt;
    }

    public function getSuspendedAt(): ?\DateTimeImmutable
    {
        return $this->suspendedAt;
    }

    /**
     * Suspend le compte : connexion refusee (UserChecker) et sessions existantes revoquees.
     */
    public function suspend(\DateTimeImmutable $at): void
    {
        $this->assertOpen();
        $this->suspendedAt ??= $at;
        $this->revokeSessions();
    }

    /**
     * Reactive le compte. Les sessions ouvertes AVANT la suspension restent revoquees (le compteur ne revient pas en arriere).
     */
    public function reinstate(): void
    {
        $this->suspendedAt = null;
    }

    public function revokeSessions(): void
    {
        ++$this->sessionVersion;
    }

    public function getSessionVersion(): int
    {
        return $this->sessionVersion;
    }

    /**
     * Compare l'utilisateur de la SESSION ($this, tel que serialise) a celui recharge depuis la base. Remplace la
     * comparaison par defaut de Symfony (mot de passe, roles, identifiant) en y AJOUTANT : compte suspendu ou ferme,
     * compteur de revocation different. Evalue a chaque requete authentifiee par la session (L3-g).
     */
    public function isEqualTo(UserInterface $user): bool
    {
        if (!$user instanceof self || $user->isSuspended() || $user->isClosed()) {
            return false;
        }
        if ($this->sessionVersion !== $user->sessionVersion || $this->getUserIdentifier() !== $user->getUserIdentifier()) {
            return false;
        }

        // Meme regle que Symfony : la session ne porte que l'empreinte CRC32C du hache (voir __serialize()).
        $stored = $this->password;
        if (null !== $stored && $stored !== $user->password && (8 !== \strlen($stored) || hash('crc32c', (string) $user->password) !== $stored)) {
            return false;
        }

        $mine = $this->getRoles();
        $theirs = $user->getRoles();
        sort($mine);
        sort($theirs);

        return $mine === $theirs;
    }

    /**
     * Symfony >= 7.3 : la session ne contient qu'une empreinte CRC32C du hache
     * (suffisante pour detecter un changement de mot de passe), jamais le hache lui-meme.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        $data = (array) $this;
        $data["\0".self::class."\0password"] = hash('crc32c', (string) $this->password);

        return $data;
    }

    /**
     * Requis par UserInterface jusqu'a Symfony 8 ; l'effacement passe par __serialize().
     */
    #[\Deprecated]
    public function eraseCredentials(): void
    {
    }

    private function assertOpen(): void
    {
        if ($this->isClosed()) {
            throw IdentityError::accountClosed();
        }
    }

    private static function hashBackupCode(string $code): string
    {
        return hash('sha256', strtolower(str_replace(['-', ' '], '', trim($code))));
    }
}
