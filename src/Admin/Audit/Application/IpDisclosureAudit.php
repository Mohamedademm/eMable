<?php

declare(strict_types=1);

namespace App\Admin\Audit\Application;

use App\Shared\Infrastructure\Audit\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Consulter des adresses IP du journal est lui-meme un acces sensible : une ligne agregee `admin.audit.consulted`
 * est inscrite quand des IP sont AFFICHEES, au plus une par session et par fenetre (WINDOW_SECONDS), pour ne pas saturer
 * le journal append-only a chaque page ou rafraichissement. Le contexte ne contient ni filtre, ni IP, ni curseur.
 */
final class IpDisclosureAudit
{
    public const ACTION = 'admin.audit.consulted';
    public const WINDOW_SECONDS = 900;

    private const SESSION_KEY = 'audit.ip_disclosure_logged_at';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @return bool true si une ligne a ete inscrite (fenetre ecoulee ou premiere consultation de la session)
     */
    public function recordDisplay(Uuid $actorId, ?SessionInterface $session, int $entryCount): bool
    {
        $now = $this->clock->now();
        if ($session instanceof SessionInterface) {
            $last = $session->get(self::SESSION_KEY);
            if (\is_int($last) && $now->getTimestamp() - $last >= 0 && $now->getTimestamp() - $last < self::WINDOW_SECONDS) {
                return false;
            }
            $session->set(self::SESSION_KEY, $now->getTimestamp());
        }

        $this->audit->record(self::ACTION, $actorId, subjectType: 'user', subjectId: $actorId->toRfc4122(), context: [
            'ip_displayed' => true,
            'entries' => $entryCount,
            'window_seconds' => self::WINDOW_SECONDS,
        ]);
        $this->entityManager->flush();

        return true;
    }
}
