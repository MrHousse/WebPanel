<?php

namespace App\Repository;

use App\Entity\ActionLog;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Acces au journal des actions.
 *
 * @extends ServiceEntityRepository<ActionLog>
 */
class ActionLogRepository extends ServiceEntityRepository
{
    /**
     * Branche le repository sur l'entite ActionLog.
     */
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ActionLog::class);
    }

    /**
     * Retourne une page du journal, de l'action la plus recente a la plus ancienne.
     *
     * @return ActionLog[]
     */
    public function findActionLogsPage(int $pageNumber, int $logsPerPage): array
    {
        return $this->findBy([], ['createdAt' => 'DESC', 'id' => 'DESC'], $logsPerPage, ($pageNumber - 1) * $logsPerPage);
    }

    /**
     * Retourne le nombre total de lignes du journal.
     */
    public function countActionLogs(): int
    {
        return $this->count([]);
    }

    /**
     * Supprime les lignes du journal plus anciennes que la date donnee et retourne le nombre de lignes supprimees
     * (requete DQL avec parametre, executee en une seule fois par la base).
     */
    public function deleteActionLogsOlderThan(\DateTimeImmutable $oldestKeptDate): int
    {
        return (int) $this->createQueryBuilder('actionLog')
            ->delete()
            ->where('actionLog.createdAt < :oldestKeptDate')
            ->setParameter('oldestKeptDate', $oldestKeptDate)
            ->getQuery()
            ->execute();
    }
}
