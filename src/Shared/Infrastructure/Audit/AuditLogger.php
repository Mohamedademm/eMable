<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Audit;

use App\Shared\Domain\Audit\AuditLog;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Uid\Uuid;

/**
 * Ecrit une ligne d'audit dans la MEME transaction que l'action (L1-c) :
 * persist() sans flush() ; c'est le flush() de l'action qui enregistre les deux,
 * ou aucun des deux.
 *
 * Le contexte est expurge : toute cle evoquant un secret est masquee.
 */
final class AuditLogger
{
    public const REDACTED = '[redacted]';

    private const SENSITIVE_KEY = '/pass|secret|token|code|otp|totp|hash|key|cookie|authorization/i';
    private const ACTION_PATTERN = '/^[a-z][a-z0-9_]*(\.[a-z0-9_]+)+$/D';
    private const MAX_DEPTH = 5;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
        private readonly RequestStack $requestStack,
    ) {
    }

    /**
     * @param string               $action  identifiant stable "module.objet.verbe" (ex. "identity.member.removed")
     * @param array<string, mixed> $context donnees non sensibles utiles a l'enquete
     */
    public function record(
        string $action,
        ?Uuid $actorId = null,
        ?Uuid $organizationId = null,
        ?string $subjectType = null,
        ?string $subjectId = null,
        array $context = [],
    ): AuditLog {
        if (1 !== preg_match(self::ACTION_PATTERN, $action) || \strlen($action) > 100) {
            throw new \InvalidArgumentException(\sprintf('Invalid audit action "%s".', $action));
        }

        $entry = new AuditLog(
            $action,
            $this->clock->now(),
            $actorId,
            $organizationId,
            null !== $subjectType ? mb_substr($subjectType, 0, 100) : null,
            null !== $subjectId ? mb_substr($subjectId, 0, 64) : null,
            self::redact($context),
            $this->requestStack->getMainRequest()?->getClientIp(),
        );

        $this->entityManager->persist($entry);

        return $entry;
    }

    /**
     * @param array<mixed> $context
     *
     * @return array<string, mixed>
     */
    public static function redact(array $context, int $depth = 0): array
    {
        $clean = [];
        foreach ($context as $key => $value) {
            $key = (string) $key;
            if (1 === preg_match(self::SENSITIVE_KEY, $key)) {
                $clean[$key] = self::REDACTED;
            } elseif (\is_array($value)) {
                $clean[$key] = $depth < self::MAX_DEPTH ? self::redact($value, $depth + 1) : self::REDACTED;
            } elseif (null === $value || \is_scalar($value)) {
                $clean[$key] = $value;
            } elseif ($value instanceof \Stringable) {
                $clean[$key] = (string) $value;
            } else {
                $clean[$key] = get_debug_type($value);
            }
        }

        return $clean;
    }
}
