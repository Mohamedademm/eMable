<?php

declare(strict_types=1);

namespace App\Search\Infrastructure;

use App\Shared\Infrastructure\Audit\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Limiteurs de lecture publique (L4-n, sliding window, PAR ADRESSE IP). Un depassement leve une 429 portant Retry-After (secondes, au moins 1)
 * et est audite EN AGREGAT : une seule ligne par quota et par fenetre de 10 minutes, jamais une ligne par requete bloquee.
 * Aucun blocage par User-Agent (falsifiable), ni CAPTCHA, ni empreinte de navigateur (vie privee). L'adresse vient de Request::getClientIp(),
 * donc de trusted_proxies : un en-tete X-Forwarded-For forge n'est pas pris en compte hors proxy de confiance. L'adresse n'est jamais
 * conservee dans la cle (empreinte SHA-256 tronquee).
 *
 * A appeler AVANT tout travail de recherche : un refus ne touche pas la base de donnees (hors la ligne d'audit agregee).
 */
final class SearchRateLimiter
{
    public function __construct(
        private readonly RateLimiterFactoryInterface $searchCatalogLimiter,
        private readonly RateLimiterFactoryInterface $searchTextLimiter,
        private readonly RateLimiterFactoryInterface $searchReferenceLimiter,
        private readonly RateLimiterFactoryInterface $searchMapLimiter,
        private readonly RateLimiterFactoryInterface $searchSuggestLimiter,
        private readonly RateLimiterFactoryInterface $searchThrottleAuditLimiter,
        private readonly AuditLogger $audit,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @throws TooManyRequestsHttpException quota depasse (429 + Retry-After)
     */
    public function consume(SearchQuota $quota, Request $request): void
    {
        $ip = $request->getClientIp();
        $key = 'ip-'.substr(hash('sha256', $ip ?? 'unknown'), 0, 32);

        $factory = match ($quota) {
            SearchQuota::Catalog => $this->searchCatalogLimiter,
            SearchQuota::Text => $this->searchTextLimiter,
            SearchQuota::Reference => $this->searchReferenceLimiter,
            SearchQuota::Map => $this->searchMapLimiter,
            SearchQuota::Suggest => $this->searchSuggestLimiter,
        };
        $limit = $factory->create($key)->consume();

        if ($limit->isAccepted()) {
            return;
        }

        $this->auditOncePerWindow($quota, $limit->getLimit());

        throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - $this->clock->now()->getTimestamp()), 'Too many search requests.');
    }

    private function auditOncePerWindow(SearchQuota $quota, int $limit): void
    {
        if (!$this->searchThrottleAuditLimiter->create($quota->value)->consume()->isAccepted()) {
            return;
        }

        try {
            $this->audit->record('search.throttled', null, null, 'search', $quota->value, ['quota' => $quota->value, 'limit' => $limit]);
            $this->entityManager->flush();
        } catch (\Throwable) {
            // L'audit d'un refus ne doit jamais transformer un 429 en 500.
        }
    }
}
