<?php

namespace App\Service;

use App\Entity\Site;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Environment;

/**
 * Donne les chemins des fichiers d'un site et sa page d'accueil par defaut.
 *
 * Organisation d'un site : <dossier des sites>/<nom du site>/public (racine web du vhost).
 * Les dossiers sont crees et supprimes par le helper root (voir SiteSystemManager) : ils appartiennent
 * a l'utilisateur Unix du site et le panel n'y ecrit pas.
 */
class SiteFilesManager
{
    /**
     * Recoit le dossier racine des sites (SITES_ROOT_DIR) et Twig pour la page d'accueil.
     */
    public function __construct(
        #[Autowire('%env(SITES_ROOT_DIR)%')]
        private readonly string $sitesRootDirectory,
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
     * Genere la page d'accueil par defaut d'un nouveau site.
     */
    public function buildWelcomePage(Site $site): string
    {
        return $this->twig->render('site_files/index.html.twig', ['site' => $site]);
    }
}
