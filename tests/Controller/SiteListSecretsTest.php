<?php

namespace App\Tests\Controller;

use App\Tests\DatabaseResetTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Verifie que la liste des sites n'est jamais gardee en cache quand elle affiche un mot de passe a usage unique.
 */
class SiteListSecretsTest extends WebTestCase
{
    use DatabaseResetTrait;

    /**
     * Navigateur de test, connecte en admin (aucun site : pas de verification HTTP des sites).
     */
    private KernelBrowser $client;

    /**
     * Recree la base de test et connecte un admin.
     */
    protected function setUp(): void
    {
        $this->client = static::createClient();
        $container = static::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $this->resetDatabase($entityManager);
        $admin = $this->createAdmin($entityManager, $container->get(UserPasswordHasherInterface::class), 'admintest', 'motdepasse-de-test');
        $this->client->loginUser($admin);
    }

    /**
     * Sans mot de passe a afficher, la page reste normale (pas d'interdiction de cache).
     */
    public function testListWithoutSecretsIsNotMarkedNoStore(): void
    {
        $this->client->request('GET', '/sites');

        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        $this->assertSelectorNotExists('meta[name="turbo-cache-control"]');
    }

    /**
     * Avec un nouveau mot de passe FTP a afficher, la page est en no-store et exclue du cache de Turbo.
     */
    public function testListWithSecretIsNoStoreAndNotCachedByTurbo(): void
    {
        // Premiere requete pour ouvrir la session, puis ajout du message comme le fait regenerateFtpPassword
        $this->client->request('GET', '/sites');
        $session = $this->client->getRequest()->getSession();
        $session->getFlashBag()->add('ftp_access', ['ftpUser' => 'monsite', 'ftpPassword' => 'MotDePasseTest123']);
        $session->save();

        $this->client->request('GET', '/sites');

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        $this->assertSelectorExists('meta[name="turbo-cache-control"][content="no-cache"]');
        $this->assertSelectorTextContains('.access-card', 'MotDePasseTest123');
    }
}
