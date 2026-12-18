<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin\Dashboard;

use App\Admin\Dashboard\Application\DashboardKpis;
use App\Admin\Dashboard\Infrastructure\KpiInvalidationState;
use App\Identity\Domain\User;
use App\Property\Domain\Listing;
use App\Property\Domain\ListingStatus;
use App\Property\Domain\ListingTransition;
use App\Property\Media\Infrastructure\Doctrine\ListingMediaRepository;
use App\Tests\Integration\Moderation\ModerationDatabaseTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * L3-c : indicateurs du tableau de bord. Chaque chiffre est compare a un DECOMPTE INDEPENDANT (objets du domaine et
 * calcul en PHP, sans reprendre la requete agregee). Base de TEST (transaction annulee) ; la base doit etre sans decision
 * de moderation avant le test (verifie).
 */
final class DashboardKpiTest extends ModerationDatabaseTestCase
{
    private DashboardKpis $kpis;

    protected function setUp(): void
    {
        parent::setUp();
        $this->kpis = self::getContainer()->get(DashboardKpis::class);
        $this->kpis->invalidate();
    }

    public function testModerationDelayMatchesIndependentComputation(): void
    {
        self::assertSame(0, $this->kpis->compute()['moderationDecisions'], 'La base de test doit etre sans decision de moderation.');
        $now = new \DateTimeImmutable();

        // (annonce, transition de decision) => delai voulu en secondes, ecrit directement dans l'historique.
        $delays = [];
        $at = function (Listing $listing, string $transition, \DateTimeImmutable $time): void {
            $this->connection->executeStatement(
                'UPDATE listing_status_history SET occurred_at = ? WHERE listing_id = ? AND transition = ?',
                [$time->format('Y-m-d H:i:s'), $listing->getId()->toRfc4122(), $transition],
            );
        };

        foreach ([[ListingStatus::Published, 'publish', 600, '-3 hours'], [ListingStatus::Published, 'publish', 1800, '-2 hours'], [ListingStatus::Rejected, 'reject', 120, '-90 minutes'],
            [ListingStatus::NeedsCorrection, 'request_correction', 300, '-1 hour'], [ListingStatus::Suspended, 'publish', 900, '-30 minutes']] as [$status, $decision, $seconds, $submittedAgo]) {
            $listing = $this->listingIn($status);
            $submitted = $now->modify($submittedAgo);
            $at($listing, 'submit', $submitted);
            $at($listing, 'start_moderation', $submitted->modify('+10 seconds'));
            $at($listing, $decision, $submitted->modify('+'.$seconds.' seconds'));
            $delays[] = $seconds;
        }

        // Correction puis resoumission : deux decisions, chacune comptee depuis SA soumission (la plus recente qui la precede).
        $resubmitted = $this->listingIn(ListingStatus::NeedsCorrection);
        $this->transitions()->apply($resubmitted, ListingTransition::Resubmit, $this->alice);
        $this->transitions()->apply($resubmitted, ListingTransition::StartModeration, null);
        $this->transitions()->apply($resubmitted, ListingTransition::Publish, $this->moderator);
        $first = $now->modify('-5 hours');
        $second = $now->modify('-4 hours');
        $at($resubmitted, 'submit', $first);
        $at($resubmitted, 'request_correction', $first->modify('+100 seconds'));
        $at($resubmitted, 'resubmit', $second);
        $at($resubmitted, 'publish', $second->modify('+50 seconds'));
        array_push($delays, 100, 50);
        // Les transitions "start_moderation" (systeme) ne sont jamais des decisions.
        $this->connection->executeStatement("UPDATE listing_status_history SET occurred_at = ? WHERE listing_id = ? AND transition = 'start_moderation'", [$first->modify('+1 second')->format('Y-m-d H:i:s'), $resubmitted->getId()->toRfc4122()]);

        // Decision HORS fenetre (40 jours) : exclue.
        $old = $this->listingIn(ListingStatus::Published);
        $oldSubmit = $now->modify('-40 days');
        $at($old, 'submit', $oldSubmit);
        $at($old, 'start_moderation', $oldSubmit->modify('+5 seconds'));
        $at($old, 'publish', $oldSubmit->modify('+99999 seconds'));

        // Decision sans soumission anterieure : ignoree (pas de delai calculable).
        $orphan = $this->listingIn(ListingStatus::Published);
        $this->connection->executeStatement("DELETE FROM listing_status_history WHERE listing_id = ? AND transition = 'submit'", [$orphan->getId()->toRfc4122()]);

        $this->kpis->invalidate();
        $result = $this->kpis->get();

        sort($delays);
        self::assertSame(\count($delays), $result['moderationDecisions']);
        self::assertEqualsWithDelta(self::percentile($delays, 0.5), $result['moderationMedianSeconds'], 0.001);
        self::assertEqualsWithDelta(self::percentile($delays, 0.9), $result['moderationP90Seconds'], 0.001);
        self::assertEqualsWithDelta(300.0, $result['moderationMedianSeconds'], 0.001, 'Valeurs : 50,100,120,300,600,900,1800.');
        self::assertEqualsWithDelta(1260.0, $result['moderationP90Seconds'], 0.001);

        // Cahier §2.2 : le delai de PUBLICATION est un indicateur distinct (decisions "publish" seules : 50, 600, 900, 1800).
        self::assertSame(4, $result['publicationDecisions']);
        self::assertEqualsWithDelta(750.0, $result['publicationMedianSeconds'], 0.001);
        self::assertEqualsWithDelta(1530.0, $result['publicationP90Seconds'], 0.001);
        self::assertNotEqualsWithDelta($result['moderationMedianSeconds'], $result['publicationMedianSeconds'], 1.0, 'Les deux delais ne sont pas confondus.');
    }

