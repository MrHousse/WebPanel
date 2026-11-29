<?php

namespace App\EventSubscriber;

use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Deconnecte immediatement l'utilisateur d'un site qui vient d'etre suspendu.
 *
 * SiteUserChecker bloque les nouvelles connexions, mais une session deja ouverte resterait valide :
 * cet abonne verifie l'etat du site a chaque requete et ferme la session si besoin.
 */
class SuspendedSiteLogoutSubscriber implements EventSubscriberInterface
{
    /**
     * Recoit les outils pour lire l'utilisateur connecte, le deconnecter et le rediriger.
     */
    public function __construct(
        private readonly Security $security,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * Ecoute chaque requete, apres le pare-feu de Symfony (priorite 8) pour connaitre l'utilisateur connecte.
     */
    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['logoutSuspendedSiteUser', 7]];
    }

    /**
     * Si l'utilisateur connecte appartient a un site suspendu, ferme sa session et le renvoie sur la page de connexion.
     */
    public function logoutSuspendedSiteUser(RequestEvent $event): void
    {
        // Seule la requete principale est verifiee (pas les sous-requetes internes)
        if (!$event->isMainRequest()) {
            return;
        }

        $currentUser = $this->security->getUser();

        // Si personne n'est connecte, ou si le site du compte est actif, rien a faire
        if (!$currentUser instanceof User || true !== $currentUser->getSite()?->isSuspended()) {
            return;
        }

        $this->security->logout(false);
        $event->setResponse(new RedirectResponse($this->urlGenerator->generate('login')));
    }
}
