<?php

declare(strict_types=1);

namespace App\Tests\Unit\Translation\Support;

use App\Admin\Dashboard\Application\DashboardKpis;
use App\Admin\Flags\Application\FeatureFlagCatalog;
use App\Admin\Flags\Domain\FlagScope;
use App\Admin\Moderation\Ui\ModerationAction;
use App\Admin\Referentials\Application\ImportReportWriter;
use App\Admin\Referentials\Application\ReferenceDataAdminKind;
use App\Admin\Referentials\Domain\ImportStatus;
use App\Admin\Settings\Application\SettingCatalog;
use App\Admin\Users\Application\UserFilter;
use App\Identity\Domain\Permission;
use App\Identity\Infrastructure\Security\UserChecker;
use App\Property\Application\ListingModerationService;
use App\Property\Domain\Event\ListingDecision;
use App\Property\Domain\ListingStatus;
use App\Property\Domain\Operation;
use App\Property\Domain\PropertyCategory;

/**
 * Inventaire des cles de traduction CITEES par les gabarits du back-office (admin, notifications, e-mail de decision) et par
 * le code des taches 3.0 a 3.C2 (erreurs metier, messages flash, navigation, e-mails).
 *
 * Trois sources :
 *  1. gabarits Twig : tout litteral d'une balise {{ }} / {% %} dont le premier segment est une racine du domaine "messages" ;
 *  2. code PHP : litteraux de src/Admin et src/Notification (via les jetons PHP : commentaires exclus), puis, dans tout src/,
 *     les codes passes a addFlash(), a un constructeur *Error / *Failure et a ->trans() ;
 *  3. prefixes dynamiques ('admin.moderation.flash.'.$action->value, ('admin.flags.key.' ~ row.key)) : developpes a partir
 *     des enumerations et constantes du code (une valeur ajoutee a l'enum sans traduction fait donc echouer le controle).
 *     Un prefixe dynamique inconnu est refuse : ajoutez-le a self::expand().
 */
final class CitedKeys
{
    /** @var list<string> */
    public const TEMPLATE_DIRS = ['templates/admin', 'templates/notification', 'templates/email/moderation'];

    /** @var list<string> */
    private const SOURCE_DIRS = ['src/Admin', 'src/Notification'];

    private const KEY = '/^[a-z][a-z0-9_]*(?:\.[a-z0-9_]+)+$/';

    /** Codes d'erreur metier du profil public d'agence : le controleur les convertit en identity.validation.too_long, ils ne sont jamais affiches. */
    private const ERROR_CODES_NEVER_RENDERED = '/^identity\.profile\./';

    private const PREFIX = '/^[a-z][a-z0-9_]*(?:\.[a-z0-9_]+)*[._]$/';

    /**
     * Litteraux de src/Admin et src/Notification qui ressemblent a une cle mais n'en sont pas : actions d'audit, cles de cache,
     * sujets d'audit (les permissions sont exclues automatiquement via l'enum Permission).
     */
    private const NOT_TRANSLATION_KEYS = '/^(?:admin\.(?:referential\.|dashboard\.kpis|feature_flags\.rules|settings\.values|audit\.consulted|flag\.|import\.(?:applied|cancelled|expired|previewed)|mfa\.|setting\.|user\.)|identity\.(?:login|mfa)|audit\.(?:ip_disclosure_logged_at|admin_mfa_refused_routes))/';

