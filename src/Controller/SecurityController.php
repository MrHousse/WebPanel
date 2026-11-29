<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

/**
 * Connexion et deconnexion au panel.
 * La verification du mot de passe est faite par Symfony (form_login dans security.yaml).
 */
class SecurityController extends AbstractController
{
    /**
     * Affiche le formulaire de connexion, avec l'erreur de la derniere tentative s'il y en a une.
     */
    #[Route('/login', name: 'login', methods: ['GET', 'POST'])]
    public function login(AuthenticationUtils $authenticationUtils): Response
    {
        // Si l'utilisateur est deja connecte, inutile de lui remontrer le formulaire
        if (null !== $this->getUser()) {
            return $this->redirectToRoute('site_list');
        }

        return $this->render('security/login.html.twig', [
            'lastUsername' => $authenticationUtils->getLastUsername(),
            'loginError' => $authenticationUtils->getLastAuthenticationError(),
        ]);
    }

    /**
     * Deconnexion : cette fonction n'est jamais executee, Symfony intercepte la route (logout dans security.yaml).
     * Uniquement en POST, avec le jeton anti-falsification envoye par le formulaire de la barre du haut.
     */
    #[Route('/logout', name: 'logout', methods: ['POST'])]
    public function logout(): never
    {
        throw new \LogicException('Cette route est interceptée par le pare-feu de Symfony.');
    }
}