    public function testRenewedListingDelayIsMeasuredFromTheRenewalNotTheOriginalSubmission(): void
    {
        $now = new \DateTimeImmutable();
        $listing = $this->listingIn(ListingStatus::Expired);
        $this->connection->executeStatement('DELETE FROM listing_status_history WHERE listing_id = ?', [$listing->getId()->toRfc4122()]);
        $this->transitions()->apply($listing, ListingTransition::Renew, $this->alice);
        $this->transitions()->apply($listing, ListingTransition::StartModeration, null);
        $this->transitions()->apply($listing, ListingTransition::Publish, $this->moderator);
        $id = $listing->getId()->toRfc4122();
        $set = fn (string $transition, \DateTimeImmutable $time) => $this->connection->executeStatement(
            'UPDATE listing_status_history SET occurred_at = ? WHERE listing_id = ? AND transition = ?',
            [$time->format('Y-m-d H:i:s'), $id, $transition],
        );
        // Soumission d'origine tres ancienne ; le renouvellement est soumis il y a 2 h et publie 600 s plus tard.
        $this->connection->executeStatement("INSERT INTO listing_status_history (id, listing_id, from_status, to_status, transition, actor_id, occurred_at) SELECT gen_random_uuid(), listing_id, from_status, to_status, 'submit', actor_id, ? FROM listing_status_history WHERE listing_id = ? AND transition = 'renew' LIMIT 1", [$now->modify('-40 days')->format('Y-m-d H:i:s'), $id]);
        $set('renew', $now->modify('-2 hours'));
        $set('start_moderation', $now->modify('-2 hours +5 seconds'));
        $set('publish', $now->modify('-2 hours +600 seconds'));

        $this->kpis->invalidate();
        $result = $this->kpis->get();

        self::assertSame(1, $result['publicationDecisions']);
        self::assertEqualsWithDelta(600.0, $result['publicationMedianSeconds'], 0.001);
    }

