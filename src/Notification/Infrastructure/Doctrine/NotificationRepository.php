<?php

declare(strict_types=1);

namespace App\Notification\Infrastructure\Doctrine;

use App\Identity\Domain\User;
use App\Notification\Domain\Notification;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * Lectures et ecritures de notifications : TOUTES prennent l'utilisateur en parametre et le portent dans la clause SQL
 * (WHERE user_id = :user). Il n'existe volontairement aucune lecture par identifiant seul : pas d'IDOR possible.
 *
 * @extends ServiceEntityRepository<Notification>
 */
class NotificationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Notification::class);
    }

    public function findOneOfUser(Uuid $id, User $user): ?Notification
    {
        return $this->findOneBy(['id' => $id, 'user' => $user]);
    }

    /**
     * @return list<Notification> les plus recentes d'abord
     */
    public function findPageOfUser(User $user, int $page, int $perPage): array
    {
        /** @var list<Notification> $result */
        $result = $this->createQueryBuilder('n')
            ->andWhere('n.user = :user')
            ->setParameter('user', $user->getId(), 'uuid')
            ->orderBy('n.createdAt', 'DESC')
            ->addOrderBy('n.id', 'DESC')
            ->setFirstResult(max(0, $page - 1) * $perPage)
            ->setMaxResults($perPage)
            ->getQuery()
            ->getResult();

        return $result;
    }

    public function countOfUser(User $user, bool $unreadOnly = false): int
    {
        $qb = $this->createQueryBuilder('n')
            ->select('COUNT(n.id)')
            ->andWhere('n.user = :user')
            ->setParameter('user', $user->getId(), 'uuid');
        if ($unreadOnly) {
            $qb->andWhere('n.readAt IS NULL');
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Marque lue UNE notification de CET utilisateur (une seule requete, condition d'appartenance dans le WHERE).
     *
     * @return int nombre de lignes modifiees (0 : inconnue, appartient a un autre, ou deja lue)
     */
    public function markReadForUser(Uuid $id, User $user, \DateTimeImmutable $now): int
    {
        return (int) $this->createQueryBuilder('n')
            ->update()
            ->set('n.readAt', ':now')
            ->andWhere('n.id = :id')
            ->andWhere('n.user = :user')
            ->andWhere('n.readAt IS NULL')
            ->setParameter('now', $now, 'datetime_immutable')
            ->setParameter('id', $id, 'uuid')
            ->setParameter('user', $user->getId(), 'uuid')
            ->getQuery()
            ->execute();
    }

    /**
     * Note la mise en file de l'e-mail (une seule requete, jamais un flush du gestionnaire). Sans effet si l'e-mail n'est plus du
     * (deja parti ou annule).
     *
     * @return int nombre de lignes modifiees
     */
    public function markEmailQueued(Uuid $id, \DateTimeImmutable $now): int
    {
        return (int) $this->createQueryBuilder('n')
            ->update()
            ->set('n.emailQueuedAt', ':now')
            ->andWhere('n.id = :id')
            ->andWhere('n.emailRequested = true')
            ->andWhere('n.emailSentAt IS NULL')
            ->setParameter('now', $now, 'datetime_immutable')
            ->setParameter('id', $id, 'uuid')
            ->getQuery()
            ->execute();
    }

    /**
     * File de relance (SYSTEME : aucune notion d'utilisateur, reserve a la commande de relance) : e-mails dus et non partis,
     * jamais mis en file ou mis en file avant $before. Une ligne trop recente est laissee a son mise en file normale.
     *
     * @return list<Notification> les plus anciennes d'abord
     */
    public function findEmailsToRequeue(\DateTimeImmutable $before, int $limit): array
    {
        /** @var list<Notification> $result */
        $result = $this->createQueryBuilder('n')
            ->andWhere('n.emailRequested = true')
            ->andWhere('n.emailSentAt IS NULL')
            ->andWhere('((n.emailQueuedAt IS NULL AND n.createdAt <= :before) OR n.emailQueuedAt <= :before)')
            ->setParameter('before', $before, 'datetime_immutable')
            ->orderBy('n.createdAt', 'ASC')
            ->addOrderBy('n.id', 'ASC')
            ->setMaxResults(max(1, $limit))
            ->getQuery()
            ->getResult();

        return $result;
    }

    public function markAllReadForUser(User $user, \DateTimeImmutable $now): int
    {
        return (int) $this->createQueryBuilder('n')
            ->update()
            ->set('n.readAt', ':now')
            ->andWhere('n.user = :user')
            ->andWhere('n.readAt IS NULL')
            ->setParameter('now', $now, 'datetime_immutable')
            ->setParameter('user', $user->getId(), 'uuid')
            ->getQuery()
            ->execute();
    }
}
