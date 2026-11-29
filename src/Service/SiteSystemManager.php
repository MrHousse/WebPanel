<?php

namespace App\Service;

use App\Entity\Site;
use App\Exception\SiteProvisioningException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Gere la partie systeme d'un site, via le helper root /usr/local/sbin/panel-site-helper appele avec sudo :
 * utilisateur Unix s_<nom>, dossiers, pool php-fpm dedie, lien entre le compte FTP et l'utilisateur Unix,
 * et arret des processus du site.
 *
 * Le panel ne touche plus lui-meme aux fichiers des sites : ils appartiennent a l'utilisateur de chaque site,
 * ce qui empeche un site de lire les fichiers d'un autre site ou ceux du panel.
 */
class SiteSystemManager
{
    /**
     * Format autorise pour un nom de site passe au helper (meme regle que l'entite Site et que le helper).
     */
    private const string SITE_NAME_PATTERN = '/^[a-z][a-z0-9]{2,29}\z/';

    /**
     * Duree maximale d'un appel au helper (rechargement de php-fpm compris), en secondes.
     */
    private const int HELPER_TIMEOUT_SECONDS = 60;

    /**
     * Recoit le chemin du helper root (SITE_HELPER_BIN).
     */
    public function __construct(
        #[Autowire('%env(SITE_HELPER_BIN)%')]
        private readonly string $siteHelperPath,
    ) {
    }

    /**
     * Cree l'environnement systeme d'un nouveau site : utilisateur Unix, dossiers, page d'accueil,
     * pool php-fpm et lien FTP. Le helper retire lui-meme ce qu'il a cree s'il echoue.
     */
    public function createSiteEnvironment(Site $site, string $welcomePage): void
    {
        $this->runHelper('create', $site, $welcomePage, 'Impossible de créer l\'environnement système du site');
    }

    /**
     * Cree ou repare l'environnement systeme d'un site existant, sans toucher a son contenu
     * (sert aussi a migrer les sites crees avant l'isolation par site).
     */
    public function ensureSiteEnvironment(Site $site): void
    {
        $this->runHelper('ensure', $site, null, 'Impossible de mettre à jour l\'environnement système du site');
    }

    /**
     * Tue tous les processus du site : sessions FTP ouvertes et scripts PHP en cours.
     */
    public function stopSiteProcesses(Site $site): void
    {
        $this->runHelper('stop', $site, null, 'Impossible d\'arrêter les processus du site');
    }

    /**
     * Supprime l'environnement systeme du site : processus, pool php-fpm, lien FTP, utilisateur Unix et fichiers.
     */
    public function deleteSiteEnvironment(Site $site): void
    {
        $this->runHelper('delete', $site, null, 'Impossible de supprimer l\'environnement système du site');
    }

    /**
     * Lance une commande du helper root pour un site, avec un contenu facultatif sur l'entree standard.
     */
    private function runHelper(string $helperCommand, Site $site, ?string $standardInput, string $errorMessage): void
    {
        $siteName = (string) $site->getName();

        // Si le nom ne respecte pas la liste blanche, on n'appelle pas le helper (il le refuserait aussi)
        if (1 !== preg_match(self::SITE_NAME_PATTERN, $siteName)) {
            throw new SiteProvisioningException(sprintf('Nom de site invalide : %s', $siteName));
        }

        $helperProcess = new Process(['sudo', '-n', $this->siteHelperPath, $helperCommand, $siteName]);
        $helperProcess->setTimeout(self::HELPER_TIMEOUT_SECONDS);
        $helperProcess->setInput($standardInput ?? '');

        // Execution du helper, un depassement de duree est converti en message lisible
        try {
            $helperProcess->run();
        } catch (ProcessTimedOutException $exception) {
            throw new SiteProvisioningException(sprintf('%s : le helper ne répond pas.', $errorMessage), 0, $exception);
        }

        // Si le helper echoue, son message d'erreur est remonte tel quel
        if (!$helperProcess->isSuccessful()) {
            throw new SiteProvisioningException(sprintf('%s : %s', $errorMessage, trim($helperProcess->getErrorOutput())));
        }
    }
}
