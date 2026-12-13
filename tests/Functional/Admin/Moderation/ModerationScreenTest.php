<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin\Moderation;

use App\Admin\Moderation\Ui\ModerationAction;
use App\Identity\Domain\RoleCatalog;

/**
 * Ecrans de moderation (L3-a, L3-b, L3-o) : file, fiche de revue, decisions. On lit le CORPS des pages (motif, statut,
 * messages, echappement) et l'etat en base, jamais seulement le code HTTP.
 */
final class ModerationScreenTest extends ModerationWebTestCase
{
    // --- Acces --------------------------------------------------------------------------------

    public function testNonModeratorGets403(): void
    {
        $id = $this->listingOf(self::OWNER);

        // Le moderateur voit la fiche et les formulaires de decision.
        $this->loginAs($this->moderator);
        $page = $this->openReview($id);
        self::assertResponseIsSuccessful();
        $version = $this->formVersion($page, 'publish');

        // Support (entree au back-office sans droit de moderation) et utilisateur ordinaire.
        $outsiders = [
            'support' => $this->createPlatformUser('support-mod@example.test', [RoleCatalog::ROLE_SUPPORT]),
            'plain' => $this->createUser('plain-mod@example.test'),
        ];
        foreach ($outsiders as $label => $user) {
            $this->loginAs($user);
            foreach (['/fr/admin/moderation', '/fr/admin/moderation/find?reference=EM-2026-000001', $this->reviewUrl($id)] as $url) {
                $this->client->request('GET', $url);
                self::assertResponseStatusCodeSame(403, $label.' GET '.$url);
                self::assertStringNotContainsString($this->listingTitle($id), $this->body(), $label.' ne voit rien de l\'annonce');
            }
            // Meme avec un jeton CSRF VALIDE de SA session : seule la permission refuse.
            $this->client->request('GET', '/fr/admin');
            $valid = $this->csrfToken(ModerationAction::Publish->csrfTokenId($id));
            $this->client->request('POST', $this->reviewUrl($id).'/publish', ['_token' => $valid, 'version' => $version]);
            self::assertResponseStatusCodeSame(403, $label.' POST publish');
            self::assertSame('in_moderation', $this->statusOf($id), $label.' ne decide rien');
        }

        // Anonyme : redirige vers la connexion, rien n'est montre.
        $this->client->restart();
        $this->client->request('GET', $this->reviewUrl($id));
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testAModeratorWithoutASecondFactorIsRedirectedToEnrolment(): void
    {
        $id = $this->listingOf(self::OWNER);
        $this->loginAs($this->createPlatformUser('no-mfa-mod@example.test', [RoleCatalog::ROLE_MODERATOR], false));

        foreach (['/fr/admin/moderation', $this->reviewUrl($id)] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseRedirects(null, null, $url);
            self::assertStringNotContainsString($this->listingTitle($id), $this->body());
        }
        self::assertSame('in_moderation', $this->statusOf($id));
    }

    // --- CSRF ---------------------------------------------------------------------------------

    public function testDecisionRequiresCsrfToken(): void
    {
        $id = $this->listingOf(self::OWNER);
        $other = $this->listingOf(self::OTHER_OWNER);
        $this->loginAs($this->moderator);
        $page = $this->openReview($id);
        $version = $this->formVersion($page, 'publish');
        $history = $this->historyCount($id);
        $url = $this->reviewUrl($id).'/publish';

        $forged = [
            'sans jeton' => [],
            'jeton bidon' => ['_token' => 'forged'],
            'jeton d\'une autre action' => ['_token' => $this->formToken($page, 'reject')],
            'jeton d\'une autre annonce' => ['_token' => $this->csrfToken(ModerationAction::Publish->csrfTokenId($other))],
        ];
        foreach ($forged as $label => $fields) {
            $this->client->request('POST', $url, $fields + ['version' => $version]);
            self::assertResponseStatusCodeSame(403, $label);
            self::assertSame('in_moderation', $this->statusOf($id), $label.' : rien n\'est ecrit');
            self::assertSame($history, $this->historyCount($id), $label);
        }

        // Le jeton exact de la fiche passe : la decision est prise (preuve que la requete est bien formee).
        $this->client->request('POST', $url, ['_token' => $this->formToken($page, 'publish'), 'version' => $version]);
        self::assertResponseRedirects('/fr/admin/moderation');
        self::assertSame('published', $this->statusOf($id));
    }

    public function testNoGetRequestChangesTheState(): void
    {
        $id = $this->listingOf(self::OWNER);
        $this->loginAs($this->moderator);
        $before = $this->listingRow($id);
        $history = $this->historyCount($id);

        foreach (ModerationAction::cases() as $action) {
            $this->client->request('GET', $this->reviewUrl($id).'/'.$action->value);
            self::assertResponseStatusCodeSame(405, $action->value);
        }
        // Une action inconnue n'existe pas (404), meme en POST avec un jeton valide.
        $this->client->request('POST', $this->reviewUrl($id).'/delete', ['_token' => $this->csrfToken('moderation_delete_'.$id), 'version' => '0']);
        self::assertResponseStatusCodeSame(404);

        self::assertSame($before, $this->listingRow($id));
        self::assertSame($history, $this->historyCount($id));
    }

    // --- Motif --------------------------------------------------------------------------------

    public function testRejectWithoutReasonShowsAFieldErrorAndChangesNothing(): void
    {
        $id = $this->listingOf(self::OWNER);
        $this->loginAs($this->moderator);
        $before = $this->listingRow($id);
        $history = $this->historyCount($id);
        $audit = $this->countRows('SELECT COUNT(*) FROM audit_log');

        $cases = [
            'motif vide' => ['', 'property.listing.reason_required'],
            'motif d\'espaces' => ['     ', 'property.listing.reason_required'],
            'motif trop court' => ['Court', 'property.moderation.reason_length'],
            'motif avec un lien' => ['Voir le detail sur https://evil.example/page svp', 'property.moderation.reason_links'],
        ];
        foreach ($cases as $label => [$reason, $code]) {
            $page = $this->openReview($id);
            $this->client->request('POST', $this->reviewUrl($id).'/reject', [
                '_token' => $this->formToken($page, 'reject'),
                'version' => $this->formVersion($page, 'reject'),
                'reason' => $reason,
            ]);

            self::assertResponseStatusCodeSame(422, $label);
            $crawler = $this->client->getCrawler();
            $error = $crawler->filter('#form-reject [data-field-error="reason"]');
            self::assertCount(1, $error, $label.' : message d\'erreur au champ');
            self::assertSame($code, $error->attr('data-error-code'), $label);
            self::assertSame('alert', $error->attr('role'), $label);
            $field = $crawler->filter('#reason-reject');
            self::assertSame('true', $field->attr('aria-invalid'), $label);
            self::assertSame($error->attr('id'), $field->attr('aria-describedby'), $label);
            // Le texte saisi est conserve, les autres formulaires n'affichent aucune erreur.
            self::assertSame($reason, $field->text('', false), $label);
            self::assertCount(1, $crawler->filter('[data-field-error]'), $label);

            self::assertSame($before, $this->listingRow($id), $label.' : annonce intacte');
            self::assertSame($history, $this->historyCount($id), $label);
            self::assertSame($audit, $this->countRows('SELECT COUNT(*) FROM audit_log'), $label.' : aucun audit');
        }

        // La meme demande avec un motif valide aboutit.
        $page = $this->openReview($id);
        $this->client->request('POST', $this->reviewUrl($id).'/reject', ['_token' => $this->formToken($page, 'reject'), 'version' => $this->formVersion($page, 'reject'), 'reason' => 'Photos floues, merci de les remplacer.']);
        self::assertResponseRedirects('/fr/admin/moderation');
        self::assertSame('rejected', $this->statusOf($id));
    }

    public function testTheReasonIsShownToTheModeratorAndToTheOwner(): void
    {
        $id = $this->listingOf(self::OWNER);
        $this->loginAs($this->moderator);
        $page = $this->openReview($id);
        $reason = "Photos floues, merci de les remplacer.\nSeconde ligne du motif.";
        $this->client->request('POST', $this->reviewUrl($id).'/request_correction', ['_token' => $this->formToken($page, 'request_correction'), 'version' => $this->formVersion($page, 'request_correction'), 'reason' => $reason]);
        self::assertResponseRedirects('/fr/admin/moderation');
        $queue = $this->client->followRedirect();
        self::assertStringContainsString($this->trans('admin.moderation.flash.request_correction'), $this->flashText($queue));

        self::assertSame('needs_correction', $this->statusOf($id));
        $page = $this->openReview($id);
        self::assertSame('needs_correction', $page->filter('#review-status')->attr('data-status'));
        self::assertSame('Photos floues, merci de les remplacer. Seconde ligne du motif.', trim((string) preg_replace('/\s+/', ' ', $page->filter('[data-moderation-reason]')->text('', true))));
        // Historique : la decision, son motif, son auteur et son horodatage.
        $rows = $page->filter('#history-table tbody tr[data-transition="request_correction"]');
        self::assertCount(1, $rows);
        self::assertStringContainsString('Photos floues', $rows->text('', true));
        self::assertSame(2, $page->filter('#history-table tbody tr[data-transition="start_moderation"], #history-table tbody tr[data-transition="submit"]')->count());
        // Plus aucune decision possible sur une annonce a corriger (c'est au proprietaire d'agir).
        self::assertCount(0, $page->filter('#review-actions form'));
        self::assertCount(1, $page->filter('#review-no-action'));

        // Le proprietaire lit le meme motif dans "Mes annonces".
        $this->loginAs($this->user(self::OWNER));
        $this->client->request('GET', '/fr/my-listings');
        self::assertStringContainsString('Photos floues, merci de les remplacer.', $this->body());
    }

    public function testStoredXssInTitleAndReasonIsEscaped(): void
    {
        $title = '<script>alert("xss-title")</script> Bel appartement';
        $description = 'Description avec <img src=x onerror=alert("xss-desc")> et </textarea><svg onload=alert(1)> dans le texte.';
        $id = $this->listingOf(self::OWNER, ['title' => $title, 'description' => $description]);
        $this->loginAs($this->moderator);

        // File + fiche : titre et description sont du texte, jamais du HTML.
        $this->client->request('GET', '/fr/admin/moderation');
        $this->assertEscaped($this->body(), ['<script>alert("xss-title")', '<img src=x', '<svg onload']);
        self::assertStringContainsString('&lt;script&gt;alert(&quot;xss-title&quot;)&lt;/script&gt;', $this->body());
        $page = $this->openReview($id);
        $this->assertEscaped($this->body(), ['<script>alert("xss-title")', '<img src=x', '<svg onload']);
        self::assertStringContainsString('&lt;img src=x onerror=alert(&quot;xss-desc&quot;)&gt;', $this->body());
        self::assertSame($title, $page->filter('#moderation-review-title')->text('', false));
        $this->assertNoInlineCode($this->body(), 'fiche');

        // Motif refuse (lien) : il est reaffiche dans le champ, echappe.
        $hostile = '</textarea><img src=x onerror=alert("xss-reason")> voir http://evil.example/';
        $this->client->request('POST', $this->reviewUrl($id).'/reject', ['_token' => $this->formToken($page, 'reject'), 'version' => $this->formVersion($page, 'reject'), 'reason' => $hostile]);
        self::assertResponseStatusCodeSame(422);
        $this->assertEscaped($this->body(), ['<img src=x onerror=alert("xss-reason")', '</textarea><img']);
        self::assertSame($hostile, $this->client->getCrawler()->filter('#reason-reject')->text('', false));
        self::assertSame('in_moderation', $this->statusOf($id));

        // Motif accepte (aucun lien) : stocke tel quel, affiche echappe sur la fiche, dans l'historique et chez le proprietaire.
        $reason = '<img src=x onerror=alert("xss-reason")> <b>mal formate</b> merci de corriger';
        $page = $this->openReview($id);
        $this->client->request('POST', $this->reviewUrl($id).'/reject', ['_token' => $this->formToken($page, 'reject'), 'version' => $this->formVersion($page, 'reject'), 'reason' => $reason]);
        self::assertResponseRedirects('/fr/admin/moderation');
        $this->openReview($id);
        $this->assertEscaped($this->body(), ['<img src=x onerror=alert("xss-reason")', '<b>mal formate</b>']);
        self::assertStringContainsString('&lt;img src=x onerror=alert(&quot;xss-reason&quot;)&gt;', $this->body());
        self::assertSame($reason, $this->client->getCrawler()->filter('[data-moderation-reason]')->text('', false));
        $this->assertNoInlineCode($this->body(), 'fiche decidee');

        $this->loginAs($this->user(self::OWNER));
        $this->client->request('GET', '/fr/my-listings');
        $this->assertEscaped($this->body(), ['<img src=x onerror=alert("xss-reason")']);
    }

    // --- Versions, prise en charge, decisions ------------------------------------------------------

    public function testAStaleVersionIsRefusedWithAConflictMessageAndChangesNothing(): void
    {
        $id = $this->listingOf(self::OWNER);
        $this->loginAs($this->moderator);
        $page = $this->openReview($id);
        $version = $this->formVersion($page, 'reject');

        // Pendant que le premier moderateur lit la fiche, un autre publie l'annonce.
        $this->publishAs($this->moderatorB, $id);
        self::assertSame('published', $this->statusOf($id));
        $history = $this->historyCount($id);

        $this->loginAs($this->moderator);
        $this->client->request('GET', '/fr/admin');
        $this->client->request('POST', $this->reviewUrl($id).'/reject', ['_token' => $this->csrfToken(ModerationAction::Reject->csrfTokenId($id)), 'version' => $version, 'reason' => 'Annonce non conforme aux regles.']);
        self::assertResponseRedirects($this->reviewUrl($id));
        $fresh = $this->client->followRedirect();

        self::assertStringContainsString($this->trans('property.listing.concurrent_modification'), $this->flashText($fresh));
        self::assertCount(1, $fresh->filter('.alert--error'));
        self::assertSame('published', $this->statusOf($id), 'la decision du premier moderateur n\'est pas ecrasee');
        self::assertSame($history, $this->historyCount($id));
        // La fiche rechargee montre l'etat reel et un NOUVEAU jeton de version.
        self::assertSame('published', $fresh->filter('#review-status')->attr('data-status'));
        self::assertNotSame($version, (string) $fresh->filter('#moderation-review')->attr('data-version'));

        // Version absente ou illisible : meme refus, rien n'est ecrit (le jeton de version est obligatoire).
        $fresh = $this->openReview($id);
        foreach ([[], ['version' => 'abc'], ['version' => '']] as $fields) {
            $this->client->request('POST', $this->reviewUrl($id).'/suspend', ['_token' => $this->formToken($fresh, 'suspend'), 'reason' => 'Annonce signalee comme trompeuse.'] + $fields);
            self::assertResponseRedirects($this->reviewUrl($id));
            self::assertSame('published', $this->statusOf($id));
        }
    }

    public function testTakeOverThenPublishUpdatesTheStatusAndTheQueue(): void
    {
        $id = $this->listingOf(self::OWNER, ['state' => 'submitted']);
        $this->loginAs($this->moderator);

        $queue = $this->client->request('GET', '/fr/admin/moderation');
        self::assertCount(1, $queue->filter('tr[data-listing="'.$id.'"][data-status="submitted"]'));

        // Soumise : on peut la prendre en charge ou la rejeter, pas la publier directement.
        $page = $this->openReview($id);
        self::assertSame(['take_over', 'reject'], $page->filter('#review-actions form')->each(static fn ($f): string => (string) $f->attr('data-action')));
        $this->client->request('POST', $this->reviewUrl($id).'/take_over', ['_token' => $this->formToken($page, 'take_over'), 'version' => $this->formVersion($page, 'take_over')]);
        self::assertResponseRedirects($this->reviewUrl($id));
        $page = $this->client->followRedirect();
        self::assertSame('in_moderation', $page->filter('#review-status')->attr('data-status'));
        self::assertSame('in_moderation', $this->statusOf($id));
        self::assertSame(['publish', 'request_correction', 'reject'], $page->filter('#review-actions form')->each(static fn ($f): string => (string) $f->attr('data-action')));
        self::assertCount(1, $page->filter('.alert--success'));

        // Deux prises en charge avec le meme jeton : la seconde est refusee (jamais deux decisions sur la meme annonce).
        $this->client->request('POST', $this->reviewUrl($id).'/take_over', ['_token' => $this->csrfToken(ModerationAction::TakeOver->csrfTokenId($id)), 'version' => (string) $this->listingRow($id)['version']]);
        self::assertResponseRedirects($this->reviewUrl($id));
        self::assertStringContainsString($this->trans('property.listing.concurrent_modification'), $this->flashText($this->client->followRedirect()));

        // Publier : statut, historique, audit, notification du proprietaire (une seule), file vide.
        $page = $this->openReview($id);
        $this->client->request('POST', $this->reviewUrl($id).'/publish', ['_token' => $this->formToken($page, 'publish'), 'version' => $this->formVersion($page, 'publish')]);
        self::assertResponseRedirects('/fr/admin/moderation');
        $queue = $this->client->followRedirect();
        self::assertSame('published', $this->statusOf($id));
        self::assertCount(0, $queue->filter('tr[data-listing="'.$id.'"]'));
        self::assertCount(1, $queue->filter('#moderation-empty'));
        self::assertSame(1, $this->countRows("SELECT COUNT(*) FROM listing_status_history WHERE listing_id = :id AND transition = 'publish'", ['id' => $id]));
        self::assertSame(1, $this->countRows("SELECT COUNT(*) FROM audit_log WHERE action = 'property.listing.publish' AND subject_id = :id", ['id' => $id]));
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM notification n JOIN app_user u ON u.id = n.user_id WHERE u.email = :e', ['e' => self::OWNER]));

        // Publiee : seule la suspension est offerte, avec motif obligatoire.
        $page = $this->openReview($id);
        self::assertSame(['suspend'], $page->filter('#review-actions form')->each(static fn ($f): string => (string) $f->attr('data-action')));
        $this->client->request('POST', $this->reviewUrl($id).'/suspend', ['_token' => $this->formToken($page, 'suspend'), 'version' => $this->formVersion($page, 'suspend'), 'reason' => 'Annonce signalee comme trompeuse.']);
        self::assertSame('suspended', $this->statusOf($id));
        $page = $this->openReview($id);
        self::assertSame(['reactivate'], $page->filter('#review-actions form')->each(static fn ($f): string => (string) $f->attr('data-action')));
        $this->client->request('POST', $this->reviewUrl($id).'/reactivate', ['_token' => $this->formToken($page, 'reactivate'), 'version' => $this->formVersion($page, 'reactivate')]);
        self::assertSame('published', $this->statusOf($id));
    }

    public function testADecisionNotOfferedInTheCurrentStateIsRefusedWithAMessage(): void
    {
        $id = $this->listingOf(self::OWNER, ['state' => 'submitted']);
        $this->loginAs($this->moderator);
        $page = $this->openReview($id);
        $version = $this->formVersion($page, 'take_over');
        $this->client->request('POST', $this->reviewUrl($id).'/publish', ['_token' => $this->csrfToken(ModerationAction::Publish->csrfTokenId($id)), 'version' => $version]);
        self::assertResponseRedirects($this->reviewUrl($id));
        self::assertStringContainsString($this->trans('property.listing.transition_forbidden'), $this->flashText($this->client->followRedirect()));
        self::assertSame('submitted', $this->statusOf($id));
    }

    // --- Visibilite ---------------------------------------------------------------------------------

    public function testAModeratorNeverSeesADraftAndNeverOwnListings(): void
    {
        // Titres a marqueur ALEATOIRE : la page d'erreur de debug reproduit le code du test, un texte litteral y serait trouve.
        $secret = bin2hex(random_bytes(6));
        $draftTitle = 'Brouillon prive '.$secret;
        $mineTitle = 'Annonce du moderateur '.$secret;
        $draft = $this->listingOf(self::OWNER, ['state' => 'draft', 'title' => $draftTitle]);
        $mine = $this->listingOf($this->moderator->getEmail(), ['title' => $mineTitle]);
        $visible = $this->listingOf(self::OTHER_OWNER, ['title' => 'Annonce visible par la moderation']);
        $draftReference = (string) $this->listingRow($draft)['reference'];
        $mineReference = (string) $this->listingRow($mine)['reference'];

        $this->loginAs($this->moderator);
        $queue = $this->client->request('GET', '/fr/admin/moderation');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $queue->filter('#moderation-table tbody tr'));
        self::assertCount(1, $queue->filter('tr[data-listing="'.$visible.'"]'));
        self::assertStringNotContainsString($secret, $this->body());

        // Fiche d'un brouillon : 404 (comme une annonce inconnue), rien du contenu.
        foreach ([$draft, '0198f000-0000-7000-8000-00000000dead'] as $unknown) {
            $this->client->request('GET', $this->reviewUrl($unknown));
            self::assertResponseStatusCodeSame(404);
            self::assertStringNotContainsString($secret, $this->body());
            $this->client->request('POST', $this->reviewUrl($unknown).'/publish', ['_token' => $this->csrfToken(ModerationAction::Publish->csrfTokenId($unknown)), 'version' => '1']);
            self::assertResponseStatusCodeSame(404);
        }
        self::assertSame('draft', $this->statusOf($draft));

        // Annonce que le moderateur gere lui-meme : 403 en lecture comme en decision, rien ne change.
        $this->client->request('GET', $this->reviewUrl($mine));
        self::assertResponseStatusCodeSame(403);
        self::assertStringNotContainsString($secret, $this->body());
        $this->client->request('POST', $this->reviewUrl($mine).'/publish', ['_token' => $this->csrfToken(ModerationAction::Publish->csrfTokenId($mine)), 'version' => (string) $this->listingRow($mine)['version']]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('in_moderation', $this->statusOf($mine));

        // Recherche par reference : brouillon, annonce propre et reference inventee donnent le MEME refus.
        foreach ([$draftReference, $mineReference, 'EM-2026-999999', 'n\'importe quoi'] as $reference) {
            $this->client->request('GET', '/fr/admin/moderation/find', ['reference' => $reference]);
            self::assertResponseRedirects('/fr/admin/moderation', null, $reference);
            self::assertCount(1, $this->client->followRedirect()->filter('.alert--error'), $reference);
        }
        $this->client->request('GET', '/fr/admin/moderation/find', ['reference' => strtolower((string) $this->listingRow($visible)['reference'])]);
        self::assertResponseRedirects($this->reviewUrl($visible));
    }

    public function testTheQueueFiltersSortsAndClampsThePage(): void
    {
        $first = $this->listingOf(self::OWNER, ['state' => 'submitted', 'title' => 'Premiere annonce soumise']);
        $second = $this->listingOf(self::OTHER_OWNER, ['title' => 'Deuxieme annonce en moderation']);
        $third = $this->listingOf(self::OWNER, ['state' => 'submitted', 'title' => 'Troisieme annonce soumise', 'city' => 'sousse-ville']);
        // La colonne a une precision a la seconde : on espace les soumissions pour que l'ordre soit net.
        foreach ([$first => 5, $second => 3, $third => 1] as $id => $hours) {
            $this->connection->executeStatement('UPDATE listing SET submitted_at = now() - make_interval(hours => :h) WHERE id = :id', ['h' => $hours, 'id' => $id]);
        }
        $this->loginAs($this->moderator);

        $order = static fn ($crawler): array => $crawler->filter('#moderation-table tbody tr')->each(static fn ($row): string => (string) $row->attr('data-listing'));
        self::assertSame([$first, $second, $third], $order($this->client->request('GET', '/fr/admin/moderation')), 'les plus anciennes d\'abord');
        self::assertSame([$third, $second, $first], $order($this->client->request('GET', '/fr/admin/moderation', ['sort' => 'newest'])));
        self::assertSame([$second], $order($this->client->request('GET', '/fr/admin/moderation', ['status' => 'in_moderation'])));
        self::assertSame([$third], $order($this->client->request('GET', '/fr/admin/moderation', ['city' => 'sousse-ville'])));
        self::assertSame([], $order($this->client->request('GET', '/fr/admin/moderation', ['older_than_days' => '30'])));
        self::assertCount(1, $this->client->getCrawler()->filter('#moderation-empty'));
        self::assertCount(1, $this->client->getCrawler()->filter('#moderation-filter-reset'));
        // Valeurs hostiles ou hors bornes : filtre ignore, jamais une erreur serveur ni du SQL.
        self::assertSame([$first, $second, $third], $order($this->client->request('GET', '/fr/admin/moderation', ['status' => 'draft', 'older_than_days' => '-5', 'sort' => 'drop table'])));
        $this->client->request('GET', '/fr/admin/moderation', ['type' => "x' OR 1=1 --"]);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $this->client->getCrawler()->filter('#moderation-table'));
        $this->client->request('GET', '/fr/admin/moderation', ['page' => '999']);
        self::assertResponseIsSuccessful();
        self::assertCount(3, $this->client->getCrawler()->filter('#moderation-table tbody tr'));
    }

