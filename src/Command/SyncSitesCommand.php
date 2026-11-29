<?php

namespace App\Command;

use App\Exception\SiteProvisioningException;
use App\Repository\SiteRepository;
use App\Service\SiteManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Remet la configuration systeme de tous les sites a l'etat attendu par cette version du panel :
 * utilisateur Unix et pool php-fpm propres a chaque site, vhost Apache, lien FTP, droits MariaDB, comptes FTP.
 * Le contenu des sites (fichiers, bases) n'est pas touche.
 *
 * Lancee par deploy/install.sh apres chaque installation ou mise a jour ; sert aussi a migrer les sites
 * crees avant l'isolation par site. Peut etre relancee sans risque.
 *
 * Utilisation : sudo -u panel php bin/console app:sync-sites
 */
#[AsCommand(name: 'app:sync-sites', description: 'Resynchronise la configuration systeme de tous les sites')]
class SyncSitesCommand
{
    /**
     * Recoit la liste des sites et le service qui les met a jour.
     */
    public function __construct(
        private readonly SiteRepository $siteRepository,
        private readonly SiteManager $siteManager,
    ) {
    }

    /**
     * Met a jour chaque site, puis regenere les comptes FTP. Un site en erreur n'arrete pas les suivants.
     */
    public function __invoke(SymfonyStyle $io): int
    {
        $sites = $this->siteRepository->findAllOrderedByName();
        $failedSiteNames = [];

        // Un site a la fois, l'erreur d'un site est affichee puis on passe au suivant
        foreach ($sites as $site) {
            // Mise a jour du site, une erreur est seulement notee pour le resume final
            try {
                $this->siteManager->synchronizeSite($site);
                $io->writeln(sprintf('  %s : OK%s', $site->getName(), $site->isSuspended() ? ' (suspendu)' : ''));
            } catch (SiteProvisioningException $exception) {
                $failedSiteNames[] = $site->getName();
                $io->writeln(sprintf('  %s : ERREUR %s', $site->getName(), $exception->getMessage()));
            }
        }

        // Regeneration des comptes FTP de tous les sites, une erreur est affichee comme les autres
        try {
            $this->siteManager->rebuildFtpAccounts();
        } catch (SiteProvisioningException $exception) {
            $io->error('Comptes FTP non regeneres : '.$exception->getMessage());

            return Command::FAILURE;
        }

        // Si au moins un site a echoue, on le signale (code d'erreur pour install.sh)
        if ([] !== $failedSiteNames) {
            $io->error(sprintf('Sites non mis a jour : %s', implode(', ', $failedSiteNames)));

            return Command::FAILURE;
        }

        $io->success(sprintf('%d site(s) resynchronise(s).', count($sites)));

        return Command::SUCCESS;
    }
}
