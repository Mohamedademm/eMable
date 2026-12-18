<?php

declare(strict_types=1);

namespace App\Admin\Dashboard\Application;

use App\Property\Domain\ListingStatus;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Indicateurs du tableau de bord (L3-c) : REQUETES AGREGEES en lecture seule, aucune colonne redondante, cache court
 * (60 s, invalide par KpiCacheInvalidator quand une annonce change d'etat ou qu'un compte change).
 *
 * Definitions (affichees telles quelles a l'ecran) :
 *  - annonce ACTIVE : publiee et non expiree (une annonce reservee est visible mais non disponible : exclue) ;
 *  - DEUX delais distincts, jamais confondus (meme definition du delai : date de la decision moins date de la derniere
 *    soumission ou resoumission qui la precede, lues dans listing_status_history ; mediane et 90e centile a interpolation
 *    lineaire sur les decisions des 30 derniers jours ; null, et non 0, s'il n'y en a aucune) :
 *      * `publication*` = decisions de PUBLICATION seules : c'est l'indicateur du cahier §2.2 (delai de moderation avant mise
 *        en ligne) ;
 *      * `moderation*` = TOUTES les decisions (publication, correction demandee, rejet), un indicateur de charge complementaire ;
 *  - FICHE ESSENTIELLE (`essentialsPercent`) = part des annonces actives qui ont au moins une photo, un moyen de contact
 *    (telephone ou e-mail) et un quartier ; null s'il n'y a aucune annonce active. Ce N'EST PAS la regle de
 *    ListingCompleteness (titre, description, surface, liens externes... : controles PHP faits a la soumission, non
 *    reproductibles en SQL) : l'ecran ne l'appelle donc pas « completude » ;
 *  - utilisateurs ACTIFS (30 j) = comptes distincts ayant ouvert une session dans les 30 derniers jours (journal d'audit) ;
 *  - comptes EN ATTENTE = comptes non fermes dont l'adresse n'est pas verifiee.
 * Les indicateurs du cahier §2.2 qui dependent des Lots 5+ (prospects qualifies, conversion visite/transaction) valent
 * null et sont listes dans `unavailable` : l'ecran les marque « non disponible », jamais 0.
 */
#[\Symfony\Component\DependencyInjection\Attribute\Autoconfigure(public: true)]
class DashboardKpis
{
    public const CACHE_KEY = 'admin.dashboard.kpis';
    public const TTL_SECONDS = 60;
    public const WINDOW_DAYS = 30;

    /** Indicateurs du cahier §2.2 non calculables avant les Lots 5+ (CRM : prospects, visites, transactions). */
    public const UNAVAILABLE = ['qualified_leads', 'visit_conversion', 'transaction_conversion'];

    public function __construct(
        private readonly Connection $connection,
        private readonly CacheInterface $cache,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function get(): array
    {
        return $this->cache->get(self::CACHE_KEY, function (ItemInterface $item): array {
            $item->expiresAfter(self::TTL_SECONDS);

            return $this->compute();
        });
    }

    public function invalidate(): void
    {
        $this->cache->delete(self::CACHE_KEY);
    }

    /**
     * @return array<string, mixed>
     */
    public function compute(): array
    {
        $now = $this->clock->now();
        $since = $now->modify('-'.self::WINDOW_DAYS.' days');
        $c = $this->connection;
        $nowSql = $now->format('Y-m-d H:i:s');

        $byStatus = array_fill_keys(array_map(static fn (ListingStatus $s): string => $s->value, ListingStatus::cases()), 0);
        foreach ($c->fetchAllAssociative('SELECT status, COUNT(*) AS n FROM listing GROUP BY status') as $row) {
            $byStatus[(string) $row['status']] = (int) $row['n'];
        }

        $active = $c->fetchAssociative(
            'SELECT COUNT(*) AS total, '
            .'COUNT(*) FILTER (WHERE EXISTS (SELECT 1 FROM listing_media m WHERE m.listing_id = l.id) '
            ."AND (COALESCE(l.contact_phone, '') <> '' OR COALESCE(l.contact_email, '') <> '') AND p.district_id IS NOT NULL) AS complete "
            ."FROM listing l JOIN property p ON p.id = l.property_id WHERE l.status = 'published' AND (l.expires_at IS NULL OR l.expires_at > :now)",
            ['now' => $nowSql],
        );
        \assert(\is_array($active));
        $activeCount = (int) $active['total'];

        $moderation = $c->fetchAssociative(
            'WITH decisions AS ('
            .'SELECT d.transition, d.occurred_at AS decided_at, (SELECT MAX(s.occurred_at) FROM listing_status_history s '
            ."WHERE s.listing_id = d.listing_id AND s.transition IN ('submit', 'resubmit', 'renew') AND s.occurred_at <= d.occurred_at) AS submitted_at "
            ."FROM listing_status_history d WHERE d.transition IN ('publish', 'request_correction', 'reject') AND d.occurred_at >= :since"
            .'), delays AS (SELECT transition, EXTRACT(EPOCH FROM (decided_at - submitted_at)) AS seconds FROM decisions WHERE submitted_at IS NOT NULL) '
            .'SELECT COUNT(*) AS n, '
            .'percentile_cont(0.5) WITHIN GROUP (ORDER BY seconds) AS median, '
            .'percentile_cont(0.9) WITHIN GROUP (ORDER BY seconds) AS p90, '
            ."COUNT(*) FILTER (WHERE transition = 'publish') AS publish_n, "
            ."percentile_cont(0.5) WITHIN GROUP (ORDER BY seconds) FILTER (WHERE transition = 'publish') AS publish_median, "
            ."percentile_cont(0.9) WITHIN GROUP (ORDER BY seconds) FILTER (WHERE transition = 'publish') AS publish_p90 "
            .'FROM delays',
            ['since' => $since->format('Y-m-d H:i:s')],
        );
        \assert(\is_array($moderation));
        $decisions = (int) $moderation['n'];
        $publications = (int) $moderation['publish_n'];

        $accounts = $c->fetchAssociative(
            'SELECT COUNT(*) FILTER (WHERE closed_at IS NULL AND suspended_at IS NULL AND verified_at IS NOT NULL) AS active, '
            .'COUNT(*) FILTER (WHERE closed_at IS NULL AND verified_at IS NULL) AS pending, '
            .'COUNT(*) FILTER (WHERE closed_at IS NULL AND suspended_at IS NOT NULL) AS suspended FROM app_user',
        );
        \assert(\is_array($accounts));

        $activeUsers = (int) $c->fetchOne(
            "SELECT COUNT(DISTINCT actor_id) FROM audit_log WHERE action = 'identity.login.succeeded' AND actor_id IS NOT NULL AND occurred_at >= :since",
            ['since' => $since->format('Y-m-d H:i:sP')],
        );

        return [
            'generatedAt' => $now->format(\DATE_ATOM),
            'windowDays' => self::WINDOW_DAYS,
            'activeListings' => $activeCount,
            'listingsByStatus' => $byStatus,
            'moderationDecisions' => $decisions,
            'moderationMedianSeconds' => 0 === $decisions || null === $moderation['median'] ? null : (float) $moderation['median'],
            'moderationP90Seconds' => 0 === $decisions || null === $moderation['p90'] ? null : (float) $moderation['p90'],
            'publicationDecisions' => $publications,
            'publicationMedianSeconds' => 0 === $publications || null === $moderation['publish_median'] ? null : (float) $moderation['publish_median'],
            'publicationP90Seconds' => 0 === $publications || null === $moderation['publish_p90'] ? null : (float) $moderation['publish_p90'],
            'essentialsPercent' => 0 === $activeCount ? null : round(100 * (int) $active['complete'] / $activeCount, 1),
            'activeAccounts' => (int) $accounts['active'],
            'pendingAccounts' => (int) $accounts['pending'],
            'suspendedAccounts' => (int) $accounts['suspended'],
            'activeUsers30d' => $activeUsers,
            'unavailable' => self::UNAVAILABLE,
        ];
    }
}