    /**
     * keys : domaine => cle => origines ; unexpanded : prefixe dynamique inconnu => origines.
     *
     * @return array{keys: array<string, array<string, list<string>>>, unexpanded: array<string, list<string>>}
     */
    public static function collect(): array
    {
        $root = TranslationCatalog::projectRoot();
        $keys = ['messages' => [], 'security' => []];
        $prefixes = [];

        foreach (self::TEMPLATE_DIRS as $dir) {
            foreach (self::files("$root/$dir", 'twig') as $file) {
                $origin = self::relative($file);
                foreach (TemplateText::twigLiterals((string) file_get_contents($file)) as $literal) {
                    self::classify($literal, $origin, $keys, $prefixes);
                }
            }
        }

        // Valeurs qui ressemblent a une cle sans en etre une : permissions, cles de parametres (listing.expiry_days...).
        $permissions = array_merge(
            array_map(static fn (Permission $p): string => $p->value, Permission::cases()),
            array_map(static fn ($d): string => $d->key, (new SettingCatalog())->all()),
        );
        foreach (self::SOURCE_DIRS as $dir) {
            foreach (self::files("$root/$dir", 'php') as $file) {
                $origin = self::relative($file);
                $tokens = token_get_all((string) file_get_contents($file));
                foreach ($tokens as $index => $token) {
                    if (!\is_array($token) || \T_CONSTANT_ENCAPSED_STRING !== $token[0] || "'" !== $token[1][0]) {
                        continue;
                    }
                    $literal = stripslashes(substr($token[1], 1, -1));
                    $dynamic = '.' === self::nextSignificant($tokens, $index);
                    if (\in_array($literal, $permissions, true) || 1 === preg_match(self::NOT_TRANSLATION_KEYS, $literal)) {
                        continue;
                    }
                    if (1 === preg_match(self::PREFIX, $literal)) {
                        if ($dynamic) {
                            self::classify($literal, $origin, $keys, $prefixes);
                        }

                        continue;
                    }
                    self::classify($literal, $origin, $keys, $prefixes);
                }
            }
        }

        // Dans tout src/ : codes d'erreur et messages flash (la cle peut etre hors de src/Admin et src/Notification).
        foreach (self::files("$root/src", 'php') as $file) {
            $code = (string) file_get_contents($file);
            $origin = self::relative($file);
            $patterns = [
                "/addFlash\\(\\s*'[a-z]+'\\s*,\\s*'([a-z][a-z0-9_.]*)'/",
                "/new (?:self|static|[A-Za-z]*(?:Error|Failure))\\(\\s*'([a-z][a-z0-9_]*(?:\\.[a-z0-9_]+)+)'/",
                "/->trans\\(\\s*'([a-z][a-z0-9_.]*)'/",
            ];
            foreach ($patterns as $pattern) {
                if (preg_match_all($pattern, $code, $m)) {
                    foreach ($m[1] as $literal) {
                        // Prefixes dynamiques des lots 1 et 2 : hors perimetre (seuls src/Admin et src/Notification les developpent).
                        if (!str_ends_with($literal, '.')) {
                            self::classify($literal, $origin, $keys, $prefixes);
                        }
                    }
                }
            }
        }

        // Constantes qui portent une cle (references par leur nom : un renommage les suit).
        $keys['messages'][ListingModerationService::OWN_LISTING][] = 'ListingModerationService::OWN_LISTING';
        $keys['security'][UserChecker::ACCOUNT_SUSPENDED][] = 'UserChecker::ACCOUNT_SUSPENDED';
        $keys['security'][UserChecker::ACCOUNT_CLOSED][] = 'UserChecker::ACCOUNT_CLOSED';

        $unexpanded = [];
        foreach ($prefixes as $prefix => $origins) {
            $suffixes = self::expand($prefix);
            if (null === $suffixes) {
                $unexpanded[$prefix] = $origins;

                continue;
            }
            foreach ($suffixes as $suffix) {
                foreach ($origins as $origin) {
                    $keys['messages'][$prefix.$suffix][] = $origin.' (prefixe '.$prefix.')';
                }
            }
        }
        foreach ($keys as $domain => $list) {
            ksort($list);
            $keys[$domain] = array_map(static fn (array $origins): array => array_values(array_unique($origins)), $list);
        }
        ksort($unexpanded);

        return ['keys' => $keys, 'unexpanded' => $unexpanded];
    }