    public function testActiveListingsStatusCountsAndCompletenessMatchAnIndependentCount(): void
    {
        $withDistrict = fn (User $owner) => $this->createProperty($owner, null, null, $this->district());
        $this->listingIn(ListingStatus::Published, $this->alice, $withDistrict($this->alice));
        $complete2 = $this->listingIn(ListingStatus::Published, $this->bob, $withDistrict($this->bob));
        $this->listingIn(ListingStatus::Published, $this->alice);
        $expiredByDate = $this->listingIn(ListingStatus::Published, $this->bob, $withDistrict($this->bob));
        $this->connection->executeStatement('UPDATE listing SET published_at = ?, expires_at = ? WHERE id = ?', [(new \DateTimeImmutable('-100 days'))->format('Y-m-d H:i:s'), (new \DateTimeImmutable('-1 day'))->format('Y-m-d H:i:s'), $expiredByDate->getId()->toRfc4122()]);
        $this->listingIn(ListingStatus::Reserved, $this->alice, $withDistrict($this->alice));
        $this->listingIn(ListingStatus::Rejected);
        $this->listingIn(ListingStatus::Draft);
        $this->listingIn(ListingStatus::Suspended);
        // Un contact retire : l'annonce active n'est plus « complete ».
        $this->connection->executeStatement('UPDATE listing SET contact_phone = NULL, contact_email = NULL WHERE id = ?', [$complete2->getId()->toRfc4122()]);

        $this->em->clear();
        $result = $this->kpis->compute();

        // Decompte independant : objets du domaine, calcul en PHP.
        $now = new \DateTimeImmutable();
        $media = self::getContainer()->get(ListingMediaRepository::class);
        $active = 0;
        $complete = 0;
        $byStatus = array_fill_keys(array_map(static fn (ListingStatus $s): string => $s->value, ListingStatus::cases()), 0);
        foreach ($this->em->getRepository(Listing::class)->findAll() as $listing) {
            ++$byStatus[$listing->getStatus()->value];
            if (ListingStatus::Published === $listing->getStatus() && (null === $listing->getExpiresAt() || $listing->getExpiresAt() > $now)) {
                ++$active;
                $hasContact = '' !== (string) $listing->getContactPhone() || '' !== (string) $listing->getContactEmail();
                if ($media->countFor($listing) > 0 && $hasContact && null !== $listing->getProperty()->getDistrict()) {
                    ++$complete;
                }
            }
        }

        self::assertSame(3, $active, 'Controle de la donnee : 3 annonces publiees non expirees (dont 1 sans quartier).');
        self::assertSame($active, $result['activeListings']);
        self::assertSame($byStatus, $result['listingsByStatus']);
        self::assertSame(1, $complete);
        self::assertEqualsWithDelta(round(100 * $complete / $active, 1), $result['essentialsPercent'], 0.001);
    }

    public function testAccountCountsMatchAnIndependentCount(): void
    {
        $verified = new \DateTimeImmutable();
        foreach (['kpi-active-1', 'kpi-active-2'] as $local) {
            $this->newUser($local)->markVerified($verified);
        }
        $suspended = $this->newUser('kpi-suspended');
        $suspended->markVerified($verified);
        $suspended->suspend($verified);
        $closed = $this->newUser('kpi-closed');
        $closed->markVerified($verified);
        $closed->closeAndAnonymize($verified);
        $this->em->flush();

        // Connexions : 2 comptes distincts dans les 30 jours (l'un deux deux fois), 1 hors fenetre.
        $this->login($this->alice, '-1 day');
        $this->login($this->alice, '-2 days');
        $this->login($this->moderator, '-1 hour');
        $this->login($this->bob, '-40 days');

        $this->em->clear();
        $result = $this->kpis->compute();

        $active = $pending = $suspendedCount = 0;
        foreach ($this->em->getRepository(User::class)->findAll() as $user) {
            if ($user->isClosed()) {
                continue;
            }
            if ($user->isSuspended()) {
                ++$suspendedCount;
            } elseif ($user->isVerified()) {
                ++$active;
            } else {
                ++$pending;
            }
        }

        self::assertSame($active, $result['activeAccounts']);
        self::assertSame($pending, $result['pendingAccounts']);
        self::assertSame($suspendedCount, $result['suspendedAccounts']);
        self::assertGreaterThanOrEqual(2, $active);
        self::assertSame(1, $suspendedCount);
        self::assertSame(2, $result['activeUsers30d']);
    }

