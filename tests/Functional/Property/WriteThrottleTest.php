<?php

declare(strict_types=1);

namespace App\Tests\Functional\Property;

use App\Shared\Infrastructure\Http\WriteQuota;
use App\Shared\Infrastructure\Http\WriteThrottle;
use App\Tests\Support\Media\ImageFixtures;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Limiteurs d'ecriture du parcours proprietaire (L3-n) : creation/duplication de brouillon, envoi et suppression de
 * photos. Les compteurs sont PAR UTILISATEUR ; un depassement = 429 + Retry-After, rien d'ecrit, audit en agregat.
 * (Le quota est entame par le service lui-meme, a la limite configuree : meme code que la requete reelle.).
 */
final class WriteThrottleTest extends PropertyWebTestCase
{
    public function testListingCreationIsLimitedPerUser(): void
    {
        $source = $this->draftFor(self::ALICE, null, ['price' => 120_000_000]);
        $bobSource = $this->draftFor(self::BOB, null, ['price' => 130_000_000]);
        $this->exhaust(self::ALICE, WriteQuota::Draft, 20);
        $before = $this->listingCount();
        $propertiesBefore = $this->propertyCount();

        $this->actAs(self::ALICE);
        $page = $this->get('/fr/my-listings');
        $token = $this->tokenIn($page, 'li[data-listing="'.$source.'"] form[action$="/duplicate"]');
        foreach ([1, 2] as $attempt) {
            $this->client->request('POST', '/fr/my-listings/'.$source.'/duplicate', ['_token' => $token]);
            self::assertSame(429, $this->httpStatus(), 'essai '.$attempt);
            $retry = $this->client->getResponse()->headers->get('Retry-After');
            self::assertNotNull($retry);
            self::assertMatchesRegularExpression('/^[1-9][0-9]*$/', $retry);
            self::assertLessThanOrEqual(3601, (int) $retry);
        }
        // Meme quota pour la creation par l'assistant (etape "Localisation").
        $this->client->request('POST', '/fr/my-listings/new/location?operation=sale&type=apartment', ['location_form' => ['city' => 'tunis-ville', '_token' => $this->csrfToken('wizard_location')]]);
        self::assertSame(429, $this->httpStatus(), 'creation par l\'assistant');
        self::assertNotNull($this->client->getResponse()->headers->get('Retry-After'));
        self::assertSame($before, $this->listingCount(), 'rien n\'est cree');
        self::assertSame($propertiesBefore, $this->propertyCount());
        // Audit en agregat : deux requetes bloquees, UNE ligne.
        self::assertSame(1, (int) $this->cell("SELECT COUNT(*) FROM audit_log WHERE action = 'shared.write.throttled' AND actor_id = :id", ['id' => $this->user(self::ALICE)->getId()->toRfc4122()]));

        // Un autre utilisateur n'est pas touche.
        $this->actAs(self::BOB);
        $page = $this->get('/fr/my-listings');
        $this->client->request('POST', '/fr/my-listings/'.$bobSource.'/duplicate', ['_token' => $this->tokenIn($page, 'li[data-listing="'.$bobSource.'"] form[action$="/duplicate"]')]);
        self::assertSame(302, $this->httpStatus());
        self::assertSame($before + 1, $this->listingCount());
    }

    public function testPhotoUploadsAreLimitedPerUser(): void
    {
        $id = $this->draftFor(self::ALICE, null, ['photo' => false, 'price' => 120_000_000]);
        $this->exhaust(self::ALICE, WriteQuota::PhotoUpload, 60);
        $this->actAs(self::ALICE);

        $this->uploadPhotos($id, [[ImageFixtures::jpeg(1400, 700), 'a.jpg']]);
        self::assertSame(429, $this->httpStatus());
        self::assertMatchesRegularExpression('/^[1-9][0-9]*$/', (string) $this->client->getResponse()->headers->get('Retry-After'));
        self::assertSame(0, $this->mediaCount($id), 'aucune photo n\'est traitee');
    }

    public function testPhotoDeletionsAreLimitedPerUser(): void
    {
        $id = $this->draftFor(self::ALICE, null, ['price' => 120_000_000]);
        $photo = (string) $this->cell('SELECT id FROM listing_media WHERE listing_id = :id', ['id' => $id]);
        $this->actAs(self::ALICE);
        $page = $this->get('/fr/my-listings/'.$id.'/edit/media');
        self::assertSame(200, $this->httpStatus());
        $token = $this->tokenIn($page, '#media-upload-form');

        $this->exhaust(self::ALICE, WriteQuota::PhotoDelete, 60);
        $this->client->request('POST', '/fr/my-listings/'.$id.'/media/'.$photo.'/delete', ['_token' => $token]);
        self::assertSame(429, $this->httpStatus());
        self::assertNotNull($this->client->getResponse()->headers->get('Retry-After'));
        self::assertSame(1, $this->mediaCount($id), 'la photo est toujours la');

        // Les autres gestes sur les photos (legende, ordre) ne consomment pas ce quota.
        $this->client->request('POST', '/fr/my-listings/'.$id.'/media/'.$photo.'/primary', ['_token' => $token]);
        self::assertSame(302, $this->httpStatus());
    }

