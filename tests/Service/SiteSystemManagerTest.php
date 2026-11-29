<?php

namespace App\Tests\Service;

use App\Entity\Site;
use App\Exception\SiteProvisioningException;
use App\Service\SiteSystemManager;
use PHPUnit\Framework\TestCase;

/**
 * Verifie que le panel refuse un nom de site invalide avant meme d'appeler le helper root.
 */
class SiteSystemManagerTest extends TestCase
{
    /**
     * Un nom qui pourrait etre interprete par le shell ou sortir du dossier des sites est refuse.
     */
    public function testInvalidSiteNameIsRejectedBeforeCallingHelper(): void
    {
        // Le chemin du helper n'existe pas : si le panel l'appelait, l'erreur serait differente
        $siteSystemManager = new SiteSystemManager('/chemin/inexistant/panel-site-helper');
        $site = (new Site())->setName('../etc')->setDomain('monsite.fr');

        $this->expectException(SiteProvisioningException::class);
        $this->expectExceptionMessage('Nom de site invalide');

        $siteSystemManager->stopSiteProcesses($site);
    }
}
