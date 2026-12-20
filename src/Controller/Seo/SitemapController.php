<?php

declare(strict_types=1);

namespace App\Controller\Seo;

use App\Property\Domain\Operation;
use App\Search\Application\SitemapEntry;
use App\Search\Application\SitemapPages;
use App\Search\Domain\SearchCriteria;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Sitemaps (L4-l) : un index (`/sitemap.xml`) puis un fichier par langue et par section (pages, cities, agencies, listings), 5 000 URL au plus
 * par fichier (parametre `app.seo.sitemap_page_size`). Toutes les URL sont ABSOLUES sur l'hote de confiance (SeoHost) et fabriquees par le routeur
 * a partir des memes elements que la balise canonique ; chaque URL porte ses alternates hreflang fr/ar/en + x-default (reciproques).
 * Seules les pages INDEXABLES y figurent : annonces publiees non expirees (SitemapPages / PublicListingPredicate), villes et types ayant des
 * annonces, agences au profil active avec annonces. Jamais de brouillon, d'annonce expiree, suspendue ou reservee, ni de page privee.
 * `lastmod` = `updated_at` reel de l'annonce (omis quand aucune date fiable n'existe). Cache : public, 1 h (aucun nonce dans du XML).
 */
#[AsController]
final class SitemapController
{
    private const SECTIONS = ['pages', 'cities', 'agencies', 'listings'];
    private const NAMESPACE_SITEMAP = 'http://www.sitemaps.org/schemas/sitemap/0.9';
    private const NAMESPACE_XHTML = 'http://www.w3.org/1999/xhtml';

    public function __construct(
        private readonly SitemapPages $pages,
        private readonly SeoHost $host,
        private readonly UrlGeneratorInterface $urls,
        #[Autowire('%app.seo.sitemap_page_size%')]
        private readonly int $pageSize,
    ) {
    }

    #[Route('/sitemap.xml', name: 'seo_sitemap_index', methods: ['GET'])]
    public function index(): Response
    {
        $counts = [
            'pages' => iterator_count($this->pages->catalogPages()) + 1,
            'cities' => iterator_count($this->pages->cityPages()),
            'agencies' => iterator_count($this->pages->agencyPages()),
            'listings' => $this->pages->listingCount(),
        ];

        $xml = $this->open('sitemapindex', false);
        foreach (SeoHeadBuilder::LOCALES as $locale) {
            foreach (self::SECTIONS as $section) {
                // La page 1 de la section `pages` existe toujours (accueil) ; les autres sections n'ont de fichier que si elles ont des URL.
                $fileCount = max('pages' === $section ? 1 : 0, (int) ceil($counts[$section] / $this->pageSize));
                for ($page = 1; $page <= $fileCount; ++$page) {
                    $xml->startElement('sitemap');
                    $xml->writeElement('loc', $this->host->absolute($this->urls->generate('seo_sitemap', ['_locale' => $locale, 'section' => $section, 'page' => $page])));
                    $xml->endElement();
                }
            }
        }

        return $this->close($xml);
    }

    #[Route('/sitemap/{_locale}/{section}-{page}.xml', name: 'seo_sitemap', requirements: ['_locale' => 'fr|ar|en', 'section' => 'pages|cities|agencies|listings', 'page' => '[1-9][0-9]{0,3}'], methods: ['GET'])]
    public function section(string $_locale, string $section, int $page): Response
    {
        $entries = match ($section) {
            'pages' => $this->homeThen($this->pages->catalogPages()),
            'cities' => $this->pages->cityPages(),
            'agencies' => $this->pages->agencyPages(),
            default => $this->pages->listings($page, $this->pageSize),
        };
        // `listings` est deja pagine par la requete ; les autres sections sont decoupees ici (petits jeux : villes, types, agences).
        if ('listings' !== $section) {
            $entries = $this->slice($entries, $page);
        }

        $xml = $this->open('urlset', true);
        $written = 0;
        foreach ($entries as $entry) {
            $this->writeUrl($xml, $entry, $_locale);
            ++$written;
        }
        // Une page au-dela de la derniere n'existe pas ; la page 1 existe toujours (fichier eventuellement vide mais valide).
        if (0 === $written && $page > 1) {
            throw new NotFoundHttpException();
        }

        return $this->close($xml);
    }