    /**
     * Suffixes des cles d'un prefixe dynamique, tires des enumerations et constantes du code ; null = prefixe inconnu.
     *
     * @return list<string>|null
     */
    public static function expand(string $prefix): ?array
    {
        $root = TranslationCatalog::projectRoot();
        $actions = array_map(static fn (ModerationAction $a): string => $a->value, ModerationAction::cases());
        $decisions = array_map(static fn (ListingDecision $d): string => $d->value, ListingDecision::cases());

        return match ($prefix) {
            'admin.moderation.action.', 'admin.moderation.confirm.', 'admin.moderation.flash.' => $actions,
            'admin.moderation.reason.label.' => array_values(array_map(
                static fn (ModerationAction $a): string => $a->value,
                array_filter(ModerationAction::cases(), static fn (ModerationAction $a): bool => $a->needsReason()),
            )),
            'admin.moderation.check.field.' => self::matches("$root/src/Property/Domain/ListingCompleteness.php", "/\\\$missing\\[\\] = '([a-z_]+)'/"),
            'listing.status.' => array_map(static fn (ListingStatus $s): string => $s->value, ListingStatus::cases()),
            'wizard.operation.' => array_map(static fn (Operation $o): string => $o->value, Operation::cases()),
            'admin.flags.key.' => FeatureFlagCatalog::KEYS,
            'admin.flags.scope.' => array_map(static fn (FlagScope $s): string => $s->value, FlagScope::cases()),
            'admin.referentials.status.' => array_map(static fn (ImportStatus $s): string => $s->value, ImportStatus::cases()),
            'admin.referentials.effect.' => ['new', 'updated', 'unchanged'],
            'admin.referentials.error.' => array_merge(
                self::matches("$root/src/Admin/Referentials/Application/DelegationCsvAnalyzer.php", "/'((?:row|file)\\.[a-z_]+)'/"),
                self::matches("$root/src/Admin/Referentials/Application/DelegationImportService.php", "/'(file\\.[a-z_]+)'/"),
                [ImportReportWriter::TRUNCATED_CODE],
            ),
            'admin.refdata.kind.', 'admin.refdata.field.code_hint_' => array_map(static fn (ReferenceDataAdminKind $k): string => $k->singular(), ReferenceDataAdminKind::cases()),
            'admin.refdata.status.' => ['all', 'active', 'inactive'],
            'admin.refdata.category.' => array_map(static fn (PropertyCategory $c): string => $c->value, PropertyCategory::cases()),
            'admin.refdata.field.name_' => ['fr', 'ar', 'en'],
            'admin.refdata.field.parent_' => ['city', 'district'],
            'admin.users.status.' => UserFilter::STATUSES,
            'admin.settings.key.' => array_map(static fn ($d): string => $d->key, (new SettingCatalog())->all()),
            'admin.dashboard.kpi.' => DashboardKpis::UNAVAILABLE,
            'admin.audit.error.' => array_merge(
                self::matches("$root/src/Admin/Audit/Ui/AuditController.php", "/\\\$errors\\[\\] = '([a-z_]+)'/"),
                self::matches("$root/src/Admin/Audit/Ui/AuditController.php", "/->date\\(\\\$request, '([a-z_]+)'/"),
            ),
            'notification.' => array_map(static fn (string $d): string => 'listing.'.$d, $decisions),
            'email.moderation.' => array_merge(
                array_map(static fn (string $d): string => $d.'.subject', $decisions),
                array_map(static fn (string $d): string => $d.'.intro', $decisions),
            ),
            default => null,
        };
    }

    /**
     * @param array<string, array<string, list<string>>> $keys
     * @param array<string, list<string>>                $prefixes
     */
    private static function classify(string $literal, string $origin, array &$keys, array &$prefixes): void
    {
        if (1 === preg_match(self::ERROR_CODES_NEVER_RENDERED, $literal)) {
            return;
        }
        $segment = strstr($literal, '.', true);
        if (false === $segment || !\in_array($segment, TranslationCatalog::roots(), true)) {
            return;
        }
        if (1 === preg_match(self::PREFIX, $literal)) {
            $prefixes[$literal][] = $origin;
        } elseif (1 === preg_match(self::KEY, $literal)) {
            $keys['messages'][$literal][] = $origin;
        }
    }

    /**
     * @param list<mixed> $tokens
     */
    private static function nextSignificant(array $tokens, int $index): ?string
    {
        for ($i = $index + 1, $n = \count($tokens); $i < $n; ++$i) {
            $token = $tokens[$i];
            if (\is_array($token) && \in_array($token[0], [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true)) {
                continue;
            }

            return \is_array($token) ? $token[1] : $token;
        }

        return null;
    }

    /**
     * @param list<string> $ignore valeurs trouvees mais qui ne sont pas des suffixes de traduction a ce prefixe
     *
     * @return list<string>
     */
    private static function matches(string $file, string $pattern, array $ignore = []): array
    {
        if (!is_file($file)) {
            throw new \RuntimeException("Source absente : $file");
        }
        preg_match_all($pattern, (string) file_get_contents($file), $m);

        return array_values(array_diff(array_unique($m[1]), $ignore));
    }

    /**
     * @return list<string>
     */
    private static function files(string $dir, string $extension): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && $extension === $file->getExtension()) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    private static function relative(string $file): string
    {
        return ltrim(str_replace([TranslationCatalog::projectRoot(), '\\'], ['', '/'], $file), '/');
    }
}
