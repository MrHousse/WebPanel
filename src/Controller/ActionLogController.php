<?php

namespace App\Controller;

use App\Entity\User;
use App\Repository\ActionLogRepository;
use App\Service\ActionLogger;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Journal des actions faites dans le panel, reserve a l'admin.
 */
class ActionLogController extends AbstractController
{
    /**
     * Nombre de lignes affichees par page.
     */
    private const int LOGS_PER_PAGE = 50;

    /**
     * Liste les actions faites par l'admin et les utilisateurs des sites, page par page (?page=2...).
     */
    #[Route('/admin/logs', name: 'admin_logs', methods: ['GET'])]
    #[IsGranted(User::ROLE_ADMIN)]
    public function list(
        ActionLogRepository $actionLogRepository,
        #[Autowire('%env(int:ACTION_LOG_RETENTION_DAYS)%')]
        int $retentionDays,
        #[MapQueryParameter(options: ['min_range' => 1])]
        int $page = 1,
    ): Response {
        $totalLogsCount = $actionLogRepository->countActionLogs();
        $pageCount = max(1, (int) ceil($totalLogsCount / self::LOGS_PER_PAGE));

        // Si la page demandee n'existe pas (journal purge entre-temps), on renvoie vers la derniere page
        if ($page > $pageCount) {
            return $this->redirectToRoute('admin_logs', ['page' => $pageCount]);
        }

        return $this->render('action_log/list.html.twig', [
            'actionLogs' => $actionLogRepository->findActionLogsPage($page, self::LOGS_PER_PAGE),
            'actionLabels' => ActionLogger::ACTION_LABELS,
            'currentPage' => $page,
            'pageCount' => $pageCount,
            'totalLogsCount' => $totalLogsCount,
            'retentionDays' => $retentionDays,
        ]);
    }
}
