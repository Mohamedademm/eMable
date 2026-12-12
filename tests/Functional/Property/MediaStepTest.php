<?php

declare(strict_types=1);

namespace App\Tests\Functional\Property;

use App\Property\Media\Domain\MediaPolicy;
use App\Tests\Support\Media\ImageFixtures;

/**
 * Etape "Photos" du parcours : envoi multiple, refus des fichiers dangereux (message traduit, rien de stocke),
 * photo principale, legendes, ordre, suppression, limite de 20, annonce figee. La securite des fichiers elle-meme est
 * prouvee par les tests du module Media ; ici : le parcours, l'acces et les messages.
 */
final class MediaStepTest extends PropertyWebTestCase
{
    private string $id;

    protected function setUp(): void
    {
        parent::setUp();
        $this->id = $this->draftFor(self::ALICE, null, ['photo' => false]);
        $this->actAs(self::ALICE);
    }

    public function testSeveralPhotosAreUploadedInOrderAndTheFirstIsPrimary(): void
    {
        $this->uploadPhotos($this->id, [[ImageFixtures::jpeg(1400, 700), 'a.jpg'], [ImageFixtures::png(300, 200), 'b.png'], [ImageFixtures::webp(300, 200), 'c.webp']]);
        self::assertResponseRedirects('/fr/my-listings/'.$this->id.'/edit/media');
        $page = $this->followAll();
        self::assertStringContainsString($this->trans('wizard.media.uploaded'), $this->flashText($page));
        self::assertCount(3, $page->filter('#media-list > li'));
        self::assertSame(['image/jpeg', 'image/png', 'image/webp'], $this->connection->fetchFirstColumn('SELECT mime_type FROM listing_media WHERE listing_id = :l ORDER BY position', ['l' => $this->id]));
        self::assertCount(1, $page->filter('#media-list li:first-child [data-primary="true"]'));
        // Premier : ni "monter" ni "principale" ; dernier : pas de "descendre".
        self::assertCount(0, $page->filter('#media-list li:first-child form[action$="/up"]'));
        self::assertCount(0, $page->filter('#media-list li:first-child form[action$="/primary"]'));
        self::assertCount(0, $page->filter('#media-list li:last-child form[action$="/down"]'));
        self::assertCount(1, $page->filter('#media-list li:last-child form[action$="/up"]'));
        self::assertCount(1, $page->filter('#media-continue'));
    }

    public function testADraftWithoutPhotoCannotBeSubmittedUntilAPhotoIsUploaded(): void
    {
        $page = $this->get('/fr/my-listings/'.$this->id.'/edit/review');
        $this->client->request('POST', '/fr/my-listings/'.$this->id.'/submit', ['_token' => $this->tokenIn($page, '#submit-form')]);
        self::assertSame(422, $this->httpStatus());
        self::assertCount(1, $this->client->getCrawler()->filter('li[data-missing="media"]'));
        self::assertSame('draft', $this->statusOf($this->id));

        $this->uploadPhotos($this->id, [[ImageFixtures::jpeg(1400, 700), 'a.jpg']]);
        $page = $this->get('/fr/my-listings/'.$this->id.'/edit/review');
        self::assertCount(0, $page->filter('li[data-missing]'));
        $this->client->request('POST', '/fr/my-listings/'.$this->id.'/submit', ['_token' => $this->tokenIn($page, '#submit-form')]);
        self::assertResponseRedirects();
        self::assertSame('submitted', $this->statusOf($this->id));
    }

    public function testDangerousOrOversizedFilesAreRefusedWithAMessageAndNothingIsStored(): void
    {
        $this->uploadPhotos($this->id, [[ImageFixtures::phpScript(), 'shell.jpg']]);
        $page = $this->followAll();
        self::assertStringContainsString($this->trans('property.media.type_not_allowed'), $this->flashText($page));
        self::assertSame(0, $this->mediaCount($this->id));

        $this->uploadPhotos($this->id, [[ImageFixtures::svgWithScript(), 'dessin.png']]);
        self::assertStringContainsString($this->trans('property.media.type_not_allowed'), $this->flashText($this->followAll()));

        $this->uploadPhotos($this->id, [[ImageFixtures::oversizedJpeg(), 'enorme.jpg']]);
        self::assertStringContainsString($this->trans('property.media.too_large'), $this->flashText($this->followAll()));

        $this->uploadPhotos($this->id, [[ImageFixtures::truncated(ImageFixtures::jpeg(800, 600)), 'cassee.jpg']]);
        self::assertStringContainsString($this->trans('property.media.unreadable'), $this->flashText($this->followAll()));
        self::assertSame(0, $this->mediaCount($this->id));
        self::assertSame([], $this->storedFiles(), 'aucun fichier ne reste sur le disque');

        // Un lot mixte : la bonne photo passe, la mauvaise est signalee.
        $this->uploadPhotos($this->id, [[ImageFixtures::jpeg(800, 600), 'bonne.jpg'], [ImageFixtures::phpScript(), 'mauvaise.jpg']]);
        $flash = $this->flashText($this->followAll());
        self::assertStringContainsString($this->trans('wizard.media.uploaded'), $flash);
        self::assertStringContainsString($this->trans('property.media.type_not_allowed'), $flash);
        self::assertSame(1, $this->mediaCount($this->id));

        // Aucun fichier choisi.
        $page = $this->get('/fr/my-listings/'.$this->id.'/edit/media');
        $this->client->request('POST', '/fr/my-listings/'.$this->id.'/media', ['_token' => $this->tokenIn($page, '#media-upload-form')]);
        self::assertStringContainsString($this->trans('property.media.empty'), $this->flashText($this->followAll()));
    }

