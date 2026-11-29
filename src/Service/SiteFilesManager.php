<?php

namespace App\Service;

use App\Entity\Site;
use App\Exception\SiteProvisioningException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;
use Twig\Environment;

/**
 * Gere les fichiers d'un site sur le disque : creation et suppression de son dossier.
 *
 * Organisation d'un site : <dossier des sites>/<nom du site>/public (racine web du vhost).
 */
class SiteFilesManager
{
    /**
     * Recoit le dossier racine des sites (SITES_ROOT_DIR) et les outils necessaires.
     */
    public function __construct(
        #[Autowire('%env(SITES_ROOT_DIR)%')]
        private readonly string $sitesRootDirectory,
        private readonly Filesystem $filesystem,
        private readonly Environment $twig,
    ) {
    }

    /**
     * Retourne le dossier principal du site (ex : /var/www/sites/monsite).
     */
    public function getSiteDirectory(Site $site): string
    {
        return rtrim($this->sitesRootDirectory, '/').'/'.$site->getName();
    }

    /**
     * Retourne la racine web du site, celle qui est declaree dans le vhost (ex : /var/www/sites/monsite/public).
     */
    public function getSitePublicDirectory(Site $site): string
    {
        return $this->getSiteDirectory($site).'/public';
    }

    /**
     * Cree le dossier du site et sa racine web avec une page d'accueil par defaut.
     */
    public function createSiteDirectory(Site $site): void
    {
        $siteDirectory = $this->getSiteDirectory($site);

        // Si le dossier existe deja, on refuse pour ne pas melanger avec les fichiers d'un ancien site
        if ($this->filesystem->exists($siteDirectory)) {
            throw new SiteProvisioningException(sprintf('Le dossier %s existe déjà sur le serveur.', $siteDirectory));
        }

        // Creation du dossier et de la page d'accueil, toute erreur disque est convertie en message lisible
        try {
            $this->filesystem->mkdir($this->getSitePublicDirectory($site), 0755);
            $welcomePage = $this->twig->render('site_files/index.html.twig', ['site' => $site]);
            $this->filesystem->dumpFile($this->getSitePublicDirectory($site).'/index.html', $welcomePage);
        } catch (IOExceptionInterface $exception) {
            throw new SiteProvisioningException(sprintf('Impossible de créer le dossier du site : %s', $exception->getMessage()), 0, $exception);
        }
    }

    /**
     * Supprime le dossier du site et tout son contenu.
     */
    public function deleteSiteDirectory(Site $site): void
    {
        $siteDirectory = $this->getSiteDirectory($site);

        // Securite : on ne supprime jamais un dossier qui ne serait pas directement dans le dossier des sites
        if (dirname($siteDirectory) !== rtrim($this->sitesRootDirectory, '/') || '' === (string) $site->getName()) {
            throw new SiteProvisioningException(sprintf('Suppression refusée : le dossier %s est hors du dossier des sites.', $siteDirectory));
        }

        // Suppression recursive, toute erreur disque est convertie en message lisible
        try {
            $this->filesystem->remove($siteDirectory);
        } catch (IOExceptionInterface $exception) {
            throw new SiteProvisioningException(sprintf('Impossible de supprimer le dossier du site : %s', $exception->getMessage()), 0, $exception);
        }
    }
}
