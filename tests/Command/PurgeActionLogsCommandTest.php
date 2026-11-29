<?php

namespace App\Tests\Command;

use App\Service\ActionLogger;
use App\Tests\DatabaseResetTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Verifie que la purge du journal supprime seulement les lignes plus anciennes que la duree de conservation.
 */
class PurgeActionLogsCommandTest extends KernelTestCase
{
    use DatabaseResetTrait;

    /**
     * Une ligne recente est gardee, une ligne de plus de 90 jours (valeur de .env) est supprimee.
     */
    public function testOldLogsAreDeletedAndRecentLogsKept(): void
    {
        $kernel = self::bootKernel();
        $container = static::getContainer();
        $this->resetDatabase($container->get(EntityManagerInterface::class));
        $connection = $container->get(Connection::class);

        // Une ligne d'il y a 2 jours et une ligne d'il y a 120 jours
        foreach (['recente' => '-2 days', 'ancienne' => '-120 days'] as $username => $age) {
            $connection->insert('action_log', [
                'created_at' => (new \DateTimeImmutable($age))->format('Y-m-d H:i:s'),
                'username' => $username,
                'action' => ActionLogger::ACTION_LOGIN,
                'success' => 1,
            ]);
        }

        $commandTester = new CommandTester((new Application($kernel))->find('app:purge-action-logs'));
        $commandTester->execute([]);

        $commandTester->assertCommandIsSuccessful();
        $this->assertSame(['recente'], $connection->fetchFirstColumn('SELECT username FROM action_log'));
    }
}
