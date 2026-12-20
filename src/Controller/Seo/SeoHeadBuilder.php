<?php

declare(strict_types=1);

namespace App\Controller\Seo;

use App\Identity\Application\OrganizationProfileView;
use App\Property\Domain\Operation;
use App\Property\Domain\PriceMode;
use App\Property\Domain\RentPeriod;
use App\Search\Domain\CityStatistics;
use App\Search\Domain\PublicListingView;
use App\Search\Domain\PublicStatus;
use App\Search\Domain\SearchCriteria;
use App\Search\Domain\SearchResult;
use App\Shared\Domain\Money\Money;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Extension\RuntimeExtensionInterface;

/**
 * Calcule la tete SEO d'une page publique a partir de sa ROUTE et des objets que son gabarit a deja (L4-l, L4-m) : canonique absolue sur
 * l'hote de confiance (SeoHost), hreflang fr/ar/en + x-default (reciproques : memes URL calculees pour chaque langue), robots, Open Graph,
 * Twitter, JSON-LD. Les routes inconnues (compte, administration, connexion, erreurs...) ne produisent rien : leurs gabarits portent leur
 * propre `noindex` et RobotsTagSubscriber ajoute l'en-tete X-Robots-Tag.
 *
 * Vie privee (L4-c) : le JSON-LD et l'Open Graph ne lisent QUE les DTO publics (PublicListingView) : pas de contact, pas d'adresse, localisation =
 * zone arrondie a 0,01 degre (GeoCircle). Les valeurs absentes sont omises (SeoJsonLd::prune).
 */
final class SeoHeadBuilder implements RuntimeExtensionInterface
{
    public const LOCALES = ['fr', 'ar', 'en'];
    public const DEFAULT_LOCALE = 'fr';
    private const OG_LOCALES = ['fr' => 'fr_FR', 'ar' => 'ar_AR', 'en' => 'en_US'];
    private const SITE_NAME = 'eMable';
    private const UNIT_CODES = [RentPeriod::Day->value => 'DAY', RentPeriod::Month->value => 'MON', RentPeriod::Year->value => 'ANN'];

