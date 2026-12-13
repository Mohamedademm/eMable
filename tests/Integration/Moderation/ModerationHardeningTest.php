<?php

declare(strict_types=1);

namespace App\Tests\Integration\Moderation;

use App\Identity\Domain\Membership;
use App\Identity\Domain\User;
use App\Property\Application\ListingModerationService;
use App\Property\Domain\Exception\PropertyError;
use App\Property\Domain\Listing;
use App\Property\Domain\ListingStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Corrections de la revue du moteur de moderation (Lot 3.B / F1) : erreur metier != EntityManager ferme, decisions
 * concurrentes sur deux gestionnaires, jeton de version obligatoire, detection de liens robuste, destinataires.
 */
final class ModerationHardeningTest extends ModerationDatabaseTestCase
{
    public function testABusinessRefusalLeavesTheEntityManagerOpenAndASecondDecisionPasses(): void
    {
        $alreadyPublished = $this->listingIn(ListingStatus::Published, $this->bob);
        $waiting = $this->inModerationListing($this->alice);
        $publishedBefore = $this->countHistory($alreadyPublished, 'publish');

        // Refus METIER (etat de depart interdit) : exception ordinaire, rien d'ecrit, l'EntityManager reste utilisable.
        try {
            $this->moderation()->publish($alreadyPublished, $this->moderator, $alreadyPublished->getVersion());
            self::fail('Publishing an already published listing must be refused.');
        } catch (PropertyError $e) {
            self::assertSame('property.listing.transition_forbidden', $e->getErrorCode());
        }
        self::assertTrue($this->em->isOpen(), 'a business refusal must not close the EntityManager');
        self::assertSame($publishedBefore, $this->countHistory($alreadyPublished, 'publish'), 'nothing written');

        // Une 2e decision, sur une autre annonce, passe ensuite sans erreur.
        $this->moderation()->reject($waiting, $this->moderator, 'Photos non conformes.', $waiting->getVersion());

        self::assertSame('rejected', $this->dbStatus($waiting));
        self::assertCount(1, $this->notificationsOf($this->alice));
        self::assertSame(1, $this->countAudit('property.listing.reject', $waiting));
    }

    public function testConcurrentDecisionsOnTwoEntityManagersLetOnlyOneWin(): void
    {
        $listing = $this->inModerationListing($this->alice);
        $id = $listing->getId();

        // Second "processus" : autre gestionnaire d'entites qui charge l'annonce AVANT la decision du premier.
        $em2 = $this->secondEntityManager();
        $stale = $em2->find(Listing::class, $id);
        $moderatorB = $em2->find(User::class, $this->moderatorB->getId());
        self::assertInstanceOf(Listing::class, $stale);
        self::assertInstanceOf(User::class, $moderatorB);
        self::assertSame(ListingStatus::InModeration, $stale->getStatus());
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $moderationB = $this->moderationOn($em2, $this->productionListeners($bus));

        // Le premier moderateur publie (version courante) : la version en base change.
        $this->moderation()->publish($listing, $this->moderator, $listing->getVersion());

        // Le second decide sur SA copie perimee (version et etat identiques a ce qu'il a affiche) : il perd la course.
        try {
            $moderationB->reject($stale, $moderatorB, 'Motif suffisamment long.', $stale->getVersion());
            self::fail('The second decision must lose the race.');
        } catch (PropertyError $e) {
            self::assertSame('property.listing.concurrent_modification', $e->getErrorCode());
        }

        self::assertSame('published', $this->dbStatus($listing));
        self::assertSame(1, $this->countHistory($listing, 'publish'));
        self::assertSame(0, $this->countHistory($listing, 'reject'), 'the losing decision writes no history');
        self::assertSame(1, $this->countAudit('property.listing.publish', $listing));
        self::assertSame(0, $this->countAudit('property.listing.reject', $listing), 'the losing decision writes no audit line');
        $notifications = $this->notificationsOf($this->alice);
        self::assertCount(1, $notifications, 'only the winning decision notifies');
        self::assertSame('listing.published', $notifications[0]->getType());
        self::assertCount(1, $this->queuedDecisionEmails(), 'only the winning decision queues an e-mail');
    }

