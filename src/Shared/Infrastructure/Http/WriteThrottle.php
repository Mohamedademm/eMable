<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http;

use App\Shared\Infrastructure\Audit\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Limiteurs d'ECRITURE (sliding window, L3-n) : creation/duplication de brouillon, envoi et suppression de photos,
 * actions de cycle de vie du proprietaire. Chaque quota est compte PAR UTILISATEUR et PAR ADRESSE IP (plusieurs comptes
 * depuis une meme source ne contournent pas la limite ; le quota par adresse est plus large : adresse partagee). Un
 * depassement leve une 429 portant l'en-tete Retry-After (secondes, au moins 1) ; il est audite UNE fois par fenetre et
 * par (portee, quota) : jamais une ligne par requete bloquee. L'adresse n'est jamais ecrite dans l'audit.
 *
 * A appeler APRES les controles d'acces (CSRF, Voter) et AVANT tout travail : un refus ne laisse rien d'ecrit.
 * Hors requete HTTP (console), seul le quota par utilisateur s'applique.
 */
final class WriteThrottle
{
    public function __construct(
        private readonly RateLimiterFactoryInterface $draftWriteLimiter,
        private readonly RateLimiterFactoryInterface $draftWriteIpLimiter,
        private readonly RateLimiterFactoryInterface $photoUploadLimiter,
        private readonly RateLimiterFactoryInterface $photoUploadIpLimiter,
        private readonly RateLimiterFactoryInterface $photoDeleteLimiter,
        private readonly RateLimiterFactoryInterface $photoDeleteIpLimiter,
        private readonly RateLimiterFactoryInterface $ownerLifecycleLimiter,
        private readonly RateLimiterFactoryInterface $ownerLifecycleIpLimiter,
        private readonly RateLimiterFactoryInterface $writeThrottleAuditLimiter,
        private readonly AuditLogger $audit,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
        private readonly RequestStack $requests,
    ) {
    }

    /**
     * @param int $tokens jetons consommes (au moins 1, au plus la limite du quota)
     *
     * @throws TooManyRequestsHttpException quota depasse (429 + Retry-After)
     */
    public function consume(WriteQuota $quota, Uuid $userId, int $tokens = 1): void
    {
        [$userFactory, $ipFactory] = match ($quota) {
            WriteQuota::Draft => [$this->draftWriteLimiter, $this->draftWriteIpLimiter],
            WriteQuota::PhotoUpload => [$this->photoUploadLimiter, $this->photoUploadIpLimiter],
            WriteQuota::PhotoDelete => [$this->photoDeleteLimiter, $this->photoDeleteIpLimiter],
            WriteQuota::Lifecycle => [$this->ownerLifecycleLimiter, $this->ownerLifecycleIpLimiter],
        };
        $tokens = max(1, $tokens);

        // Les deux compteurs sont toujours entames (un refus par l'un ne dispense pas l'autre) ; le plus long delai l'emporte.
        $scopes = ['user' => [$userFactory, 'user-'.$userId->toRfc4122()]];
        $ip = $this->requests->getCurrentRequest()?->getClientIp();
        if (null !== $ip && '' !== $ip) {
            $scopes['ip'] = [$ipFactory, 'ip-'.substr(hash('sha256', $ip), 0, 32)];
        }

        $refused = null;
        $refusedScope = '';
        $refusedKey = '';
        foreach ($scopes as $scope => [$factory, $key]) {
            $limit = $factory->create($key)->consume($tokens);
            if (!$limit->isAccepted() && (null === $refused || $limit->getRetryAfter() > $refused->getRetryAfter())) {
                $refused = $limit;
                $refusedScope = $scope;
                $refusedKey = $key;
            }
        }
        if (null === $refused) {
            return;
        }

        $this->auditOncePerWindow($quota, $userId, $refusedKey, $refusedScope, $refused->getLimit());

        $retryAfter = max(1, $refused->getRetryAfter()->getTimestamp() - $this->clock->now()->getTimestamp());

        throw new TooManyRequestsHttpException($retryAfter, 'Too many write requests.');
    }

    private function auditOncePerWindow(WriteQuota $quota, Uuid $userId, string $key, string $scope, int $limit): void
    {
        if (!$this->writeThrottleAuditLimiter->create($quota->value.'-'.$key)->consume()->isAccepted()) {
            return;
        }

        try {
            $this->audit->record('shared.write.throttled', $userId, null, 'user', $userId->toRfc4122(), ['quota' => $quota->value, 'scope' => $scope, 'limit' => $limit]);
            $this->entityManager->flush();
        } catch (\Throwable) {
            // L'audit d'un refus ne doit jamais transformer un 429 en 500.
        }
    }
}
