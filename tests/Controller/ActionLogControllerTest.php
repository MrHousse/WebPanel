<?php

namespace App\Tests\Controller;

use App\Service\ActionLogger;
use App\Tests\DatabaseResetTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Verifie la pagination de la page des logs.
 */
class ActionLogControllerTest extends WebTestCase
{
    use DatabaseResetTrait;

    /**
     * Navigateur de test, connecte en admin pour chaque test.
     */
    private KernelBrowser $client;

    /**
     * Recree la base de test, ajoute 120 lignes de journal et connecte un admin.
     */
    protected function setUp(): void
    {
        $this->client = static::createClient();
        $container = static::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $this->resetDatabase($entityManager);
        $admin = $this->createAdmin($entityManager, $container->get(UserPasswordHasherInterface::class), 'admintest', 'motdepasse-de-test');

        $connection = $container->get(Connection::class);
        // 120 actions, une par minute, pour remplir 3 pages de 50
        for ($logNumber = 1; $logNumber <= 120; ++$logNumber) {
            $connection->insert('action_log', [
                'created_at' => (new \DateTimeImmutable(sprintf('-%d minutes', $logNumber)))->format('Y-m-d H:i:s'),
                'username' => 'robot'.$logNumber,
                'action' => ActionLogger::ACTION_LOGIN_FAILURE,
                'success' => 0,
            ]);
        }

        $this->client->loginUser($admin);
    }

    /**
     * La premiere page affiche les 50 actions les plus recentes et un lien vers la page suivante.
     */
    public function testFirstPageShowsLatestLogs(): void
    {
        $crawler = $this->client->request('GET', '/admin/logs');

        $this->assertResponseIsSuccessful();
        $this->assertCount(50, $crawler->filter('tbody tr'));
        $this->assertSelectorTextContains('tbody tr:first-child', 'robot1');
        $this->assertSelectorTextContains('.pagination', 'Page 1 sur 3');
        $this->assertSelectorExists('a[rel="next"]');
    }

    /**
     * La derniere page affiche le reste des actions.
     */
    public function testLastPageShowsRemainingLogs(): void
    {
        $crawler = $this->client->request('GET', '/admin/logs?page=3');

        $this->assertResponseIsSuccessful();
        $this->assertCount(20, $crawler->filter('tbody tr'));
        $this->assertSelectorNotExists('a[rel="next"]');
    }

    /**
     * Une page au-dela de la derniere renvoie vers la derniere page.
     */
    public function testPageBeyondLastRedirectsToLastPage(): void
    {
        $this->client->request('GET', '/admin/logs?page=99');

        $this->assertResponseRedirects('/admin/logs?page=3');
    }

    /**
     * Un numero de page invalide est refuse.
     */
    public function testInvalidPageNumberIsRejected(): void
    {
        $this->client->request('GET', '/admin/logs?page=0');

        $this->assertResponseStatusCodeSame(404);
    }
}