    public function testEveryModeratorActionRequiresANonNullableVersionToken(): void
    {
        foreach (['takeOver', 'publish', 'requestCorrection', 'reject', 'suspend', 'reactivate'] as $method) {
            $parameters = (new \ReflectionMethod(ListingModerationService::class, $method))->getParameters();
            $version = end($parameters);
            self::assertInstanceOf(\ReflectionParameter::class, $version);
            self::assertSame('expectedVersion', $version->getName(), $method);
            self::assertFalse($version->allowsNull(), $method.': the version token must not be nullable');
            self::assertFalse($version->isOptional(), $method.': the version token must not have a default');
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function decisionsOnAStaleVersion(): iterable
    {
        yield 'publish' => ['publish'];
        yield 'reject' => ['reject'];
        yield 'correction' => ['request_correction'];
        yield 'suspend' => ['suspend'];
        yield 'reactivate' => ['reactivate'];
        yield 'take over' => ['take_over'];
    }

    #[DataProvider('decisionsOnAStaleVersion')]
    public function testEveryActionOnAStaleVersionIsRefusedAndWritesNothing(string $action): void
    {
        $listing = match ($action) {
            'suspend' => $this->listingIn(ListingStatus::Published, $this->alice),
            'reactivate' => $this->listingIn(ListingStatus::Suspended, $this->alice),
            'take_over' => $this->submittedListing($this->alice),
            default => $this->inModerationListing($this->alice),
        };
        $stale = $listing->getVersion() - 1;
        $status = $this->dbStatus($listing);
        $reason = 'Motif suffisamment long.';
        $moderation = $this->moderation();

        try {
            match ($action) {
                'publish' => $moderation->publish($listing, $this->moderator, $stale),
                'reject' => $moderation->reject($listing, $this->moderator, $reason, $stale),
                'request_correction' => $moderation->requestCorrection($listing, $this->moderator, $reason, $stale),
                'suspend' => $moderation->suspend($listing, $this->moderator, $reason, $stale),
                'reactivate' => $moderation->reactivate($listing, $this->moderator, $stale),
                'take_over' => $moderation->takeOver($listing, $this->moderator, $stale),
                default => throw new \LogicException('Unknown action '.$action),
            };
            self::fail('A stale version must be refused for '.$action);
        } catch (PropertyError $e) {
            self::assertSame('property.listing.concurrent_modification', $e->getErrorCode());
        }

        self::assertSame($status, $this->dbStatus($listing));
        self::assertSame([], $this->notificationsOf($this->alice));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function disguisedLinks(): iterable
    {
        yield 'generic tld without path' => ['Contactez evil.shop pour la suite du dossier'];
        yield 'telegram shortener' => ['Ecrivez sur t.me/abc pour la suite du dossier'];
        yield 'generic tld with path' => ['Voyez evil.app/x pour la suite du dossier'];
        yield 'zero width space inside' => ["Contactez evil\u{200B}.shop pour la suite du dossier"];
        yield 'soft hyphen inside' => ["Contactez ev\u{00AD}il.shop pour la suite du dossier"];
        yield 'full width dot and letters' => ['Contactez ｅｖｉｌ．shop pour la suite du dossier'];
        yield 'ideographic full stop' => ['Contactez evil。shop pour la suite du dossier'];
        yield 'subdomain' => ['Contactez promo.evil.online pour la suite du dossier'];
        yield 'url shortener without path' => ['Contactez bit.ly pour la suite du dossier'];
        yield 'scheme only' => ['Contactez https://evil pour la suite du dossier'];
    }

    #[DataProvider('disguisedLinks')]
    public function testDisguisedLinksAreRefusedInAReason(string $reason): void
    {
        $listing = $this->inModerationListing($this->alice);

        try {
            $this->moderation()->reject($listing, $this->moderator, $reason, $listing->getVersion());
            self::fail('A link must be refused: '.$reason);
        } catch (PropertyError $e) {
            self::assertSame('property.moderation.reason_links', $e->getErrorCode());
        }
        self::assertSame('in_moderation', $this->dbStatus($listing));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function plainSentences(): iterable
    {
        yield 'amount with thousands separator' => ['Le prix indique est de 250.000 TND, precisez-le.'];
        yield 'sentence end without space' => ['Photos floues.Merci de les remplacer.'];
        yield 'abbreviation' => ['Ajoutez la surface (env. 120 m2) et le nombre de pieces.'];
        yield 'arabic' => ['يرجى إضافة صور أوضح للعقار وتحديد المساحة بدقة.'];
    }

    #[DataProvider('plainSentences')]
    public function testPlainSentencesAreNotMistakenForLinks(string $reason): void
    {
        $listing = $this->inModerationListing($this->alice);

        $this->moderation()->reject($listing, $this->moderator, $reason, $listing->getVersion());

        self::assertSame('rejected', $this->dbStatus($listing));
    }

    public function testAFormerAgencyMemberIsNotNotifiedButTheMembersWhoCanEditAre(): void
    {
        // Le bien a ete cree par le manager, qui a ensuite QUITTE l'agence : le Voter ne lui donne plus aucun droit.
        $listing = $this->bring($this->createDraft($this->aManager, $this->createProperty($this->aManager, $this->agencyA)), ListingStatus::InModeration, $this->aManager);
        $membership = $this->em->getRepository(Membership::class)->findOneBy(['user' => $this->aManager, 'organization' => $this->agencyA]);
        self::assertInstanceOf(Membership::class, $membership);
        $this->em->remove($membership);
        $this->em->flush();

        $this->moderation()->reject($listing, $this->moderator, 'Photos non conformes.', $listing->getVersion());

        self::assertSame([], $this->notificationsOf($this->aManager), 'the former member is not notified');
        self::assertCount(1, $this->notificationsOf($this->aAgent));
        self::assertCount(1, $this->notificationsOf($this->aOwner));
        self::assertSame([], $this->notificationsOf($this->aAssistant), 'an assistant cannot edit the listing');
        self::assertSame([], $this->notificationsOf($this->bManager), 'another agency is never notified');
        self::assertSame([], $this->notificationsOf($this->alice));
        self::assertCount(2, $this->queuedDecisionEmails(), 'one e-mail per recipient');
        $recipients = array_map(static fn ($n): string => $n->getUser()->getEmail(), array_merge($this->notificationsOf($this->aAgent), $this->notificationsOf($this->aOwner)));
        sort($recipients);
        self::assertSame(['a-agent@example.test', 'a-owner@example.test'], $recipients);
    }

    public function testTheNominalOwnerStillInTheAgencyIsTheOnlyRecipient(): void
    {
        $listing = $this->bring($this->createDraft($this->aManager, $this->createProperty($this->aManager, $this->agencyA)), ListingStatus::InModeration, $this->aManager);

        $this->moderation()->requestCorrection($listing, $this->moderator, 'Precisez la surface exacte.', $listing->getVersion());

        self::assertCount(1, $this->notificationsOf($this->aManager));
        self::assertSame([], $this->notificationsOf($this->aAgent), 'colleagues are not notified while the author still has access');
        self::assertSame([], $this->notificationsOf($this->aOwner));
        self::assertCount(1, $this->queuedDecisionEmails());
    }

    public function testAClosedOwnerOfAPrivateListingNotifiesNobodyAndTheDecisionStillPasses(): void
    {
        $listing = $this->inModerationListing($this->alice);
        $this->alice->closeAndAnonymize($this->now);
        $this->em->flush();

        $this->moderation()->reject($listing, $this->moderator, 'Photos non conformes.', $listing->getVersion());

        self::assertSame('rejected', $this->dbStatus($listing));
        self::assertSame([], $this->notificationsOf($this->alice));
        self::assertSame([], $this->queuedDecisionEmails());
    }
}