    public function testThePhotosOfAReviewedListingAreServedButNeverThoseOfADraft(): void
    {
        $id = $this->listingOf(self::OWNER);
        $draft = $this->listingOf(self::OTHER_OWNER, ['state' => 'draft']);
        $this->loginAs($this->moderator);

        $page = $this->openReview($id);
        $images = $page->filter('#review-photos img');
        self::assertCount(1, $images);
        $this->client->request('GET', (string) $images->attr('src'));
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('image/', (string) $this->client->getResponse()->headers->get('Content-Type'));

        $draftPhoto = (string) $this->connection->fetchOne('SELECT id FROM listing_media WHERE listing_id = :l', ['l' => $draft]);
        $this->client->request('GET', '/media/'.$draftPhoto.'/medium');
        self::assertResponseStatusCodeSame(404, 'photo d\'un brouillon : jamais servie a la moderation');
    }

    public function testTheReviewSheetShowsTheAutomaticChecks(): void
    {
        $clean = $this->listingOf(self::OWNER, ['title' => 'Appartement propre et complet']);
        $this->loginAs($this->moderator);

        $page = $this->openReview($clean);
        self::assertSame('1', $page->filter('#check-complete')->attr('data-ok'));
        self::assertSame('1', $page->filter('#check-links')->attr('data-ok'));
        self::assertSame('1', $page->filter('#check-duplicates')->attr('data-ok'));

        // Doublon probable : meme empreinte chez le meme proprietaire, deja soumise (les empreintes sont posees directement :
        // la soumission d'un doublon exact est refusee par le Lot 2, la fiche doit pourtant l'afficher).
        $twin = $this->listingOf(self::OWNER, ['title' => 'Appartement jumeau du premier']);
        $this->connection->executeStatement('UPDATE listing SET duplicate_fingerprint = (SELECT duplicate_fingerprint FROM listing WHERE id = :a) WHERE id = :b', ['a' => $clean, 'b' => $twin]);
        $page = $this->openReview($clean);
        self::assertSame('0', $page->filter('#check-duplicates')->attr('data-ok'));
        self::assertCount(1, $page->filter('#check-duplicates [data-duplicate="'.$this->listingRow($twin)['reference'].'"]'));
        self::assertStringContainsString($this->reviewUrl($twin), $page->filter('#check-duplicates a')->attr('href') ?? '');

        // Lien interdit dans la description (le controle est refait a la revue, meme si la soumission l'a laisse passer).
        $this->connection->executeStatement("UPDATE listing SET description = 'Contactez-moi sur https://evil.example pour un meilleur prix, appartement lumineux.' WHERE id = :id", ['id' => $clean]);
        $page = $this->openReview($clean);
        self::assertSame('0', $page->filter('#check-links')->attr('data-ok'));

        // Annonce sans photo : completude en echec avec le champ cite.
        $noPhoto = $this->listingOf(self::OTHER_OWNER);
        $this->connection->executeStatement('DELETE FROM listing_media WHERE listing_id = :id', ['id' => $noPhoto]);
        $page = $this->openReview($noPhoto);
        self::assertSame('0', $page->filter('#check-complete')->attr('data-ok'));
        self::assertCount(1, $page->filter('#check-complete [data-missing="media"]'));
        self::assertCount(0, $page->filter('#review-photos img'));
    }

