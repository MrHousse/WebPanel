<?php

namespace App\Service;

use App\Entity\Site;
use App\Exception\SiteProvisioningException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Twig\Environment;

/**
 * Gere le vhost Apache d'un site : un fichier de conf par site dans le dossier APACHE_SITES_CONF_DIR.
 *
 * Le contenu du fichier depend de l'etat du site : vhost normal, ou vhost qui affiche la page "site suspendu".
 * Apache est recharge via sudo, le compte panel n'ayant le droit de lancer que
 * "apachectl configtest" et "apachectl graceful" (voir /etc/sudoers.d/panel).
 */
class ApacheVhostManager
{
    /**
     * Recoit les dossiers et le port utilises dans les vhosts, et les outils necessaires.
     */
    public function __construct(
        #[Autowire('%env(APACHE_SITES_CONF_DIR)%')]
        private readonly string $vhostDirectory,
        #[Autowire('%env(int:APACHE_HTTP_PORT)%')]
        private readonly int $httpPort,
        #[Autowire('%env(SUSPENDED_PAGE_DIR)%')]
        private readonly string $suspendedPageDirectory,
        private readonly Filesystem $filesystem,
        private readonly Environment $twig,
        private readonly SiteFilesManager $siteFilesManager,
    ) {
    }

    /**
     * Retourne le chemin du fichier vhost du site (ex : /etc/httpd/sites.d/monsite.conf).
     */
    public function getVhostFilePath(Site $site): string
    {
        return rtrim($this->vhostDirectory, '/').'/'.$site->getName().'.conf';
    }

    /**
     * Ecrit le fichier vhost d'un nouveau site, verifie la conf Apache puis recharge Apache.
     * Si la conf est invalide, le fichier est retire pour ne pas bloquer Apache.
     */
    public function createVhost(Site $site): void
    {
        $vhostFilePath = $this->getVhostFilePath($site);

        // Si un vhost porte deja ce nom, on refuse pour ne pas ecraser la conf d'un autre site
        if ($this->filesystem->exists($vhostFilePath)) {
            throw new SiteProvisioningException(sprintf('Le fichier vhost %s existe déjà.', $vhostFilePath));
        }

        $this->writeVhostFile($vhostFilePath, $this->buildVhostContent($site));

        // Si la conf Apache est invalide avec ce nouveau vhost, on retire le fichier avant de remonter l'erreur
        try {
            $this->reloadApache();
        } catch (SiteProvisioningException $exception) {
            $this->filesystem->remove($vhostFilePath);
            throw $exception;
        }
    }

    /**
     * Reecrit le vhost d'un site existant selon son etat (actif ou suspendu), puis recharge Apache.
     * Si la nouvelle conf est invalide, l'ancien fichier est remis en place.
     */
    public function updateVhost(Site $site): void
    {
        $vhostFilePath = $this->getVhostFilePath($site);

        // Si le vhost n'existe pas, le site est incoherent : on prefere s'arreter que d'en creer un a l'aveugle
        if (!$this->filesystem->exists($vhostFilePath)) {
            throw new SiteProvisioningException(sprintf('Le fichier vhost %s est introuvable.', $vhostFilePath));
        }

        $previousVhostContent = (string) file_get_contents($vhostFilePath);
        $this->writeVhostFile($vhostFilePath, $this->buildVhostContent($site));

        // Si la nouvelle conf est refusee par Apache, on remet l'ancienne avant de remonter l'erreur
        try {
            $this->reloadApache();
        } catch (SiteProvisioningException $exception) {
            $this->writeVhostFile($vhostFilePath, $previousVhostContent);
            throw $exception;
        }
    }

    /**
     * Ecrit le vhost d'un site existant selon son etat, qu'il existe deja ou non (resynchronisation des sites).
     */
    public function synchronizeVhost(Site $site): void
    {
        // Si le vhost existe, on le reecrit, sinon on le cree
        if ($this->filesystem->exists($this->getVhostFilePath($site))) {
            $this->updateVhost($site);

            return;
        }

        $this->createVhost($site);
    }

    /**
     * Supprime le fichier vhost du site puis recharge Apache.
     */
    public function deleteVhost(Site $site): void
    {
        $vhostFilePath = $this->getVhostFilePath($site);

        // Si le fichier n'existe deja plus, il n'y a rien a faire
        if (!$this->filesystem->exists($vhostFilePath)) {
            return;
        }

        // Suppression du fichier, toute erreur disque est convertie en message lisible
        try {
            $this->filesystem->remove($vhostFilePath);
        } catch (IOExceptionInterface $exception) {
            throw new SiteProvisioningException(sprintf('Impossible de supprimer le vhost : %s', $exception->getMessage()), 0, $exception);
        }

        $this->reloadApache();
    }

    /**
     * Verifie la conf Apache puis la recharge sans couper les connexions en cours.
     */
    public function reloadApache(): void
    {
        $configTestProcess = new Process(['sudo', '-n', '/usr/sbin/apachectl', 'configtest']);
        $configTestProcess->run();

        // Si la conf est invalide, on ne recharge surtout pas Apache
        if (!$configTestProcess->isSuccessful()) {
            throw new SiteProvisioningException(sprintf('Configuration Apache invalide : %s', trim($configTestProcess->getErrorOutput())));
        }

        $reloadProcess = new Process(['sudo', '-n', '/usr/sbin/apachectl', 'graceful']);
        $reloadProcess->run();

        // Si le rechargement echoue, on remonte le message d'Apache
        if (!$reloadProcess->isSuccessful()) {
            throw new SiteProvisioningException(sprintf('Rechargement d\'Apache impossible : %s', trim($reloadProcess->getErrorOutput())));
        }
    }

    /**
     * Genere le contenu du vhost : vhost normal si le site est actif, vhost "site suspendu" sinon.
     */
    private function buildVhostContent(Site $site): string
    {
        // Si le site est suspendu, toutes ses adresses affichent la page "site suspendu"
        if ($site->isSuspended()) {
            return $this->twig->render('apache/vhost_suspended.conf.twig', [
                'site' => $site,
                'httpPort' => $this->httpPort,
                'suspendedPageDirectory' => $this->suspendedPageDirectory,
            ]);
        }

        return $this->twig->render('apache/vhost.conf.twig', [
            'site' => $site,
            'httpPort' => $this->httpPort,
            'publicDirectory' => $this->siteFilesManager->getSitePublicDirectory($site),
        ]);
    }

    /**
     * Ecrit le contenu donne dans le fichier vhost.
     */
    private function writeVhostFile(string $vhostFilePath, string $vhostContent): void
    {
        // Ecriture du fichier, toute erreur disque est convertie en message lisible
        try {
            $this->filesystem->dumpFile($vhostFilePath, $vhostContent);
            // Droits forces a 0640 : seul le panel peut modifier le vhost, personne d'autre ne peut le lire
            // (Apache lit sa conf en root, il n'a pas besoin d'autre droit). Un vhost modifiable par un site
            // permettrait d'executer des commandes en root au rechargement d'Apache.
            $this->filesystem->chmod($vhostFilePath, 0640);
        } catch (IOExceptionInterface $exception) {
            throw new SiteProvisioningException(sprintf('Impossible d\'écrire le vhost : %s', $exception->getMessage()), 0, $exception);
        }
    }
}