    public function __construct(
        private readonly RequestStack $requests,
        private readonly UrlGeneratorInterface $urls,
        private readonly SeoHost $host,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * Point d'entree Twig `seo_head(page_meta)` (voir SeoHeadExtension) : `page_meta` est le Markup du `block meta` de la page.
     *
     * @param array<string, mixed> $context
     */
    public function head(array $context, string|\Stringable $pageMeta = ''): ?SeoHead
    {
        return $this->build($context, (string) $pageMeta);
    }

    /**
     * @param array<string, mixed> $context  variables du gabarit de la page (criteria, result, listing, agency, city, indexable...)
     * @param string               $pageMeta contenu deja produit par `block meta` de la page : si elle porte sa propre balise robots, on ne la double pas
     */
    public function build(array $context, string $pageMeta = ''): ?SeoHead
    {
        $request = $this->requests->getMainRequest();
        if (null === $request) {
            return null;
        }
        $route = $request->attributes->get('_route');
        $locale = \in_array($request->getLocale(), self::LOCALES, true) ? $request->getLocale() : self::DEFAULT_LOCALE;
        $attributes = $request->attributes;

        $head = match ($route) {
            'app_home' => $this->home($locale),
            'public_catalog' => $this->catalog($locale, $context['criteria'] ?? null, $context['result'] ?? null),
            'public_city_show', 'public_city_type_show' => $this->city($locale, $attributes->get('code'), $attributes->get('type'), $context),
            'public_agency_show' => $this->agency($locale, $context['agency'] ?? null, (bool) ($context['indexable'] ?? false)),
            'public_listing_show' => $this->listing($locale, $context['listing'] ?? null, $context['agencySlug'] ?? null),
            default => null,
        };
        if (null === $head) {
            return null;
        }

        // La page a deja sa propre balise robots (gabarits 4.A/4.B) : une seule balise, jamais deux.
        if (null !== $head->robots && 1 === preg_match('/name\s*=\s*["\']?robots/i', $pageMeta)) {
            $head = new SeoHead(null, $head->canonical, $head->alternates, $head->meta, $head->jsonLd);
        }

        return $head;
    }

    private function home(string $locale): SeoHead
    {
        $url = $this->url('app_home', $locale);

        return new SeoHead(
            null,
            $url,
            $this->alternates('app_home', []),
            $this->social($locale, $this->translator->trans('meta.title'), $this->translator->trans('meta.description'), $url),
            [SeoJsonLd::encode(['@context' => 'https://schema.org', '@type' => 'WebSite', 'name' => self::SITE_NAME, 'url' => $url, 'inLanguage' => $locale])],
        );
    }

    private function catalog(string $locale, mixed $criteria, mixed $result): ?SeoHead
    {
        if (!$criteria instanceof SearchCriteria) {
            return null;
        }
        // Base propre la plus proche (L4-m) : tout filtre, tri, `q`, `view`, `bbox` et toute page > 1 pointent vers elle.
        $query = $criteria->cleanBase()->canonicalQuery();
        $indexable = $criteria->isIndexable() && !($result instanceof SearchResult && $result->isEmpty());

        return new SeoHead(
            $indexable ? null : 'noindex,follow',
            $this->url('public_catalog', $locale, [], $query),
            $indexable ? $this->alternates('public_catalog', [], $query) : [],
        );
    }

    /**
     * @param array<string, mixed> $context
     */
    private function city(string $locale, mixed $code, mixed $type, array $context): ?SeoHead
    {
        $city = $context['city'] ?? null;
        if (!$city instanceof CityStatistics || !\is_string($code)) {
            return null;
        }
        $route = \is_string($type) ? 'public_city_type_show' : 'public_city_show';
        $params = \is_string($type) ? ['code' => $code, 'type' => $type] : ['code' => $code];
        $indexable = (bool) ($context['indexable'] ?? false);
        $typeName = \is_string($context['typeName'] ?? null) ? $context['typeName'] : null;

        $crumbs = [[$this->translator->trans('nav.home'), $this->url('app_home', $locale)]];
        $crumbs[] = [$city->cityName, $this->url('public_city_show', $locale, ['code' => $code])];
        if (null !== $typeName) {
            $crumbs[] = [$typeName, $this->url($route, $locale, $params)];
        }

        return new SeoHead(
            $indexable ? null : 'noindex,follow',
            $this->url($route, $locale, $params),
            $indexable ? $this->alternates($route, $params) : [],
            [],
            [SeoJsonLd::encode($this->breadcrumb($crumbs))],
        );
    }

    private function agency(string $locale, mixed $agency, bool $indexable): ?SeoHead
    {
        if (!$agency instanceof OrganizationProfileView) {
            return null;
        }
        $params = ['slug' => $agency->slug];
        $url = $this->url('public_agency_show', $locale, $params);
        $logo = $agency->hasLogo ? $this->host->absolute($this->urls->generate('public_agency_logo', $params)) : null;

        return new SeoHead(
            $indexable ? null : 'noindex,follow',
            $url,
            $indexable ? $this->alternates('public_agency_show', $params) : [],
            $this->social($locale, $agency->name, $agency->description ?? $agency->name, $url, $logo, $agency->name),
            [
                SeoJsonLd::encode([
                    '@context' => 'https://schema.org',
                    '@type' => 'Organization',
                    'name' => $agency->name,
                    'url' => $url,
                    'logo' => $logo,
                    'description' => self::excerpt($agency->description, 300),
                    'areaServed' => $agency->areas,
                ]),
                SeoJsonLd::encode($this->breadcrumb([[$this->translator->trans('nav.home'), $this->url('app_home', $locale)], [$agency->name, $url]])),
            ],
        );
    }

    private function listing(string $locale, mixed $listing, mixed $agencySlug): ?SeoHead
    {
        // 410 / 404 : aucune fiche, donc ni canonique, ni Open Graph, ni JSON-LD (leurs gabarits portent `noindex`).
        if (!$listing instanceof PublicListingView) {
            return null;
        }
        $params = ['key' => $listing->urlKey];
        $url = $this->url('public_listing_show', $locale, $params);
        // Une annonce reservee reste consultable mais n'est ni dans la recherche ni dans le sitemap : noindex,follow, coherent avec eux.
        $indexable = PublicStatus::Available === $listing->status;

        $images = [];
        foreach ($listing->photos as $photo) {
            $images[] = $this->host->absolute($this->urls->generate('property_media', ['id' => $photo->id, 'variant' => 'large']));
        }
        $primary = null;
        foreach ($listing->photos as $photo) {
            if ($photo->primary) {
                $primary = $photo;
                break;
            }
        }
        $primary ??= $listing->photos[0] ?? null;
        // L'image sociale est TOUJOURS la variante `large` (jamais l'original) de la photo principale de CETTE annonce visible.
        $image = null === $primary ? null : $this->host->absolute($this->urls->generate('property_media', ['id' => $primary->id, 'variant' => 'large']));

        $place = array_values(array_filter([$listing->districtName, $listing->cityName]));
        $crumbs = [
            [$this->translator->trans('nav.home'), $this->url('app_home', $locale)],
            [$this->translator->trans('public.catalog.title'), $this->url('public_catalog', $locale)],
            [$listing->cityName, $this->url('public_city_show', $locale, ['code' => $listing->cityCode])],
            [$listing->title, $url],
        ];

        return new SeoHead(
            $indexable ? null : 'noindex,follow',
            $url,
            $indexable ? $this->alternates('public_listing_show', $params) : [],
            $this->social($locale, $listing->title, $listing->description, $url, $image, $primary?->caption),
            [
                SeoJsonLd::encode([
                    '@context' => 'https://schema.org',
                    '@type' => 'RealEstateListing',
                    'url' => $url,
                    'name' => $listing->title,
                    'description' => self::excerpt($listing->description, 500),
                    'datePosted' => $listing->publishedAt->format(\DATE_ATOM),
                    'dateModified' => $listing->updatedAt->format(\DATE_ATOM),
                    'image' => \array_slice($images, 0, 6),
                    'offers' => $this->offer($listing, $url, \is_string($agencySlug) ? $this->host->absolute($this->path('public_agency_show', $locale, ['slug' => $agencySlug])) : null),
                    'contentLocation' => [
                        '@type' => 'Place',
                        'name' => implode(', ', $place),
                        'address' => [
                            '@type' => 'PostalAddress',
                            'addressLocality' => $listing->cityName,
                            'addressRegion' => $listing->regionName,
                            'addressCountry' => 'TN',
                        ],
                        // Zone arrondie a 0,01 degre (L4-c), jamais un point : le DTO ne porte rien de plus precis.
                        'geo' => null === $listing->location ? null : [
                            '@type' => 'GeoCircle',
                            'geoMidpoint' => ['@type' => 'GeoCoordinates', 'latitude' => $listing->location->latitude, 'longitude' => $listing->location->longitude],
                            'geoRadius' => $listing->location->radiusMeters,
                        ],
                    ],
                ]),
                SeoJsonLd::encode($this->breadcrumb($crumbs)),
            ],
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function offer(PublicListingView $listing, string $url, ?string $sellerUrl): ?array
    {
        $price = $listing->price;
        if (PriceMode::OnRequest === $price->mode) {
            return null;
        }
        $amount = null === $price->money ? '0' : self::decimal($price->money);
        $currency = $price->money?->currency;
        $function = Operation::Rent === $listing->operation ? 'http://purl.org/goodrelations/v1#LeaseOut' : 'http://purl.org/goodrelations/v1#Sell';
        $specification = null;
        if (null !== $price->period) {
            $specification = ['@type' => 'UnitPriceSpecification', 'price' => $amount, 'priceCurrency' => $currency, 'unitCode' => self::UNIT_CODES[$price->period->value]];
        }

        return [
            '@type' => 'Offer',
            'url' => $url,
            'price' => $amount,
            'priceCurrency' => $currency,
            'businessFunction' => $function,
            'priceSpecification' => $specification,
            // Reservee : on n'affirme rien sur la disponibilite (aucune valeur schema.org ne dit « reserve »).
            'availability' => PublicStatus::Available === $listing->status ? 'https://schema.org/InStock' : null,
            'seller' => null === $listing->agencyName ? null : ['@type' => 'Organization', 'name' => $listing->agencyName, 'url' => $sellerUrl],
        ];
    }

    /**
     * @param list<array{0: string, 1: string}> $crumbs [nom, url absolue]
     *
     * @return array<string, mixed>
     */
    private function breadcrumb(array $crumbs): array
    {
        $items = [];
        foreach ($crumbs as $index => [$name, $url]) {
            $items[] = ['@type' => 'ListItem', 'position' => $index + 1, 'name' => $name, 'item' => $url];
        }

        return ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $items];
    }

    /**
     * Open Graph + Twitter. Texte tronque ; l'echappement HTML est fait par Twig a l'affichage (attributs).
     *
     * @return list<array{attribute: string, key: string, content: string}>
     */
    private function social(string $locale, string $title, string $description, string $url, ?string $image = null, ?string $imageAlt = null): array
    {
        $title = self::excerpt($title, 110) ?? self::SITE_NAME;
        $text = self::excerpt($description, 200);
        $tags = [
            ['property', 'og:site_name', self::SITE_NAME],
            ['property', 'og:type', 'website'],
            ['property', 'og:title', $title],
            ['property', 'og:description', $text],
            ['property', 'og:url', $url],
            ['property', 'og:locale', self::OG_LOCALES[$locale]],
        ];
        foreach (self::LOCALES as $other) {
            if ($other !== $locale) {
                $tags[] = ['property', 'og:locale:alternate', self::OG_LOCALES[$other]];
            }
        }
        $tags[] = ['property', 'og:image', $image];
        $tags[] = ['property', 'og:image:alt', null === $image ? null : self::excerpt($imageAlt, 110)];
        $tags[] = ['name', 'twitter:card', null === $image ? 'summary' : 'summary_large_image'];
        $tags[] = ['name', 'twitter:title', $title];
        $tags[] = ['name', 'twitter:description', $text];
        $tags[] = ['name', 'twitter:image', $image];

        $meta = [];
        foreach ($tags as [$attribute, $key, $content]) {
            if (null !== $content && '' !== $content) {
                $meta[] = ['attribute' => $attribute, 'key' => $key, 'content' => $content];
            }
        }

        return $meta;
    }

    /**
     * hreflang reciproques : l'ensemble est calcule A PARTIR DE LA MEME ROUTE ET DES MEMES PARAMETRES pour chaque langue, donc A -> B implique B -> A.
     *
     * @param array<string, string|int>          $params
     * @param array<string, string|list<string>> $query
     *
     * @return list<array{hreflang: string, href: string}>
     */
    private function alternates(string $route, array $params, array $query = []): array
    {
        $alternates = [];
        foreach (self::LOCALES as $locale) {
            $alternates[] = ['hreflang' => $locale, 'href' => $this->url($route, $locale, $params, $query)];
        }
        $alternates[] = ['hreflang' => 'x-default', 'href' => $this->url($route, self::DEFAULT_LOCALE, $params, $query)];

        return $alternates;
    }

    /**
     * URL absolue sur l'HOTE DE CONFIANCE ; le chemin vient du routeur (jamais de l'URL demandee, jamais de l'en-tete Host).
     *
     * @param array<string, string|int>          $params
     * @param array<string, string|list<string>> $query
     */
    private function url(string $route, string $locale, array $params = [], array $query = []): string
    {
        $path = $this->path($route, $locale, $params);
        if ([] !== $query) {
            $path .= '?'.http_build_query($query, '', '&', \PHP_QUERY_RFC3986);
        }

        return $this->host->absolute($path);
    }

    /**
     * @param array<string, string|int> $params
     */
    private function path(string $route, string $locale, array $params = []): string
    {
        return $this->urls->generate($route, ['_locale' => $locale] + $params, UrlGeneratorInterface::ABSOLUTE_PATH);
    }

    /** Montant decimal en chaine ("250000.000"), sans flottant : exact pour les millimes. */
    private static function decimal(Money $money): string
    {
        $digits = Money::FRACTION_DIGITS[$money->currency];
        if (0 === $digits) {
            return (string) $money->amount;
        }
        $factor = 10 ** $digits;
        $sign = $money->amount < 0 ? '-' : '';
        $abs = abs($money->amount);

        return \sprintf('%s%d.%0'.$digits.'d', $sign, intdiv($abs, $factor), $abs % $factor);
    }

    /** Texte sur une ligne, espaces normalises, tronque proprement avec une ellipse ; null si vide. */
    private static function excerpt(?string $text, int $max): ?string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) $text));
        if ('' === $text) {
            return null;
        }

        return mb_strlen($text) <= $max ? $text : rtrim(mb_substr($text, 0, $max - 1)).'…';
    }
}
