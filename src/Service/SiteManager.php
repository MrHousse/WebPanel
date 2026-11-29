<?php

namespace App\Service;

use App\Entity\Site;
use App\Entity\User;
use App\Exception\SiteProvisioningException;
use App\Repository\SiteRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Enchaine toutes les etapes de creation, suspension, reactivation et suppression d'un site :
 * environnement systeme (utilisateur Unix, dossiers, pool php-fpm), base de donnees, vhost Apache,
 * compte FTP, utilisateur du panel et enregistrement.
 */
class SiteManager
{
    /**
     * Recoit les services qui gerent chaque partie d'un site.
     */
    public function __construct(
        private readonly SiteFilesManager $siteFilesManager,
        private readonly SiteSystemManager $siteSystemManager,
        private readonly SiteDatabaseManager $siteDatabaseManager,
        private readonly ApacheVhostManager $apacheVhostManager,
        private readonly FtpAccountManager $ftpAccountManager,
        private readonly SiteRepository $siteRepository,
        private readonly PasswordGenerator $passwordGenerator,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly UserRepository $userRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Cree un site complet avec son utilisateur du panel et son compte FTP (identifiant = nom du site)
     * et retourne les mots de passe generes.
     *
     * Si une etape echoue, les etapes deja faites sont annulees pour ne rien laisser a moitie cree.
     */
    public function createSite(Site $site): SiteCreationResult
    {
        // Si un utilisateur du panel porte deja le nom du site (l'admin par exemple), on refuse avant de toucher au serveur
        if (null !== $this->userRepository->findOneBy(['username' => $site->getName()])) {
            throw new SiteProvisioningException(sprintf('Un utilisateur du panel s\'appelle déjà %s, choisis un autre nom de site.', $site->getName()));
        }

        $databasePassword = $this->passwordGenerator->generatePassword();
        $userPassword = $this->passwordGenerator->generatePassword(16);
        $ftpPassword = $this->passwordGenerator->generatePassword(16);
        $site->setFtpPasswordHash($this->ftpAccountManager->hashFtpPassword($ftpPassword));

        // Etape 1 : environnement systeme du site, utilisateur Unix, dossiers, pool php-fpm et lien FTP
        // (rien a annuler si elle echoue : le helper retire lui-meme ce qu'il a commence a creer)
        $this->siteSystemManager->createSiteEnvironment($site, $this->siteFilesManager->buildWelcomePage($site));

        // Etape 2 : base de donnees, en cas d'echec on supprime l'environnement systeme cree a l'etape 1
        // (createDatabase a deja retire ce qu'elle avait commence a creer)
        try {
            $this->siteDatabaseManager->createDatabase($site, $databasePassword);
        } catch (SiteProvisioningException $exception) {
            $this->cancelSiteCreation($site, deleteDatabase: false, deleteVhost: false);
            throw $exception;
        }

        // Etape 3 : vhost Apache, en cas d'echec on supprime la base et l'environnement systeme
        // (createVhost a deja retire son fichier si la conf Apache etait invalide)
        try {
            $this->apacheVhostManager->createVhost($site);
        } catch (SiteProvisioningException $exception) {
            $this->cancelSiteCreation($site, deleteDatabase: true, deleteVhost: false);
            throw $exception;
        }

        // Etape 4 : enregistrement du site et de son utilisateur, en cas d'echec on annule tout ce qui a ete cree sur le serveur
        try {
            $siteUser = new User();
            $siteUser->setUsername((string) $site->getName());
            $siteUser->setRoles([User::ROLE_SITE_USER]);
            $siteUser->setPassword($this->passwordHasher->hashPassword($siteUser, $userPassword));
            $site->setUser($siteUser);

            $this->entityManager->persist($site);
            $this->entityManager->persist($siteUser);
            $this->entityManager->flush();
        } catch (\Throwable $exception) {
            $this->cancelSiteCreation($site, deleteDatabase: true, deleteVhost: true);
            throw new SiteProvisioningException(sprintf('Impossible d\'enregistrer le site dans le panel : %s', $exception->getMessage()), 0, $exception);
        }

        // Etape 5 : compte FTP, en cas d'echec on retire la fiche du site et tout ce qui a ete cree sur le serveur
        try {
            $this->ftpAccountManager->rebuildFtpAccounts($this->siteRepository->findAll());
        } catch (SiteProvisioningException $exception) {
            $this->entityManager->remove($site);
            $this->entityManager->flush();
            $this->cancelSiteCreation($site, deleteDatabase: true, deleteVhost: true);
            throw $exception;
        }

        return new SiteCreationResult($databasePassword, $userPassword, $ftpPassword);
    }

    /**
     * Suspend un site sans rien supprimer : vhost remplace par la page "site suspendu",
     * droits MariaDB retires (compte verrouille, connexions coupees), compte FTP bloque, processus du site arretes
     * (sessions FTP ouvertes, scripts PHP en cours), et connexion au panel refusee (voir SiteUserChecker).
     * Si une etape echoue avant l'enregistrement, les etapes deja faites sont annulees et le site reste actif.
     */
    public function suspendSite(Site $site): void
    {
        // Si le site est deja suspendu, on refait seulement les dernieres etapes (utile si un essai precedent a echoue a ce niveau)
        if ($site->isSuspended()) {
            $this->updateFtpAccountsAfterSave('la suspension');
            $this->stopSiteProcessesAfterSuspension($site);

            return;
        }

        // Etape 1 : vhost "site suspendu" (updateVhost remet l'ancien fichier si Apache refuse la conf)
        $site->setSuspended(true);
        try {
            $this->apacheVhostManager->updateVhost($site);
        } catch (SiteProvisioningException $exception) {
            $site->setSuspended(false);
            throw $exception;
        }

        // Etape 2 : retrait des droits MariaDB, en cas d'echec on remet le vhost normal
        try {
            $this->siteDatabaseManager->suspendDatabase($site);
        } catch (SiteProvisioningException $exception) {
            $site->setSuspended(false);
            $this->restoreVhostAfterFailure($site);
            throw $exception;
        }

        // Etape 3 : enregistrement de l'etat (bloque aussi la connexion au panel), en cas d'echec on remet le site actif
        try {
            $this->entityManager->flush();
        } catch (\Throwable $exception) {
            $site->setSuspended(false);
            $this->siteDatabaseManager->reactivateDatabase($site);
            $this->restoreVhostAfterFailure($site);
            throw new SiteProvisioningException(sprintf('Impossible d\'enregistrer la suspension : %s', $exception->getMessage()), 0, $exception);
        }

        // Etape 4 : blocage du compte FTP (plus de nouvelle connexion)
        $this->updateFtpAccountsAfterSave('la suspension');

        // Etape 5 : arret des sessions FTP deja ouvertes et des scripts PHP en cours
        $this->stopSiteProcessesAfterSuspension($site);
    }

    /**
     * Reactive un site suspendu : vhost normal, droits MariaDB rendus, compte FTP debloque, connexion au panel autorisee.
     * Si une etape echoue avant l'enregistrement, les etapes deja faites sont annulees et le site reste suspendu.
     */
    public function reactivateSite(Site $site): void
    {
        // Si le site est deja actif, on resynchronise seulement les comptes FTP (utile si un essai precedent a echoue a cette etape)
        if (!$site->isSuspended()) {
            $this->updateFtpAccountsAfterSave('la reactivation');

            return;
        }

        // Etape 1 : droits MariaDB rendus (rien a annuler si elle echoue)
        $this->siteDatabaseManager->reactivateDatabase($site);

        // Etape 2 : vhost normal, en cas d'echec on retire de nouveau les droits MariaDB
        $site->setSuspended(false);
        try {
            $this->apacheVhostManager->updateVhost($site);
        } catch (SiteProvisioningException $exception) {
            $site->setSuspended(true);
            // Tentative de retrait des droits, un echec est seulement journalise
            try {
                $this->siteDatabaseManager->suspendDatabase($site);
            } catch (SiteProvisioningException $databaseException) {
                $this->logger->error('Annulation de reactivation : droits MariaDB non retires', ['site' => $site->getName(), 'erreur' => $databaseException->getMessage()]);
            }
            throw $exception;
        }

        // Etape 3 : enregistrement de l'etat (autorise la connexion au panel), en cas d'echec on remet le site suspendu
        try {
            $this->entityManager->flush();
        } catch (\Throwable $exception) {
            $site->setSuspended(true);
            $this->siteDatabaseManager->suspendDatabase($site);
            $this->restoreVhostAfterFailure($site);
            throw new SiteProvisioningException(sprintf('Impossible d\'enregistrer la réactivation : %s', $exception->getMessage()), 0, $exception);
        }

        // Etape 4 : deblocage du compte FTP
        $this->updateFtpAccountsAfterSave('la reactivation');
    }

    /**
     * Cree ou remplace le mot de passe FTP d'un site et retourne le nouveau mot de passe (affiche une seule fois).
     * Sert aussi a creer le compte FTP des sites qui n'en ont pas encore.
     */
    public function regenerateFtpPassword(Site $site): string
    {
        $ftpPassword = $this->passwordGenerator->generatePassword(16);
        $site->setFtpPasswordHash($this->ftpAccountManager->hashFtpPassword($ftpPassword));
        $this->entityManager->flush();

        $this->updateFtpAccountsAfterSave('le changement de mot de passe');

        return $ftpPassword;
    }

    /**
     * Supprime un site complet : vhost Apache, base de donnees, utilisateur MariaDB, environnement systeme
     * (processus, pool php-fpm, utilisateur Unix, fichiers), sa fiche dans le panel
     * (son utilisateur du panel est supprime en meme temps, voir Site::$user), puis son compte FTP.
     *
     * Le vhost est retire en premier pour que le site ne soit plus servi pendant la suppression.
     * Si une etape echoue, la fiche est conservee pour pouvoir relancer la suppression.
     */
    public function deleteSite(Site $site): void
    {
        $this->apacheVhostManager->deleteVhost($site);
        $this->siteDatabaseManager->deleteDatabase($site);
        $this->siteSystemManager->deleteSiteEnvironment($site);

        $this->entityManager->remove($site);
        $this->entityManager->flush();

        $this->updateFtpAccountsAfterSave('la suppression');
    }

    /**
     * Remet la configuration systeme d'un site existant a l'etat attendu par cette version du panel :
     * environnement systeme (utilisateur Unix, pool php-fpm, lien FTP), vhost Apache et droits MariaDB.
     * Le contenu du site n'est pas touche. Les comptes FTP sont regeneres a part (voir rebuildFtpAccounts).
     */
    public function synchronizeSite(Site $site): void
    {
        $this->siteSystemManager->ensureSiteEnvironment($site);
        $this->apacheVhostManager->synchronizeVhost($site);
        $this->siteDatabaseManager->synchronizeDatabasePrivileges($site);
    }

    /**
     * Regenere les comptes FTP de tous les sites enregistres.
     */
    public function rebuildFtpAccounts(): void
    {
        $this->ftpAccountManager->rebuildFtpAccounts($this->siteRepository->findAll());
    }

    /**
     * Arrete les processus d'un site qui vient d'etre suspendu.
     * En cas d'echec, la suspension reste faite et le message indique ce qui manque.
     */
    private function stopSiteProcessesAfterSuspension(Site $site): void
    {
        // Arret des processus, un echec est remonte avec un message qui precise ce qui manque
        try {
            $this->siteSystemManager->stopSiteProcesses($site);
        } catch (SiteProvisioningException $exception) {
            throw new SiteProvisioningException(sprintf('Site suspendu, mais ses sessions FTP et scripts PHP en cours n\'ont pas été arrêtés, relance la suspension : %s', $exception->getMessage()), 0, $exception);
        }
    }

    /**
     * Regenere les comptes FTP a partir des sites enregistres, une fois l'action enregistree dans le panel.
     * En cas d'echec, l'action reste faite et le message indique que seul le FTP n'a pas suivi.
     */
    private function updateFtpAccountsAfterSave(string $actionName): void
    {
        // Regeneration des comptes, un echec est remonte avec un message qui precise ce qui manque
        try {
            $this->ftpAccountManager->rebuildFtpAccounts($this->siteRepository->findAll());
        } catch (SiteProvisioningException $exception) {
            throw new SiteProvisioningException(sprintf('Action enregistrée (%s) mais les comptes FTP n\'ont pas été mis à jour, relance l\'action : %s', $actionName, $exception->getMessage()), 0, $exception);
        }
    }

    /**
     * Remet le vhost correspondant a l'etat actuel du site apres un echec.
     * Une erreur est seulement journalisee pour ne pas masquer l'erreur d'origine.
     */
    private function restoreVhostAfterFailure(Site $site): void
    {
        // Tentative de reecriture du vhost, un echec est seulement journalise
        try {
            $this->apacheVhostManager->updateVhost($site);
        } catch (SiteProvisioningException $exception) {
            $this->logger->error('Vhost non restaure apres un echec', ['site' => $site->getName(), 'erreur' => $exception->getMessage()]);
        }
    }

    /**
     * Annule une creation de site qui a echoue en supprimant ce qui a deja ete cree.
     * Les erreurs d'annulation sont seulement journalisees pour ne pas masquer l'erreur d'origine.
     */
    private function cancelSiteCreation(Site $site, bool $deleteDatabase, bool $deleteVhost): void
    {
        // Si le vhost a ete cree, on le retire en premier
        if ($deleteVhost) {
            // Tentative de suppression du vhost, un echec est seulement journalise
            try {
                $this->apacheVhostManager->deleteVhost($site);
            } catch (SiteProvisioningException $exception) {
                $this->logger->error('Annulation de creation : vhost non supprime', ['site' => $site->getName(), 'erreur' => $exception->getMessage()]);
            }
        }

        // Si la base a ete creee, on la supprime avec son utilisateur
        if ($deleteDatabase) {
            // Tentative de suppression de la base, un echec est seulement journalise
            try {
                $this->siteDatabaseManager->deleteDatabase($site);
            } catch (SiteProvisioningException $exception) {
                $this->logger->error('Annulation de creation : base non supprimee', ['site' => $site->getName(), 'erreur' => $exception->getMessage()]);
            }
        }

        // Tentative de suppression de l'environnement systeme, un echec est seulement journalise
        try {
            $this->siteSystemManager->deleteSiteEnvironment($site);
        } catch (SiteProvisioningException $exception) {
            $this->logger->error('Annulation de creation : environnement systeme non supprime', ['site' => $site->getName(), 'erreur' => $exception->getMessage()]);
        }
    }
}
