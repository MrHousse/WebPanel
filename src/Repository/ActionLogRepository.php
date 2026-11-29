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
     * Retourne les dernieres actions, de la plus recente a la plus ancienne.
     *
     * @return ActionLog[]
     */
    public function findLatestActionLogs(int $maximumCount): array
    {
        return $this->findBy([], ['createdAt' => 'DESC', 'id' => 'DESC'], $maximumCount);
    }
}
