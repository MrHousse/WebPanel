<?php

namespace App\Controller;

use App\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Documentation technique du panel, reservee a l'admin.
 */
class DocumentationController extends AbstractController
{
    /**
     * Affiche la documentation technique avec les valeurs de configuration reellement utilisees par le panel.
     */
    #[Route('/admin/documentation', name: 'admin_documentation', methods: ['GET'])]
    #[IsGranted(User::ROLE_ADMIN)]
    public function show(
        #[Autowire('%kernel.project_dir%')]
        string $projectDirectory,
        #[Autowire('%env(APACHE_SITES_CONF_DIR)%')]
        string $vhostDirectory,
        #[Autowire('%env(int:APACHE_HTTP_PORT)%')]
        int $httpPort,
        #[Autowire('%env(SITES_ROOT_DIR)%')]
        string $sitesRootDirectory,
        #[Autowire('%env(SUSPENDED_PAGE_DIR)%')]
        string $suspendedPageDirectory,
        #[Autowire('%env(FTP_VIRTUAL_USERS_DIR)%')]
        string $ftpUsersDirectory,
        #[Autowire('%env(FTP_HOST)%')]
        string $ftpHost,
        #[Autowire('%env(int:FTP_PORT)%')]
        int $ftpPort,
        #[Autowire('%env(int:ACTION_LOG_RETENTION_DAYS)%')]
        int $actionLogRetentionDays,
    ): Response {
        return $this->render('documentation/show.html.twig', [
            'configuration' => [
                'projectDirectory' => $projectDirectory,
                'vhostDirectory' => $vhostDirectory,
                'httpPort' => $httpPort,
                'sitesRootDirectory' => $sitesRootDirectory,
                'suspendedPageDirectory' => $suspendedPageDirectory,
                'ftpUsersDirectory' => $ftpUsersDirectory,
                'ftpHost' => $ftpHost,
                'ftpPort' => $ftpPort,
                'actionLogRetentionDays' => $actionLogRetentionDays,
            ],
        ]);
    }
}