    public function testUnavailableKpisAreNotShownAsZero(): void
    {
        $result = $this->kpis->compute();

        self::assertSame(['qualified_leads', 'visit_conversion', 'transaction_conversion'], $result['unavailable']);
        foreach (['qualifiedLeads', 'visitConversion', 'transactionConversion', 'qualified_leads', 'visit_conversion', 'transaction_conversion'] as $key) {
            self::assertArrayNotHasKey($key, $result, 'Un indicateur des Lots 5+ ne porte aucune valeur (surtout pas 0).');
        }
        // Sans decision ni annonce active, delais et completude sont ABSENTS (null), jamais 0.
        self::assertSame(0, $result['moderationDecisions']);
        self::assertNull($result['moderationMedianSeconds']);
        self::assertNull($result['moderationP90Seconds']);
        self::assertSame(0, $result['publicationDecisions']);
        self::assertNull($result['publicationMedianSeconds']);
        self::assertNull($result['publicationP90Seconds']);
        self::assertSame(0, $result['activeListings']);
        self::assertNull($result['essentialsPercent']);
    }

    public function testKpisAreCachedAndTheCacheIsInvalidatedWhenAListingChangesState(): void
    {
        $listing = $this->listingIn(ListingStatus::Published);
        $other = $this->listingIn(ListingStatus::Published);
        $this->kpis->invalidate();
        self::assertSame(2, $this->kpis->get()['listingsByStatus']['published']);

        // Ecriture HORS ORM (aucun evenement) : le cache de 60 s sert encore l'ancien chiffre.
        $this->connection->executeStatement("UPDATE listing SET status = 'archived' WHERE id = ?", [$other->getId()->toRfc4122()]);
        self::assertSame(2, $this->kpis->get()['listingsByStatus']['published'], 'Cache de 60 s.');
        self::assertSame(1, $this->kpis->compute()['listingsByStatus']['published'], 'Controle : la base a bien change.');

        // Transition par le service (flush ORM) : l'ecriture est notee, mais la transaction du test (enveloppe de
        // DatabaseTestCase) n'est jamais validee : le cache n'est PAS vide avant le commit (cf. KpiCachePostCommitTest, qui
        // valide reellement). On simule ici le signal de commit du middleware pour verifier le chiffre frais.
        $this->em->refresh($listing);
        $this->transitions()->apply($listing, ListingTransition::Suspend, $this->moderator, 'Motif de test');
        $state = self::getContainer()->get(KpiInvalidationState::class);
        self::assertTrue($state->isDirty(), 'Le flush de l\'annonce est note.');
        self::assertSame(2, $this->kpis->get()['listingsByStatus']['published'], 'Pas de vidage avant le commit reel.');
        $state->committed();
        $fresh = $this->kpis->get();
        self::assertSame(0, $fresh['listingsByStatus']['published']);
        self::assertSame(1, $fresh['listingsByStatus']['suspended']);
    }

    /**
     * Centile a interpolation lineaire (definition de percentile_cont), calcule ici independamment du SQL.
     *
     * @param list<int> $sorted
     */
    private static function percentile(array $sorted, float $p): float
    {
        $position = $p * (\count($sorted) - 1);
        $low = (int) floor($position);
        $high = (int) ceil($position);

        return $sorted[$low] + ($position - $low) * ($sorted[$high] - $sorted[$low]);
    }

    private function login(User $user, string $when): void
    {
        $this->connection->executeStatement(
            "INSERT INTO audit_log (id, action, occurred_at, actor_id, context) VALUES (?, 'identity.login.succeeded', ?, ?, '{}')",
            [Uuid::v7()->toRfc4122(), (new \DateTimeImmutable($when))->format('Y-m-d H:i:sP'), $user->getId()->toRfc4122()],
        );
    }
}
