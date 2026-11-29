<?php

namespace App\Exception;

/**
 * Erreur levee quand une etape de creation ou de suppression d'un site echoue
 * (dossier, base de donnees, vhost Apache). Le message est affichable a l'utilisateur.
 */
class SiteProvisioningException extends \RuntimeException
{
}