    /**
     * @param iterable<SitemapEntry> $entries
     *
     * @return \Generator<int, SitemapEntry|null>
     */
    private function homeThen(iterable $entries): \Generator
    {
        // null = l'accueil (aucun SitemapEntry : il n'a pas de date de modification fiable).
        yield null;
        yield from $entries;
    }

    /**
     * @param iterable<SitemapEntry|null> $entries
     *
     * @return \Generator<int, SitemapEntry|null>
     */
    private function slice(iterable $entries, int $page): \Generator
    {
        $from = ($page - 1) * $this->pageSize;
        $index = 0;
        foreach ($entries as $entry) {
            if ($index >= $from + $this->pageSize) {
                return;
            }
            if ($index >= $from) {
                yield $entry;
            }
            ++$index;
        }
    }

    private function writeUrl(\XMLWriter $xml, ?SitemapEntry $entry, string $locale): void
    {
        $xml->startElement('url');
        $xml->writeElement('loc', $this->host->absolute($this->path($entry, $locale)));
        if (null !== $entry?->lastModified) {
            $xml->writeElement('lastmod', $entry->lastModified->format(\DATE_ATOM));
        }
        foreach (SeoHeadBuilder::LOCALES as $alternate) {
            $this->writeAlternate($xml, $alternate, $this->path($entry, $alternate));
        }
        $this->writeAlternate($xml, 'x-default', $this->path($entry, SeoHeadBuilder::DEFAULT_LOCALE));
        $xml->endElement();
    }

    private function writeAlternate(\XMLWriter $xml, string $hreflang, string $path): void
    {
        $xml->startElement('xhtml:link');
        $xml->writeAttribute('rel', 'alternate');
        $xml->writeAttribute('hreflang', $hreflang);
        $xml->writeAttribute('href', $this->host->absolute($path));
        $xml->endElement();
    }

    /** Chemin (avec requete canonique pour le catalogue) de l'entree dans une langue : le meme que celui de la balise canonique de la page. */
    private function path(?SitemapEntry $entry, string $locale): string
    {
        $params = ['_locale' => $locale];
        if (null === $entry) {
            return $this->urls->generate('app_home', $params);
        }

        return match ($entry->kind) {
            SitemapEntry::CATALOG_OPERATION, SitemapEntry::CATALOG_TYPE => $this->catalogPath($entry, $locale),
            SitemapEntry::CITY => $this->urls->generate('public_city_show', $params + ['code' => $entry->key]),
            SitemapEntry::CITY_TYPE => $this->urls->generate('public_city_type_show', $params + ['code' => $entry->key, 'type' => (string) $entry->second]),
            SitemapEntry::AGENCY => $this->urls->generate('public_agency_show', $params + ['slug' => $entry->key]),
            default => $this->urls->generate('public_listing_show', $params + ['key' => $entry->key]),
        };
    }

    private function catalogPath(SitemapEntry $entry, string $locale): string
    {
        $criteria = new SearchCriteria(operation: 'rent' === $entry->key ? Operation::Rent : Operation::Sale, type: $entry->second);

        return $this->urls->generate('public_catalog', ['_locale' => $locale]).'?'.$criteria->canonicalQueryString();
    }

    private function open(string $root, bool $withAlternates): \XMLWriter
    {
        $xml = new \XMLWriter();
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElement($root);
        $xml->writeAttribute('xmlns', self::NAMESPACE_SITEMAP);
        if ($withAlternates) {
            $xml->writeAttribute('xmlns:xhtml', self::NAMESPACE_XHTML);
        }

        return $xml;
    }

    private function close(\XMLWriter $xml): Response
    {
        $xml->endElement();
        $xml->endDocument();

        $response = new Response($xml->outputMemory(), Response::HTTP_OK, ['Content-Type' => 'application/xml; charset=UTF-8']);
        $response->headers->set('Cache-Control', 'public, max-age=3600');
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        return $response;
    }
}