    public function testDraftCreationIsLimitedPerIpAcrossUsers(): void
    {
        $source = $this->draftFor(self::BOB, null, ['price' => 130_000_000]);
        $ip = $this->freshIp();
        $this->exhaustIp(WriteQuota::Draft, $ip, 20, 60);
        $before = $this->listingCount();

        // Bob n'a consomme AUCUN jeton : seul le quota de l'adresse le refuse.
        $this->actAs(self::BOB);
        $page = $this->get('/fr/my-listings');
        $token = $this->tokenIn($page, 'li[data-listing="'.$source.'"] form[action$="/duplicate"]');
        $this->client->request('POST', '/fr/my-listings/'.$source.'/duplicate', ['_token' => $token], [], ['REMOTE_ADDR' => $ip]);
        self::assertSame(429, $this->httpStatus());
        self::assertMatchesRegularExpression('/^[1-9][0-9]*$/', (string) $this->client->getResponse()->headers->get('Retry-After'));
        self::assertSame($before, $this->listingCount(), 'rien n\'est cree');

        // Une autre adresse n'est pas touchee.
        $this->client->request('POST', '/fr/my-listings/'.$source.'/duplicate', ['_token' => $token], [], ['REMOTE_ADDR' => $this->freshIp()]);
        self::assertSame(302, $this->httpStatus());
        self::assertSame($before + 1, $this->listingCount());
    }

    public function testPhotoUploadsAreLimitedPerIpAcrossUsers(): void
    {
        $id = $this->draftFor(self::BOB, null, ['photo' => false, 'price' => 130_000_000]);
        $ip = $this->freshIp();
        $this->exhaustIp(WriteQuota::PhotoUpload, $ip, 60, 180);
        $this->actAs(self::BOB);
        $this->client->setServerParameter('REMOTE_ADDR', $ip);

        $this->uploadPhotos($id, [[ImageFixtures::jpeg(1400, 700), 'a.jpg']]);
        self::assertSame(429, $this->httpStatus());
        self::assertMatchesRegularExpression('/^[1-9][0-9]*$/', (string) $this->client->getResponse()->headers->get('Retry-After'));
        self::assertSame(0, $this->mediaCount($id), 'aucune photo n\'est traitee');
    }

    public function testOwnerLifecycleActionsAreLimitedPerUser(): void
    {
        $id = $this->draftFor(self::ALICE, null, ['price' => 120_000_000]);
        $this->exhaust(self::ALICE, WriteQuota::Lifecycle, 30);
        $this->actAs(self::ALICE);

        $this->client->request('POST', '/fr/my-listings/'.$id.'/submit', ['_token' => $this->csrfToken('listing_submit_'.$id)]);
        self::assertSame(429, $this->httpStatus());
        self::assertMatchesRegularExpression('/^[1-9][0-9]*$/', (string) $this->client->getResponse()->headers->get('Retry-After'));
        self::assertSame('draft', $this->statusOf($id), 'la soumission n\'a pas eu lieu');
        self::assertSame(1, (int) $this->cell("SELECT COUNT(*) FROM audit_log WHERE action = 'shared.write.throttled' AND actor_id = :id", ['id' => $this->user(self::ALICE)->getId()->toRfc4122()]));

        // Un autre utilisateur n'est pas touche.
        $bob = $this->draftFor(self::BOB, null, ['price' => 130_000_000]);
        $this->actAs(self::BOB);
        $this->client->request('POST', '/fr/my-listings/'.$bob.'/submit', ['_token' => $this->csrfToken('listing_submit_'.$bob)]);
        self::assertSame(302, $this->httpStatus());
        self::assertSame('submitted', $this->statusOf($bob));
    }

    public function testOwnerLifecycleActionsAreLimitedPerIpAcrossUsers(): void
    {
        $id = $this->draftFor(self::BOB, null, ['price' => 130_000_000]);
        $ip = $this->freshIp();
        $this->exhaustIp(WriteQuota::Lifecycle, $ip, 30, 90);
        $this->actAs(self::BOB);

        $this->client->request('POST', '/fr/my-listings/'.$id.'/submit', ['_token' => $this->csrfToken('listing_submit_'.$id)], [], ['REMOTE_ADDR' => $ip]);
        self::assertSame(429, $this->httpStatus());
        self::assertNotNull($this->client->getResponse()->headers->get('Retry-After'));
        self::assertSame('draft', $this->statusOf($id));
    }

    /**
     * Epuise le quota d'une ADRESSE avec des utilisateurs distincts (chacun reste sous son propre quota).
     */
    private function exhaustIp(WriteQuota $quota, string $ip, int $userLimit, int $ipLimit): void
    {
        $stack = $this->service('request_stack');
        self::assertInstanceOf(RequestStack::class, $stack);
        $stack->push(Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => $ip]));
        try {
            $throttle = $this->service(WriteThrottle::class);
            self::assertInstanceOf(WriteThrottle::class, $throttle);
            for ($i = 0; $i * $userLimit < $ipLimit; ++$i) {
                $user = $this->createUser('ip-'.$quota->value.$i.'@example.test');
                $throttle->consume($quota, $user->getId(), $userLimit);
            }
        } finally {
            $stack->pop();
        }
    }

    /** Adresse neuve (documentation IPv6) : les compteurs survivent entre deux executions dans le cache de test. */
    private function freshIp(): string
    {
        return \sprintf('2001:db8::%x:%x', random_int(1, 0xFFFF), random_int(1, 0xFFFF));
    }

    private function exhaust(string $email, WriteQuota $quota, int $limit): void
    {
        // Service prive : lu dans le conteneur de test (non inline car utilise par trois controleurs).
        $throttle = $this->service(WriteThrottle::class);
        self::assertInstanceOf(WriteThrottle::class, $throttle);
        $user = $this->user($email);
        for ($i = 0; $i < $limit; ++$i) {
            $throttle->consume($quota, $user->getId());
        }
    }

    private function service(string $id): object
    {
        return static::getContainer()->get($id);
    }
}
