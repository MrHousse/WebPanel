<?php

namespace App\Command;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Cree le compte admin du panel, ou change son mot de passe s'il existe deja.
 *
 * Utilisation : sudo -u panel php bin/console app:create-admin <identifiant>
 * Le mot de passe est demande au clavier (il ne s'affiche pas et ne reste pas dans l'historique du shell).
 */
#[AsCommand(name: 'app:create-admin', description: 'Cree le compte admin du panel ou change son mot de passe')]
class CreateAdminCommand
{
    /**
     * Recoit les outils pour retrouver, hacher et enregistrer l'utilisateur.
     */
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Demande le mot de passe, puis cree l'admin ou met a jour son mot de passe.
     */
    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'Identifiant de connexion de l\'admin')]
        string $username,
    ): int {
        $user = $this->userRepository->findOneBy(['username' => $username]);

        // Si l'identifiant appartient a l'utilisateur d'un site, on refuse d'en faire un admin
        if (null !== $user && !$user->isAdmin()) {
            $io->error(sprintf('%s est l\'utilisateur d\'un site, choisis un autre identifiant pour l\'admin.', $username));

            return Command::FAILURE;
        }

        $password = (string) $io->askHidden('Mot de passe (12 caracteres minimum)');

        // Si le mot de passe est trop court, on s'arrete sans rien modifier
        if (mb_strlen($password) < 12) {
            $io->error('Mot de passe trop court : 12 caracteres minimum.');

            return Command::FAILURE;
        }

        // Si les deux saisies sont differentes, on s'arrete sans rien modifier
        if ($password !== $io->askHidden('Confirme le mot de passe')) {
            $io->error('Les deux mots de passe ne correspondent pas.');

            return Command::FAILURE;
        }

        // Si l'admin n'existe pas encore, on le cree
        if (null === $user) {
            $user = new User();
            $user->setUsername($username);
            $user->setRoles([User::ROLE_ADMIN]);
            $this->entityManager->persist($user);
        }

        $user->setPassword($this->passwordHasher->hashPassword($user, $password));
        $this->entityManager->flush();

        $io->success(sprintf('Admin %s enregistre, tu peux te connecter au panel.', $username));

        return Command::SUCCESS;
    }
}
