<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin\Users;

use App\Admin\Users\Ui\SuspendUserController;
use App\Identity\Domain\RoleCatalog;
use App\Tests\Functional\Admin\Shell\AdminWebTestCase;
use App\Tests\Functional\Admin\Support\TestLabels;

/**
 * Ecrans « Utilisateurs » : confirmation avant suspension, valeurs techniques rendues lisibles (role, evenement d'audit,
 * date), auteur et motif dans l'historique. Les libelles de test remplacent ceux de Design : on prouve la CONSTRUCTION
 * des cles et l'usage du filtre, pas le texte final.
 */
final class UserScreenReadabilityTest extends AdminWebTestCase
{
    use TestLabels;

    public function testSuspendFormAsksForAConfirmationBeforeSending(): void
    {
        $super = $this->createPlatformUser('read.super.confirm@example.test', [RoleCatalog::ROLE_SUPER_ADMIN]);
        $target = $this->createUser('read.target.confirm@example.test');
        $this->addTestLabels(['admin.users.confirm.suspend' => 'CONFIRM-SUSPEND {email}']);
        $this->loginAs($super);

        $page = $this->client->request('GET', '/fr/admin/users/'.$target->getId()->toRfc4122());

        $form = $page->filter('#form-suspend');
        self::assertCount(1, $form);
        // Le controleur Stimulus « confirm » existant, et le message TRADUIT cote serveur passe par un data-attribute.
        self::assertContains('confirm', preg_split('/\s+/', (string) $form->attr('data-controller')) ?: []);
        self::assertSame('CONFIRM-SUSPEND read.target.confirm@example.test', $form->attr('data-confirm-message-value'));
        // Aucun script en ligne ni gestionnaire d'evenement : la confirmation passe par l'attribut, pas par du code.
        self::assertStringNotContainsString('onsubmit', (string) $this->client->getResponse()->getContent());
        self::assertFileExists(\dirname(__DIR__, 4).'/assets/controllers/confirm_controller.js');

        // La page d'un compte DEJA suspendu propose la reactivation (action non destructive) sans confirmation de suspension.
        $this->client->request('POST', '/fr/admin/users/suspend/'.$target->getId()->toRfc4122(), ['_token' => $this->csrfToken(SuspendUserController::csrfTokenId($target->getId()->toRfc4122())), 'reason' => 'Motif de test']);
        $page = $this->client->request('GET', '/fr/admin/users/'.$target->getId()->toRfc4122());
        self::assertCount(0, $page->filter('#form-suspend'));
        self::assertCount(1, $page->filter('#form-reinstate'));
    }

    public function testRolesEventsAndDatesAreShownAsLabelsNotAsTechnicalCodes(): void
    {
        $super = $this->createPlatformUser('read.super.labels@example.test', [RoleCatalog::ROLE_SUPER_ADMIN]);
        $target = $this->createPlatformUser('read.target.labels@example.test', [RoleCatalog::ROLE_MODERATOR]);
        $id = $target->getId()->toRfc4122();
        $this->addTestLabels([
            'admin.role.moderator' => 'LABEL-MODERATOR',
            'admin.role.super_admin' => 'LABEL-SUPER',
            'audit.event.admin.user.suspended' => 'LABEL-SUSPENDED',
            'admin.users.history_by' => 'BY {actor}',
        ]);
        $this->loginAs($super);

        $this->client->request('GET', '/fr/admin/users/'.$id);
        $this->client->request('POST', '/fr/admin/users/suspend/'.$id, ['_token' => $this->csrfToken(SuspendUserController::csrfTokenId($id)), 'reason' => 'Annonce trompeuse <b>signalee</b>']);
        self::assertResponseRedirects('/fr/admin/users/'.$id);
        $page = $this->client->followRedirect();

        // Role : libelle, jamais ROLE_*.
        self::assertSame('LABEL-MODERATOR', trim($page->filter('#user-roles')->text()));
        self::assertStringNotContainsString('ROLE_MODERATOR</dd>', (string) $this->client->getResponse()->getContent());
        self::assertSame('LABEL-MODERATOR', trim($page->filter('#role-select option[selected]')->text()));

        // Historique : evenement en libelle, date localisee (pas « 2026-12-14 10:00:00+00 »), auteur et motif.
        $entry = $page->filter('#admin-user-history li[data-action="admin.user.suspended"]');
        self::assertCount(1, $entry);
        self::assertStringContainsString('LABEL-SUSPENDED', $entry->text());
        self::assertStringNotContainsString('admin.user.suspended', $entry->text());
        self::assertStringContainsString('BY read.super.labels@example.test', $entry->filter('[data-history-actor]')->text(), 'auteur (adresse a defaut de nom)');
        self::assertSame('Annonce trompeuse <b>signalee</b>', $entry->filter('[data-history-reason]')->text(), 'motif affiche, echappe');
        self::assertSame('auto', $entry->filter('[data-history-reason]')->attr('dir'));
        self::assertStringNotContainsString('<b>signalee</b>', (string) $this->client->getResponse()->getContent());
        self::assertDoesNotMatchRegularExpression('/\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/', $entry->text(), 'date localisee, pas un horodatage brut');
        self::assertNotNull($entry->filter('time')->attr('datetime'));

        // Liste : meme traitement pour la colonne des roles, la date de creation et le filtre par role.
        $list = $this->client->request('GET', '/fr/admin/users?q=read.target.labels');
        $row = $list->filter('#user-'.$id);
        self::assertSame('LABEL-MODERATOR', trim($row->filter('td[data-label]')->eq(2)->text()));
        self::assertDoesNotMatchRegularExpression('/\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/', $row->text());
        self::assertContains('LABEL-SUPER', $list->filter('#users-role option')->each(static fn ($o): string => trim($o->text())));
    }
}