    public function testAnAnnouncementHoldsTwentyPhotosAtMost(): void
    {
        $files = [];
        for ($i = 0; $i < MediaPolicy::MAX_PER_LISTING; ++$i) {
            $files[] = [ImageFixtures::jpeg(60 + $i, 40), 'p'.$i.'.jpg'];
        }
        $this->uploadPhotos($this->id, $files);
        self::assertSame(MediaPolicy::MAX_PER_LISTING, $this->mediaCount($this->id));

        $this->uploadPhotos($this->id, [[ImageFixtures::jpeg(200, 100), 'de-trop.jpg']]);
        self::assertStringContainsString($this->trans('property.media.limit_reached'), $this->flashText($this->followAll()));
        self::assertSame(MediaPolicy::MAX_PER_LISTING, $this->mediaCount($this->id));
    }

    public function testPrimaryCaptionOrderAndDeletion(): void
    {
        $this->uploadPhotos($this->id, [[ImageFixtures::jpeg(300, 200), 'un.jpg'], [ImageFixtures::jpeg(400, 200), 'deux.jpg'], [ImageFixtures::jpeg(500, 200), 'trois.jpg']]);
        [$one, $two, $three] = $this->mediaIds();
        $page = $this->get('/fr/my-listings/'.$this->id.'/edit/media');
        $token = $this->tokenIn($page, '#media-upload-form');

        // Legende (texte brut) ; legende avec lien refusee ; legende vide efface.
        $this->client->request('POST', $this->mediaUrl($two, 'caption'), ['_token' => $token, 'caption' => 'Salon lumineux <b>plein sud</b>']);
        self::assertResponseRedirects();
        $page = $this->followAll();
        self::assertStringContainsString($this->trans('wizard.media.done.caption'), $this->flashText($page));
        self::assertSame('Salon lumineux <b>plein sud</b>', $page->filter('#caption-'.$two)->attr('value'), 'la legende est du texte : echappee, jamais du HTML');
        self::assertStringNotContainsString('<b>plein sud</b>', $this->body());
        $this->client->request('POST', $this->mediaUrl($two, 'caption'), ['_token' => $token, 'caption' => 'Voir https://exemple.test/photo']);
        self::assertStringContainsString($this->trans('property.media.caption_invalid'), $this->flashText($this->followAll()));
        self::assertSame('Salon lumineux <b>plein sud</b>', $this->cell('SELECT caption FROM listing_media WHERE id = :m', ['m' => $two]));
        $this->client->request('POST', $this->mediaUrl($two, 'caption'), ['_token' => $token, 'caption' => '']);
        self::assertNull($this->cell('SELECT caption FROM listing_media WHERE id = :m', ['m' => $two]));

        // Photo principale.
        self::assertSame($one, $this->primaryId());
        $this->client->request('POST', $this->mediaUrl($three, 'primary'), ['_token' => $token]);
        self::assertSame($three, $this->primaryId());
        self::assertCount(1, $this->followAll()->filter('#media-list [data-primary="true"]'));

        // Ordre : monter la derniere, descendre la premiere, sans effet en bout de liste.
        self::assertSame([$one, $two, $three], $this->mediaIds());
        $this->client->request('POST', $this->mediaUrl($three, 'up'), ['_token' => $token]);
        self::assertSame([$one, $three, $two], $this->mediaIds());
        $this->client->request('POST', $this->mediaUrl($one, 'down'), ['_token' => $token]);
        self::assertSame([$three, $one, $two], $this->mediaIds());
        $this->client->request('POST', $this->mediaUrl($three, 'up'), ['_token' => $token]);
        self::assertSame([$three, $one, $two], $this->mediaIds(), 'monter la premiere ne change rien');
        $page = $this->get('/fr/my-listings/'.$this->id.'/edit/media');
        self::assertSame($three, $page->filter('#media-list > li')->first()->attr('data-media'));

        // Suppression : la ligne et les fichiers disparaissent ; la principale supprimee est remplacee.
        $this->client->request('POST', $this->mediaUrl($three, 'delete'), ['_token' => $token]);
        self::assertResponseRedirects();
        self::assertStringContainsString($this->trans('wizard.media.done.delete'), $this->flashText($this->followAll()));
        self::assertSame([$one, $two], $this->mediaIds());
        self::assertSame($one, $this->primaryId(), 'la photo suivante devient principale');
        self::assertSame([0, 1], array_map('intval', $this->connection->fetchFirstColumn('SELECT position FROM listing_media WHERE listing_id = :l ORDER BY position', ['l' => $this->id])));
        self::assertSame(3, $this->auditCount('property.media.added'), 'chaque ajout est audite');
        self::assertSame(1, $this->auditCount('property.media.deleted'));
    }

