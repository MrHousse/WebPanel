<?php

namespace App\Command;

use App\Repository\ActionLogRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Supprime les lignes du journal des actions plus anciennes que ACTION_LOG_RETENTION_DAYS jours.
 *
 * Lancee chaque nuit par le timer systemd panel-action-log-purge.timer (installe par deploy/install.sh).
 * Utilisation manuelle : sudo -u panel php bin/console app:purge-action-logs
 */
#[AsCommand(name: 'app:purge-action-logs', description: 'Supprime les lignes trop anciennes du journal des actions')]
class PurgeActionLogsCommand
{
    /**
     * Recoit l'acces au journal et la duree de conservation en jours.
     */
    public function __construct(
        private readonly ActionLogRepository $actionLogRepository,
        #[Autowire('%env(int:ACTION_LOG_RETENTION_DAYS)%')]
        private readonly int $retentionDays,
    ) {
    }

    /**
     * Supprime les lignes plus anciennes que la duree de conservation et affiche combien ont ete supprimees.
     */
    public function __invoke(SymfonyStyle $io): int
    {
        // Une duree nulle ou negative viderait tout le journal : on refuse
        if ($this->retentionDays < 1) {
            $io->error('ACTION_LOG_RETENTION_DAYS doit valoir au moins 1.');

            return Command::FAILURE;
        }

        $oldestKeptDate = new \DateTimeImmutable(sprintf('-%d days', $this->retentionDays));
        $deletedLogsCount = $this->actionLogRepository->deleteActionLogsOlderThan($oldestKeptDate);

        $io->success(sprintf('%d ligne(s) de plus de %d jours supprimee(s).', $deletedLogsCount, $this->retentionDays));

        return Command::SUCCESS;
    }
}
