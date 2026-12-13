<?php

declare(strict_types=1);

namespace App\Admin\Audit\Application;

use App\Shared\Domain\Audit\AuditLog;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bridge\Doctrine\Types\UuidType;

/**
 * Lecture SEULE du journal d'audit (L3-k) : aucune ecriture, aucune suppression, aucun export. Pagination par curseur
 * (plus recent d'abord ; date puis identifiant UUIDv7, ordre total stable) : le cout d'une page ne depend pas de sa
 * profondeur. Seule requete sur AuditLog hors de l'ecriture par AuditLogger.
 */
final class AuditReader
{
    public const PAGE_SIZE = 50;
    private const CONTEXT_MAX = 2000;
    private const FAILURE_SUFFIXES = ['failed', 'refused', 'blocked', 'denied', 'throttled'];

    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public function page(AuditFilter $filter, ?AuditCursor $cursor, bool $includeIp, int $limit = self::PAGE_SIZE): AuditPage
    {
        $limit = max(1, min(200, $limit));

        $qb = $this->entityManager->createQueryBuilder()->select('a')->from(AuditLog::class, 'a');
        $this->applyFilter($qb, $filter);

        if (null !== $cursor) {
            $qb->andWhere('a.occurredAt < :cursor_at OR (a.occurredAt = :cursor_at AND a.id < :cursor_id)')
                ->setParameter('cursor_at', $cursor->occurredAt, Types::DATETIMETZ_IMMUTABLE)
                ->setParameter('cursor_id', $cursor->id, UuidType::NAME);
        }

        /** @var list<AuditLog> $rows */
        $rows = $qb->orderBy('a.occurredAt', 'DESC')->addOrderBy('a.id', 'DESC')->setMaxResults($limit + 1)->getQuery()->getResult();

        $next = null;
        if (\count($rows) > $limit) {
            $rows = \array_slice($rows, 0, $limit);
            $last = $rows[$limit - 1];
            $next = (new AuditCursor($last->getOccurredAt(), $last->getId()))->encode();
        }

        return new AuditPage(array_map(fn (AuditLog $row): AuditEntryView => $this->view($row, $includeIp), $rows), $next);
    }

    private function applyFilter(QueryBuilder $qb, AuditFilter $filter): void
    {
        if (null !== $filter->actorId) {
            $qb->andWhere('a.actorId = :actor')->setParameter('actor', $filter->actorId, UuidType::NAME);
        }
        if (null !== $filter->action && '' !== $filter->action) {
            $qb->andWhere('a.action LIKE :action')->setParameter('action', self::escapeLike($filter->action).'%');
        }
        if (null !== $filter->subjectType && '' !== $filter->subjectType) {
            $qb->andWhere('a.subjectType = :stype')->setParameter('stype', $filter->subjectType);
        }
        if (null !== $filter->subjectId && '' !== $filter->subjectId) {
            $qb->andWhere('a.subjectId = :sid')->setParameter('sid', $filter->subjectId);
        }
        if (null !== $filter->from) {
            $qb->andWhere('a.occurredAt >= :from')->setParameter('from', $filter->from, Types::DATETIMETZ_IMMUTABLE);
        }
        if (null !== $filter->until) {
            $qb->andWhere('a.occurredAt < :until')->setParameter('until', $filter->until, Types::DATETIMETZ_IMMUTABLE);
        }
        if (null !== $filter->outcome) {
            $failure = [];
            foreach (self::FAILURE_SUFFIXES as $i => $suffix) {
                $failure[] = \sprintf('a.action LIKE :suffix%d', $i);
                $qb->setParameter('suffix'.$i, '%'.$suffix);
            }
            $condition = '('.implode(' OR ', $failure).')';
            $qb->andWhere(AuditFilter::OUTCOME_FAILURE === $filter->outcome ? $condition : 'NOT '.$condition);
        }
    }

    private function view(AuditLog $row, bool $includeIp): AuditEntryView
    {
        $json = json_encode($row->getContext(), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PARTIAL_OUTPUT_ON_ERROR);
        $json = false === $json ? '{}' : $json;
        if (mb_strlen($json) > self::CONTEXT_MAX) {
            $json = mb_substr($json, 0, self::CONTEXT_MAX).' ...';
        }

        return new AuditEntryView(
            $row->getId()->toRfc4122(),
            $row->getOccurredAt(),
            $row->getAction(),
            $row->getActorId()?->toRfc4122(),
            $row->getOrganizationId()?->toRfc4122(),
            $row->getSubjectType(),
            $row->getSubjectId(),
            $json,
            $includeIp ? $row->getIpAddress() : null,
        );
    }

    private static function escapeLike(string $value): string
    {
        return addcslashes($value, '\\%_');
    }
}
