<?php

namespace App\Tests;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Outils communs aux tests qui utilisent la base : schema recree a vide dans la base SQLite de test
 * (DATABASE_URL de .env.test) et creation d'un compte admin.
 */
trait DatabaseResetTrait
{
    /**
     * Supprime puis recree toutes les tables a partir des entites : chaque test part d'une base vide.
     */
    private function resetDatabase(EntityManagerInterface $entityManager): void
    {
        $schemaTool = new SchemaTool($entityManager);
        $entityMetadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool->dropSchema($entityMetadata);
        $schemaTool->createSchema($entityMetadata);
    }

    /**
     * Cree et enregistre un compte admin avec le mot de passe donne.
     */
    private function createAdmin(EntityManagerInterface $entityManager, UserPasswordHasherInterface $passwordHasher, string $username, string $password): User
    {
        $admin = new User();
        $admin->setUsername($username);
        $admin->setRoles([User::ROLE_ADMIN]);
        $admin->setPassword($passwordHasher->hashPassword($admin, $password));
        $entityManager->persist($admin);
        $entityManager->flush();

        return $admin;
    }
}
