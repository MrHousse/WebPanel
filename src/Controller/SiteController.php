<?php

namespace App\Controller;

use App\Entity\Site;
use App\Entity\User;
use App\Exception\SiteProvisioningException;
use App\Form\SiteType;
use App\Repository\SiteRepository;
use App\Service\ActionLogger;
use App\Service\SiteHealthChecker;
use App\Service\SiteManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Pages de gestion des sites : liste, creation et suppression.
 * Toutes les pages demandent d'etre connecte (voir access_control dans security.yaml).
 */
class SiteController extends AbstractController
{
    /**
     * Page d'accueil du panel : redirige vers la liste des sites.
     */
    #[Route('/', name: 'home', methods: ['GET'])]
    public function home(): Response
    {
        return $this->redirectToRoute('site_list');
    }

    /**
     * Messages flash qui contiennent des mots de passe a usage unique (affiches une seule fois dans la liste).
     */
    private const array SECRET_FLASH_TYPES = ['site_access', 'ftp_access'];

    /**
     * Liste les sites : tous les sites pour l'admin, uniquement son site pour l'utilisateur d'un site.
     * Chaque site actif est verifie a l'affichage (requete HTTP, fonctionne si code 200).
     * Quand la page affiche des mots de passe, ni le navigateur ni Turbo ne doivent la garder en cache.
     */
    #[Route('/sites', name: 'site_list', methods: ['GET'])]
    public function list(Request $request, SiteRepository $siteRepository, SiteHealthChecker $siteHealthChecker, #[CurrentUser] User $currentUser): Response
    {
        // Si l'utilisateur est l'admin, il voit tous les sites, sinon seulement le sien
        if ($currentUser->isAdmin()) {
            $sites = $siteRepository->findAllOrderedByName();
        } else {
            $sites = null === $currentUser->getSite() ? [] : [$currentUser->getSite()];
        }

        $containsSecrets = $this->hasSecretFlashMessages($request);

        $response = $this->render('site/list.html.twig', [
            'sites' => $sites,
            'siteHealthResults' => $siteHealthChecker->checkSites($sites),
            'containsSecrets' => $containsSecrets,
        ]);

        // Si la page affiche des mots de passe, elle n'est jamais stockee (cache HTTP, historique du navigateur)
        if ($containsSecrets) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }

    /**
     * Affiche le formulaire de creation et cree le site (dossier, base, vhost, utilisateur) quand il est valide.
     * Reserve a l'admin.
     */
    #[Route('/sites/create', name: 'site_create', methods: ['GET', 'POST'])]
    #[IsGranted(User::ROLE_ADMIN)]
    public function create(Request $request, SiteManager $siteManager, ActionLogger $actionLogger): Response
    {
        $site = new Site();
        $form = $this->createForm(SiteType::class, $site);
        $form->handleRequest($request);

        // Si le formulaire est envoye et valide, on lance la creation sur le serveur
        if ($form->isSubmitted() && $form->isValid()) {
            // Creation du site, une erreur serveur est affichee sur le formulaire au lieu d'une page d'erreur
            try {
                $siteCreationResult = $siteManager->createSite($site);
            } catch (SiteProvisioningException $exception) {
                $actionLogger->logAction(ActionLogger::ACTION_SITE_CREATE, $site->getName(), false, $exception->getMessage());
                $this->addFlash('error', 'La création a échoué : '.$exception->getMessage());

                return $this->render('site/create.html.twig', ['form' => $form], new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
            }

            $actionLogger->logAction(ActionLogger::ACTION_SITE_CREATE, $site->getName(), true, 'Domaine : '.$site->getDomain());
            $this->addFlash('success', sprintf('Le site %s a été créé.', $site->getDomain()));
            $this->addFlash('site_access', [
                'panelUser' => $site->getUser()?->getUsername(),
                'panelPassword' => $siteCreationResult->userPassword,
                'ftpUser' => $site->getFtpUser(),
                'ftpPassword' => $siteCreationResult->ftpPassword,
                'database' => $site->getDatabaseName(),
                'databaseUser' => $site->getDatabaseUser(),
                'databasePassword' => $siteCreationResult->databasePassword,
            ]);

            return $this->redirectToRoute('site_list', status: Response::HTTP_SEE_OTHER);
        }

        return $this->render('site/create.html.twig', [
            'form' => $form,
        ]);
    }

    /**
     * Suspend un site sans rien supprimer (page "site suspendu", droits MariaDB retires, connexion panel bloquee).
     * Reserve a l'admin. La confirmation est demandee cote navigateur avant l'envoi du formulaire.
     */
    #[Route('/sites/{id}/suspend', name: 'site_suspend', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted(User::ROLE_ADMIN)]
    public function suspend(Site $site, Request $request, SiteManager $siteManager, ActionLogger $actionLogger): Response
    {
        // Si le jeton anti-falsification est absent ou faux, la requete ne vient pas du panel : on refuse
        if (!$this->isCsrfTokenValid('suspend-site-'.$site->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Requête refusée : jeton de sécurité invalide, recharge la page et recommence.');

            return $this->redirectToRoute('site_list', status: Response::HTTP_SEE_OTHER);
        }

        // Suspension du site, une erreur serveur est affichee dans la liste
        try {
            $siteManager->suspendSite($site);
            $actionLogger->logAction(ActionLogger::ACTION_SITE_SUSPEND, $site->getName());
            $this->addFlash('success', sprintf('Le site %s est suspendu.', $site->getDomain()));
        } catch (SiteProvisioningException $exception) {
            $actionLogger->logAction(ActionLogger::ACTION_SITE_SUSPEND, $site->getName(), false, $exception->getMessage());
            $this->addFlash('error', sprintf('La suspension de %s a échoué : %s', $site->getDomain(), $exception->getMessage()));
        }

        return $this->redirectToRoute('site_list', status: Response::HTTP_SEE_OTHER);
    }

    /**
     * Reactive un site suspendu (vhost normal, droits MariaDB rendus, connexion panel autorisee).
     * Reserve a l'admin.
     */
    #[Route('/sites/{id}/reactivate', name: 'site_reactivate', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted(User::ROLE_ADMIN)]
    public function reactivate(Site $site, Request $request, SiteManager $siteManager, ActionLogger $actionLogger): Response
    {
        // Si le jeton anti-falsification est absent ou faux, la requete ne vient pas du panel : on refuse
        if (!$this->isCsrfTokenValid('reactivate-site-'.$site->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Requête refusée : jeton de sécurité invalide, recharge la page et recommence.');

            return $this->redirectToRoute('site_list', status: Response::HTTP_SEE_OTHER);
        }

        // Reactivation du site, une erreur serveur est affichee dans la liste
        try {
            $siteManager->reactivateSite($site);
            $actionLogger->logAction(ActionLogger::ACTION_SITE_REACTIVATE, $site->getName());
            $this->addFlash('success', sprintf('Le site %s est réactivé.', $site->getDomain()));
        } catch (SiteProvisioningException $exception) {
            $actionLogger->logAction(ActionLogger::ACTION_SITE_REACTIVATE, $site->getName(), false, $exception->getMessage());
            $this->addFlash('error', sprintf('La réactivation de %s a échoué : %s', $site->getDomain(), $exception->getMessage()));
        }

        return $this->redirectToRoute('site_list', status: Response::HTTP_SEE_OTHER);
    }

    /**
     * Genere un nouveau mot de passe FTP pour un site (cree le compte FTP s'il n'existe pas encore).
     * Reserve a l'admin. L'ancien mot de passe ne fonctionne plus, une confirmation est donc demandee avant l'envoi.
     */
    #[Route('/sites/{id}/ftp-password', name: 'site_ftp_password', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted(User::ROLE_ADMIN)]
    public function regenerateFtpPassword(Site $site, Request $request, SiteManager $siteManager, ActionLogger $actionLogger): Response
    {
        // Si le jeton anti-falsification est absent ou faux, la requete ne vient pas du panel : on refuse
        if (!$this->isCsrfTokenValid('ftp-password-site-'.$site->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Requête refusée : jeton de sécurité invalide, recharge la page et recommence.');

            return $this->redirectToRoute('site_list', status: Response::HTTP_SEE_OTHER);
        }

        // Generation du mot de passe, une erreur serveur est affichee dans la liste
        try {
            $ftpPassword = $siteManager->regenerateFtpPassword($site);
            $actionLogger->logAction(ActionLogger::ACTION_FTP_PASSWORD, $site->getName());
            $this->addFlash('success', sprintf('Nouveau mot de passe FTP généré pour %s.', $site->getDomain()));
            $this->addFlash('ftp_access', [
                'ftpUser' => $site->getFtpUser(),
                'ftpPassword' => $ftpPassword,
            ]);
        } catch (SiteProvisioningException $exception) {
            $actionLogger->logAction(ActionLogger::ACTION_FTP_PASSWORD, $site->getName(), false, $exception->getMessage());
            $this->addFlash('error', sprintf('Le changement du mot de passe FTP de %s a échoué : %s', $site->getDomain(), $exception->getMessage()));
        }

        return $this->redirectToRoute('site_list', status: Response::HTTP_SEE_OTHER);
    }

    /**
     * Indique si la requete va afficher un message flash qui contient un mot de passe (sans consommer le message).
     */
    private function hasSecretFlashMessages(Request $request): bool
    {
        // Sans session ouverte, il ne peut pas y avoir de message flash
        if (!$request->hasSession()) {
            return false;
        }

        $session = $request->getSession();

        // Seule une session Symfony complete a des messages flash
        if (!$session instanceof FlashBagAwareSessionInterface) {
            return false;
        }

        // Un seul type de message secret suffit
        foreach (self::SECRET_FLASH_TYPES as $secretFlashType) {
            // Si un message de ce type attend d'etre affiche, la page contiendra un mot de passe
            if ($session->getFlashBag()->has($secretFlashType)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Supprime un site (vhost, fichiers, base, utilisateur MariaDB, utilisateur du panel et compte FTP).
     * Reserve a l'admin. La confirmation est demandee cote navigateur avant l'envoi du formulaire.
     */
    #[Route('/sites/{id}/delete', name: 'site_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted(User::ROLE_ADMIN)]
    public function delete(Site $site, Request $request, SiteManager $siteManager, ActionLogger $actionLogger): Response
    {
        // Si le jeton anti-falsification est absent ou faux, la requete ne vient pas du panel : on refuse
        if (!$this->isCsrfTokenValid('delete-site-'.$site->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Requête refusée : jeton de sécurité invalide, recharge la page et recommence.');

            return $this->redirectToRoute('site_list', status: Response::HTTP_SEE_OTHER);
        }

        $siteDomain = $site->getDomain();
        $siteName = $site->getName();

        // Suppression du site, une erreur serveur est affichee dans la liste
        try {
            $siteManager->deleteSite($site);
            $actionLogger->logAction(ActionLogger::ACTION_SITE_DELETE, $siteName, true, 'Domaine : '.$siteDomain);
            $this->addFlash('success', sprintf('Le site %s a été supprimé.', $siteDomain));
        } catch (SiteProvisioningException $exception) {
            $actionLogger->logAction(ActionLogger::ACTION_SITE_DELETE, $siteName, false, $exception->getMessage());
            $this->addFlash('error', sprintf('La suppression de %s a échoué : %s', $siteDomain, $exception->getMessage()));
        }

        return $this->redirectToRoute('site_list', status: Response::HTTP_SEE_OTHER);
    }
}
