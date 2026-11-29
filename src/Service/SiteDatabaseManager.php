<?php

namespace App\Service;

use App\Entity\Site;
use App\Exception\SiteProvisioningException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Cree, suspend, reactive et supprime la base MariaDB et l'utilisateur MariaDB d'un site.
 *
 * Utilise le compte panel_provisioner, qui n'a des droits que sur les bases "site..."
 * et le droit de creer des utilisateurs. Ce n'est pas le compte du panel lui-meme.
 *
 * Protection contre les injections SQL :
 * - toutes les requetes qui l'acceptent sont preparees avec des parametres (vraie preparation cote MariaDB) ;
 * - MariaDB refuse les parametres dans CREATE DATABASE, CREATE USER, GRANT, REVOKE et DROP.
 *   Pour celles-ci, les noms sont verifies par liste blanche (IDENTIFIER_PATTERN) puis echappes,
 *   et le mot de passe n'est jamais insere : on insere seulement son hash, calcule par une requete preparee
 *   et verifie par PASSWORD_HASH_PATTERN.
 */
class SiteDatabaseManager
{
    /**
     * Format autorise pour un nom de base ou d'utilisateur : "site_" suivi de minuscules et de chiffres, rien d'autre.
     * Le \z (et non $) interdit aussi un retour a la ligne final.
     */
    private const string IDENTIFIER_PATTERN = '/^site_[a-z0-9]{1,58}\z/';

    /**
     * Format d'un hash de mot de passe MariaDB (mysql_native_password) : une etoile et 40 caracteres hexadecimaux.
     */
    private const string PASSWORD_HASH_PATTERN = '/^\*[0-9A-F]{40}\z/';

    /**
     * Connexion MariaDB ouverte a la premiere utilisation.
     */
    private ?\PDO $connection = null;

    /**
     * Recoit les acces du compte MariaDB de provisioning (variables PROVISIONER_DATABASE_* de .env.local).
     */
    public function __construct(
        #[Autowire('%env(PROVISIONER_DATABASE_HOST)%')]
        private readonly string $databaseHost,
        #[Autowire('%env(int:PROVISIONER_DATABASE_PORT)%')]
        private readonly int $databasePort,
        #[Autowire('%env(PROVISIONER_DATABASE_USER)%')]
        private readonly string $databaseUser,
        #[Autowire('%env(PROVISIONER_DATABASE_PASSWORD)%')]
        private readonly string $databasePassword,
    ) {
    }

    /**
     * Cree la base du site, son utilisateur avec le mot de passe donne, et lui donne tous les droits sur sa base.
     *
     * Si une etape echoue, seul ce que cette fonction vient de creer est supprime :
     * une base ou un utilisateur qui existait avant n'est jamais touche.
     */
    public function createDatabase(Site $site, string $databasePassword): void
    {
        $databaseName = $this->quoteDatabaseName($site->getDatabaseName());
        $databaseAccount = $this->quoteDatabaseAccount($site->getDatabaseUser());

        // Si la base existe deja, on s'arrete avant de creer quoi que ce soit
        if ($this->databaseExists($site->getDatabaseName())) {
            throw new SiteProvisioningException(sprintf('La base %s existe déjà.', $site->getDatabaseName()));
        }

        $passwordHash = $this->hashDatabasePassword($databasePassword);

        // Creation de la base, toute erreur MariaDB est convertie en message lisible
        try {
            $this->getConnection()->exec(sprintf('CREATE DATABASE %s CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci', $databaseName));
        } catch (\PDOException $exception) {
            throw new SiteProvisioningException(sprintf('Impossible de créer la base %s : %s', $site->getDatabaseName(), $exception->getMessage()), 0, $exception);
        }

        // Creation de l'utilisateur avec le hash du mot de passe : en cas d'echec, on retire seulement la base creee juste avant
        try {
            $this->getConnection()->exec(sprintf("CREATE USER %s IDENTIFIED BY PASSWORD '%s'", $databaseAccount, $passwordHash));
        } catch (\PDOException $exception) {
            $this->getConnection()->exec(sprintf('DROP DATABASE IF EXISTS %s', $databaseName));
            throw new SiteProvisioningException(sprintf('Impossible de créer l\'utilisateur %s (existe-t-il déjà ?) : %s', $site->getDatabaseUser(), $exception->getMessage()), 0, $exception);
        }

        // Attribution des droits : en cas d'echec, on retire la base et l'utilisateur crees juste avant
        try {
            $this->grantDatabasePrivileges($site);
        } catch (SiteProvisioningException $exception) {
            $this->getConnection()->exec(sprintf('DROP DATABASE IF EXISTS %s', $databaseName));
            $this->getConnection()->exec(sprintf('DROP USER IF EXISTS %s', $databaseAccount));
            throw $exception;
        }
    }

    /**
     * Suspend l'acces a la base : retire tous les droits de l'utilisateur sur sa base, sans rien supprimer.
     * Les connexions deja ouvertes gardent leur acces jusqu'a leur fermeture (fonctionnement de MariaDB).
     */
    public function suspendDatabase(Site $site): void
    {
        $databaseName = $this->quoteDatabaseName($site->getDatabaseName());
        $databaseAccount = $this->quoteDatabaseAccount($site->getDatabaseUser());

        // Retrait des droits, toute erreur MariaDB est convertie en message lisible
        try {
            $this->getConnection()->exec(sprintf('REVOKE ALL PRIVILEGES ON %s.* FROM %s', $databaseName, $databaseAccount));
        } catch (\PDOException $exception) {
            throw new SiteProvisioningException(sprintf('Impossible de suspendre la base %s : %s', $site->getDatabaseName(), $exception->getMessage()), 0, $exception);
        }
    }