    public function testAdminPagesAreNeverCacheableAndCarryNoInlineCode(): void
    {
        $id = $this->listingOf(self::OWNER);
        $this->loginAs($this->moderator);

        foreach (['/fr/admin/moderation', $this->reviewUrl($id)] as $url) {
            $this->client->request('GET', $url);
            $response = $this->client->getResponse();
            self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'), $url);
            self::assertStringContainsString("script-src 'self' 'nonce-", (string) $response->headers->get('Content-Security-Policy'), $url);
            $this->assertNoInlineCode($this->body(), $url);
        }
    }

    public function testEveryActionOfTheEnumHasATokenAndARouteSegment(): void
    {
        $router = static::getContainer()->get('router');
        foreach (ModerationAction::cases() as $action) {
            $url = $router->generate('admin_moderation_decide', ['_locale' => 'fr', 'id' => self::UUID_SAMPLE, 'action' => $action->value]);
            self::assertSame('/fr/admin/moderation/'.self::UUID_SAMPLE.'/'.$action->value, $url);
        }
        $tokens = array_map(static fn (ModerationAction $a): string => $a->csrfTokenId(self::UUID_SAMPLE), ModerationAction::cases());
        self::assertSame($tokens, array_values(array_unique($tokens)), 'un jeton distinct par action');
    }

    // --- Outils ---------------------------------------------------------------------------------------

    private function listingTitle(string $listingId): string
    {
        return (string) $this->listingRow($listingId)['title'];
    }

    /**
     * Aucun des fragments HTML dangereux n'apparait tel quel dans la page.
     *
     * @param list<string> $fragments
     */
    private function assertEscaped(string $html, array $fragments): void
    {
        foreach ($fragments as $fragment) {
            self::assertStringNotContainsString($fragment, $html, 'fragment HTML non echappe : '.$fragment);
        }
    }
}
