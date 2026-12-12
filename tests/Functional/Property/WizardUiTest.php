<?php

declare(strict_types=1);

namespace App\Tests\Functional\Property;

use App\Tests\Support\Media\ImageFixtures;

/**
 * Interface de l'assistant : l'apercu suit le DRAPEAU de photo principale (pas la position), et un envoi refuse affiche un
 * resume des erreurs EN HAUT de l'etape, chaque ligne pointant vers son champ. Le cadrage des miniatures (CSS) et le
 * focus (JS) sont verifies dans un vrai navigateur, hors de cette suite.
 */
final class WizardUiTest extends PropertyWebTestCase
{
    private string $id;

    protected function setUp(): void
    {
        parent::setUp();
        $this->id = $this->draftFor(self::ALICE, null, ['photo' => false]);
        $this->actAs(self::ALICE);
    }

    public function testThePreviewLeadsWithThePrimaryFlagNotThePosition(): void
    {
        $this->uploadPhotos($this->id, [[ImageFixtures::jpeg(1400, 700), 'a.jpg'], [ImageFixtures::png(300, 200), 'b.png'], [ImageFixtures::webp(300, 200), 'c.webp']]);
        $ids = $this->connection->fetchFirstColumn('SELECT id FROM listing_media WHERE listing_id = :l ORDER BY position', ['l' => $this->id]);
        self::assertCount(3, $ids);

        // Drapeau deplace sur la TROISIEME photo : position 0 n'est plus la principale.
        $this->connection->executeStatement('UPDATE listing_media SET is_primary = false WHERE listing_id = :l', ['l' => $this->id]);
        $this->connection->executeStatement('UPDATE listing_media SET is_primary = true WHERE id = :m', ['m' => $ids[2]]);

        $page = $this->get('/fr/my-listings/'.$this->id.'/preview');
        self::assertSame(200, $this->httpStatus());
        $items = $page->filter('#preview-gallery > li');
        self::assertCount(3, $items);
        self::assertSame('true', $items->eq(0)->attr('data-primary'), 'la photo au drapeau principal ouvre la galerie');
        self::assertStringContainsString('/media/'.$ids[2].'/', (string) $items->eq(0)->filter('img')->attr('src'));
        self::assertCount(1, $page->filter('#preview-gallery [data-primary="true"]'));
        // Les autres gardent leur ordre.
        self::assertStringContainsString('/media/'.$ids[0].'/', (string) $items->eq(1)->filter('img')->attr('src'));
        self::assertStringContainsString('/media/'.$ids[1].'/', (string) $items->eq(2)->filter('img')->attr('src'));
    }

    public function testARefusedStepShowsAnErrorSummaryAtTheTopLinkingEachInvalidField(): void
    {
        $page = $this->postStep($this->id, 'details', ['livingArea' => '0', 'rooms' => 'abc', 'floor' => '5']);
        self::assertSame(422, $this->httpStatus());

        $summary = $page->filter('#error-summary');
        self::assertCount(1, $summary);
        self::assertSame('group', $summary->attr('role'));
        self::assertSame($this->trans('wizard.errors.summary_title', ['count' => 2]), trim($summary->filter('#error-summary-title')->text()));
        self::assertSame(['#details_form_livingArea', '#details_form_rooms'], $summary->filter('a[data-action="focus-error#goto"]')->each(static fn ($a) => $a->attr('href')));
        self::assertStringContainsString($this->trans('wizard.validation.number'), $summary->text());
        // En haut : avant le formulaire, et chaque cible existe.
        self::assertLessThan(strpos($this->body(), 'id="wizard-form"'), strpos($this->body(), 'id="error-summary"'));
        self::assertCount(1, $page->filter('#details_form_livingArea'));
        self::assertCount(1, $page->filter('#details_form_rooms'));
    }

    public function testNoSummaryWhenTheStepIsNotInError(): void
    {
        $page = $this->get('/fr/my-listings/'.$this->id.'/edit/details');
        self::assertSame(200, $this->httpStatus());
        self::assertCount(0, $page->filter('#error-summary'));
    }

    public function testConfirmationTextsExistInEveryLanguage(): void
    {
        foreach (['fr', 'en', 'ar'] as $locale) {
            foreach (['property.my.confirm.delete', 'property.my.confirm.archive', 'property.my.confirm.yes', 'property.my.confirm.no'] as $key) {
                $text = $this->trans($key, [], 'messages', $locale);
                self::assertNotSame($key, $text, $key.' manquante en '.$locale);
                self::assertNotSame('', trim($text));
            }
        }
        // "Annuler le brouillon" se confondait avec "annuler" la boite de confirmation : libelle sans ambiguite.
        self::assertStringNotContainsString('Annuler', $this->trans('property.my.action.delete'));
    }
}
