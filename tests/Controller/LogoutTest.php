<?php

namespace App\Tests\Controller;

use App\Tests\DatabaseResetTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Verifie que la deconnexion ne se fait qu'en POST avec le jeton anti-falsification du formulaire.
 */
class LogoutTest extends WebTestCase
{
    use DatabaseResetTrait;

    /**
     * Navigateur de test, connecte en admin pour chaque test.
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
     * Un simple lien GET /logout (ce qu'un autre site peut declencher) ne deconnecte pas.
     */
    public function testGetLogoutDoesNotLogOut(): void
    {
        $this->client->request('GET', '/logout');

        $this->client->request('GET', '/admin/logs');
        $this->assertResponseIsSuccessful();
    }

    /**
     * Un POST /logout sans jeton valide (envoye depuis un autre site) ne deconnecte pas.
     */
    public function testPostLogoutFromAnotherSiteDoesNotLogOut(): void
    {
        $this->client->request('POST', '/logout', ['_csrf_token' => 'faux'], server: ['HTTP_ORIGIN' => 'https://autre-site.example']);

        $this->client->request('GET', '/admin/logs');
        $this->assertResponseIsSuccessful();
    }

    /**
     * Le formulaire de deconnexion de la barre du haut deconnecte et renvoie vers la page de connexion.
     */
    public function testLogoutFormLogsOut(): void
    {
        $crawler = $this->client->request('GET', '/admin/logs');
        $logoutForm = $crawler->filter('form.logout-form')->form();
        $this->client->submit($logoutForm, [], ['HTTP_ORIGIN' => 'http://localhost']);

        $this->assertResponseRedirects('/login');
        $this->client->request('GET', '/admin/logs');
        $this->assertResponseRedirects('http://localhost/login');
    }
}
