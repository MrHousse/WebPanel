<?php

namespace App\Service;

use App\Entity\Site;
use App\Exception\SiteProvisioningException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Process\Process;

/**
 * Gere les comptes FTP virtuels des sites (serveur vsftpd).
 *
 * vsftpd lit les comptes dans FTP_VIRTUAL_USERS_DIR/users.db (via PAM, /etc/pam.d/vsftpd-virtual).
 * Ce fichier n'est jamais modifie ligne par ligne : il est regenere entierement a partir des sites
 * enregistres dans le panel, qui reste la seule source de verite.
 * Un site suspendu garde son compte, mais son hash est precede de "!" : aucun mot de passe ne correspond plus.
 */
class FtpAccountManager
{
    /**
     * Format autorise pour un identifiant FTP (identique a la regle du nom de site).
     */
    private const string FTP_USER_PATTERN = '/^[a-z][a-z0-9]{2,29}\z/';

    /**
     * Format d'un hash crypt SHA-512 : $6$sel$hash, uniquement des caracteres sans risque pour le fichier de comptes.
     */
    private const string PASSWORD_HASH_PATTERN = '/^\$6\$[.\/0-9A-Za-z]{1,16}\$[.\/0-9A-Za-z]{86}\z/';

    /**
     * Recoit le dossier des comptes FTP et les outils necessaires.
     */
    public function __construct(
        #[Autowire('%env(FTP_VIRTUAL_USERS_DIR)%')]
        private readonly string $ftpUsersDirectory,
        private readonly Filesystem $filesystem,
        private readonly LockFactory $lockFactory,
    ) {
    }

    /**
     * Calcule le hash crypt SHA-512 d'un mot de passe FTP, avec un sel aleatoire.
     */
    public function hashFtpPassword(string $ftpPassword): string
    {
        $salt = substr(strtr(base64_encode(random_bytes(12)), '+', '.'), 0, 16);
        $ftpPasswordHash = crypt($ftpPassword, '$6$'.$salt.'$');

        // Si le hash n'a pas le format attendu, on refuse de l'enregistrer
        if (1 !== preg_match(self::PASSWORD_HASH_PATTERN, $ftpPasswordHash)) {
            throw new SiteProvisioningException('Impossible de calculer le hash du mot de passe FTP.');
        }

        return $ftpPasswordHash;
    }

    /**
     * Regenere la base des comptes FTP lue par vsftpd a partir de la liste des sites donnee.
     *
     * @param Site[] $sites
     */
    public function rebuildFtpAccounts(array $sites): void
    {
        // Un seul processus a la fois peut regenerer le fichier (deux actions simultanees dans le panel)
        $lock = $this->lockFactory->createLock('ftp-accounts');
        $lock->acquire(true);

        $directory = rtrim($this->ftpUsersDirectory, '/');
        $sourceFilePath = $directory.'/users.txt';
        $temporaryDatabasePath = $directory.'/users.tmp.db';

        // Generation du fichier, le verrou et le fichier texte temporaire sont liberes dans tous les cas
        try {
            $this->filesystem->dumpFile($sourceFilePath, $this->buildFtpAccountsList($sites));
            $this->filesystem->chmod($sourceFilePath, 0600);
            $this->filesystem->remove($temporaryDatabasePath);

            $databaseLoadProcess = new Process(['db_load', '-T', '-t', 'hash', '-f', $sourceFilePath, $temporaryDatabasePath]);
            $databaseLoadProcess->run();

            // Si db_load echoue, l'ancienne base reste en place et on remonte l'erreur
            if (!$databaseLoadProcess->isSuccessful()) {
                throw new SiteProvisioningException(sprintf('Impossible de générer les comptes FTP : %s', trim($databaseLoadProcess->getErrorOutput())));
            }

            // Remplacement en une seule operation : vsftpd ne lit jamais un fichier a moitie ecrit
            $this->filesystem->rename($temporaryDatabasePath, $directory.'/users.db', true);
        } catch (IOExceptionInterface $exception) {
            throw new SiteProvisioningException(sprintf('Impossible d\'écrire les comptes FTP : %s', $exception->getMessage()), 0, $exception);
        } finally {
            $this->filesystem->remove($sourceFilePath);
            $lock->release();
        }
    }

    /**
     * Construit le contenu attendu par db_load : une ligne identifiant, puis une ligne hash, pour chaque compte.
     *
     * @param Site[] $sites
     */
    private function buildFtpAccountsList(array $sites): string
    {
        $ftpAccountsList = '';

        // Un compte par site qui a un mot de passe FTP
        foreach ($sites as $site) {
            // Si le site n'a pas encore de compte FTP, on passe au suivant
            if (!$site->hasFtpAccount()) {
                continue;
            }

            $ftpUser = (string) $site->getFtpUser();
            $ftpPasswordHash = (string) $site->getFtpPasswordHash();

            // Si l'identifiant ou le hash contient un caractere inattendu, on bloque tout pour ne pas corrompre le fichier
            if (1 !== preg_match(self::FTP_USER_PATTERN, $ftpUser) || 1 !== preg_match(self::PASSWORD_HASH_PATTERN, $ftpPasswordHash)) {
                throw new SiteProvisioningException(sprintf('Compte FTP invalide pour le site %s.', $ftpUser));
            }

            // Si le site est suspendu, le "!" devant le hash rend toute connexion impossible sans perdre le mot de passe
            if ($site->isSuspended()) {
                $ftpPasswordHash = '!'.$ftpPasswordHash;
            }

            $ftpAccountsList .= $ftpUser."\n".$ftpPasswordHash."\n";
        }

        return $ftpAccountsList;
    }
}
