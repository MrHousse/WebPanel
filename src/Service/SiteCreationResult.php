<?php

namespace App\Service;

/**
 * Mots de passe generes a la creation d'un site, a afficher une seule fois a l'admin.
 */
final readonly class SiteCreationResult
{
    /**
     * Regroupe le mot de passe MariaDB du site, celui de son utilisateur du panel et celui de son compte FTP.
     */
    public function __construct(
        public string $databasePassword,
        public string $userPassword,
        public string $ftpPassword,
    ) {
    }
}
