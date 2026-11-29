<?php

namespace App\Tests\Security;

use App\Entity\Site;
use App\Entity\User;
use App\Security\SiteUserChecker;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;

/**
 * Verifie que le refus de connexion d'un site suspendu n'intervient qu'apres la verification du mot de passe.
 */
class SiteUserCheckerTest extends TestCase
{
    /**
     * Avant la verification du mot de passe, un compte de site suspendu n'est pas signale (pas d'indication sans mot de passe).
     */
    public function testPreAuthDoesNotRevealSuspendedSite(): void
    {
        (new SiteUserChecker())->checkPreAuth($this->createSiteUser(suspended: true));

        // Aucune exception : le test est reussi si on arrive ici
        $this->addToAssertionCount(1);
    }

    /**
     * Apres la verification du mot de passe, un compte de site suspendu est refuse.
     */
    public function testPostAuthRejectsSuspendedSite(): void
    {
        $this->expectException(CustomUserMessageAccountStatusException::class);

        (new SiteUserChecker())->checkPostAuth($this->createSiteUser(suspended: true));
    }

    /**
     * Apres la verification du mot de passe, un compte de site actif est accepte.
     */
    public function testPostAuthAcceptsActiveSite(): void
    {
        (new SiteUserChecker())->checkPostAuth($this->createSiteUser(suspended: false));

        // Aucune exception : le test est reussi si on arrive ici
        $this->addToAssertionCount(1);
    }

    /**
     * Cree un utilisateur rattache a un site actif ou suspendu (sans base de donnees).
     */
    private function createSiteUser(bool $suspended): User
    {
        $site = (new Site())->setName('monsite')->setDomain('monsite.fr')->setSuspended($suspended);
        $siteUser = (new User())->setUsername('monsite')->setRoles([User::ROLE_SITE_USER]);
        $site->setUser($siteUser);

        return $siteUser;
    }
}