    public function testAPhotoOfAnotherListingCanNotBeReachedThroughMyListing(): void
    {
        $this->uploadPhotos($this->id, [[ImageFixtures::jpeg(300, 200), 'a.jpg']]);
        $other = $this->draftFor(self::ALICE, null, ['photo' => true, 'price' => 111_000_000]);
        $foreign = (string) $this->connection->fetchOne('SELECT id FROM listing_media WHERE listing_id = :l', ['l' => $other]);
        $page = $this->get('/fr/my-listings/'.$this->id.'/edit/media');
        $token = $this->tokenIn($page, '#media-upload-form');

        foreach (['delete', 'primary'] as $action) {
            $this->client->request('POST', $this->mediaUrl($foreign, $action), ['_token' => $token]);
            self::assertResponseRedirects();
            self::assertStringContainsString($this->trans('property.media.not_found'), $this->flashText($this->followAll()), $action);
        }
        $this->client->request('POST', $this->mediaUrl($foreign, 'caption'), ['_token' => $token, 'caption' => 'pirate']);
        self::assertNull($this->cell('SELECT caption FROM listing_media WHERE id = :m', ['m' => $foreign]));
        self::assertSame(1, $this->mediaCount($other));
    }

    public function testPhotosAreFrozenOnceTheListingIsSubmitted(): void
    {
        $this->uploadPhotos($this->id, [[ImageFixtures::jpeg(300, 200), 'a.jpg']]);
        $page = $this->get('/fr/my-listings/'.$this->id.'/edit/media');
        $token = $this->tokenIn($page, '#media-upload-form');
        [$photo] = $this->mediaIds();
        $this->client->request('POST', '/fr/my-listings/'.$this->id.'/submit', ['_token' => $this->csrfToken('listing_submit_'.$this->id)]);
        self::assertSame('submitted', $this->statusOf($this->id));

        $this->get('/fr/my-listings/'.$this->id.'/edit/media');
        self::assertResponseRedirects('/fr/my-listings');
        $this->uploadPhotosWith($token, [[ImageFixtures::jpeg(300, 200), 'b.jpg']]);
        self::assertStringContainsString($this->trans('property.media.locked'), $this->flashText($this->followAll()));
        $this->client->request('POST', $this->mediaUrl($photo, 'delete'), ['_token' => $token]);
        self::assertStringContainsString($this->trans('property.media.locked'), $this->flashText($this->followAll()));
        self::assertSame([$photo], $this->mediaIds());
    }

    /**
     * @param list<array{0: string, 1: string}> $files
     */
    private function uploadPhotosWith(string $token, array $files): void
    {
        $this->uploadPhotos($this->id, $files, $token);
    }

    /**
     * @return list<string> identifiants des photos, dans l'ordre d'affichage
     */
    private function mediaIds(): array
    {
        return array_map('strval', $this->connection->fetchFirstColumn('SELECT id FROM listing_media WHERE listing_id = :l ORDER BY position', ['l' => $this->id]));
    }

    private function primaryId(): string
    {
        return (string) $this->connection->fetchOne('SELECT id FROM listing_media WHERE listing_id = :l AND is_primary', ['l' => $this->id]);
    }

    private function mediaUrl(string $mediaId, string $action): string
    {
        return '/fr/my-listings/'.$this->id.'/media/'.$mediaId.'/'.$action;
    }

    /**
     * @return list<string> fichiers presents dans le dossier de stockage de test
     */
    private function storedFiles(): array
    {
        if (!is_dir($this->mediaRoot)) {
            return [];
        }
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->mediaRoot, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }
}
