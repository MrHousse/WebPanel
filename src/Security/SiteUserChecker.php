<?php

namespace App\Security;

use App\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Verifie a la connexion que le compte n'est pas rattache a un site suspendu.
 * Branche dans security.yaml (user_checker du pare-feu main).
 */
class SiteUserChecker implements UserCheckerInterface
{
    /**
     * Avant la verification du mot de passe : aucune verification.
     * Le controle du site suspendu est fait apres (checkPostAuth) : fait ici, il indiquerait a n'importe qui,
     * sans mot de passe, quels comptes appartiennent a un site suspendu.
     */
    public function checkPreAuth(UserInterface $user): void
    {
    }

    /**
     * Apres la verification du mot de passe : refuse la connexion si le site du compte est suspendu.
     */
    public function checkPostAuth(UserInterface $user, ?TokenInterface $token = null): void
    {
        // Si ce n'est pas un utilisateur du panel, il n'y a rien a verifier
        if (!$user instanceof User) {
            return;
        }

        // Si le compte est rattache a un site suspendu, la connexion est refusee
        if (true === $user->getSite()?->isSuspended()) {
            throw new CustomUserMessageAccountStatusException('Ce site est suspendu, la connexion au panel est impossible. Contacte l\'administrateur.');
        }
    }
}