    /**
     * Reactive l'acces a la base : redonne tous les droits a l'utilisateur sur sa base.
     */
    public function reactivateDatabase(Site $site): void
    {
        $this->grantDatabasePrivileges($site);
    }

    /**
     * Supprime la base du site et son utilisateur (sans erreur s'ils n'existent deja plus).
     */
    public function deleteDatabase(Site $site): void
    {
        $databaseName = $this->quoteDatabaseName($site->getDatabaseName());
        $databaseAccount = $this->quoteDatabaseAccount($site->getDatabaseUser());

        // Execution des requetes, toute erreur MariaDB est convertie en message lisible
        try {
            $this->getConnection()->exec(sprintf('DROP DATABASE IF EXISTS %s', $databaseName));
            $this->getConnection()->exec(sprintf('DROP USER IF EXISTS %s', $databaseAccount));
        } catch (\PDOException $exception) {
            throw new SiteProvisioningException(sprintf('Impossible de supprimer la base de données du site : %s', $exception->getMessage()), 0, $exception);
        }
    }

    /**
     * Donne tous les droits a l'utilisateur du site sur sa base.
     */
    private function grantDatabasePrivileges(Site $site): void
    {
        $databaseName = $this->quoteDatabaseName($site->getDatabaseName());
        $databaseAccount = $this->quoteDatabaseAccount($site->getDatabaseUser());

        // Attribution des droits, toute erreur MariaDB est convertie en message lisible
        try {
            $this->getConnection()->exec(sprintf('GRANT ALL PRIVILEGES ON %s.* TO %s', $databaseName, $databaseAccount));
        } catch (\PDOException $exception) {
            throw new SiteProvisioningException(sprintf('Impossible de donner les droits à %s : %s', $site->getDatabaseUser(), $exception->getMessage()), 0, $exception);
        }
    }

    /**
     * Indique si une base existe deja (requete preparee).
     */
    private function databaseExists(string $databaseName): bool
    {
        $statement = $this->getConnection()->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = :databaseName');
        $statement->execute(['databaseName' => $databaseName]);

        return (int) $statement->fetchColumn() > 0;
    }

    /**
     * Calcule le hash MariaDB d'un mot de passe avec une requete preparee (le mot de passe est passe en parametre).
     */
    private function hashDatabasePassword(string $databasePassword): string
    {
        $statement = $this->getConnection()->prepare('SELECT PASSWORD(:databasePassword)');
        $statement->execute(['databasePassword' => $databasePassword]);
        $passwordHash = (string) $statement->fetchColumn();

        // Si le resultat n'a pas exactement le format d'un hash MariaDB, on refuse de l'utiliser
        if (1 !== preg_match(self::PASSWORD_HASH_PATTERN, $passwordHash)) {
            throw new SiteProvisioningException('Le hash du mot de passe de la base a un format inattendu.');
        }

        return $passwordHash;
    }

    /**
     * Verifie un nom de base et le retourne entoure de backquotes, pret pour une requete.
     */
    private function quoteDatabaseName(string $databaseName): string
    {
        return '`'.str_replace('`', '``', $this->checkIdentifier($databaseName)).'`';
    }

    /**
     * Verifie un nom d'utilisateur et retourne le compte complet 'utilisateur'@'localhost', pret pour une requete.
     */
    private function quoteDatabaseAccount(string $databaseUser): string
    {
        return "'".str_replace("'", "''", $this->checkIdentifier($databaseUser))."'@'localhost'";
    }

    /**
     * Verifie qu'un nom de base ou d'utilisateur respecte la liste blanche et le retourne.
     */
    private function checkIdentifier(string $identifier): string
    {
        // Si le nom ne respecte pas le format, on bloque tout pour eviter une injection SQL
        if (1 !== preg_match(self::IDENTIFIER_PATTERN, $identifier)) {
            throw new SiteProvisioningException(sprintf('Nom de base de données invalide : %s', $identifier));
        }

        return $identifier;
    }

    /**
     * Retourne la connexion MariaDB du compte de provisioning (ouverte au premier appel).
     * Les requetes preparees sont executees par MariaDB lui-meme (pas d'emulation par PHP).
     */
    private function getConnection(): \PDO
    {
        // Si la connexion n'est pas encore ouverte, on l'ouvre maintenant
        if (null === $this->connection) {
            // Ouverture de la connexion, une erreur d'acces est convertie en message lisible
            try {
                $this->connection = new \PDO(
                    sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $this->databaseHost, $this->databasePort),
                    $this->databaseUser,
                    $this->databasePassword,
                    [
                        \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                        \PDO::ATTR_EMULATE_PREPARES => false,
                    ],
                );
            } catch (\PDOException $exception) {
                throw new SiteProvisioningException(sprintf('Connexion à MariaDB impossible : %s', $exception->getMessage()), 0, $exception);
            }
        }

        return $this->connection;
    }
}
