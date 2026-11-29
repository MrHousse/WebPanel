<?php

namespace App\Controller;

use App\Entity\User;
use App\Repository\ActionLogRepository;
use App\Service\ActionLogger;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Journal des actions faites dans le panel, reserve a l'admin.
 */
class ActionLogController extends AbstractController
{
    /**
     * Nombre maximum de lignes affichees.
     */
    private const int MAXIMUM_DISPLAYED_LOGS = 500;

    /**
     * Liste les dernieres actions faites par l'admin et les utilisateurs des sites.
     */
    #[Route('/admin/logs', name: 'admin_logs', methods: ['GET'])]
    #[IsGranted(User::ROLE_ADMIN)]
    public function list(ActionLogRepository $actionLogRepository): Response
    {
        return $this->render('action_log/list.html.twig', [
            'actionLogs' => $actionLogRepository->findLatestActionLogs(self::MAXIMUM_DISPLAYED_LOGS),
            'actionLabels' => ActionLogger::ACTION_LABELS,
            'maximumDisplayedLogs' => self::MAXIMUM_DISPLAYED_LOGS,
        ]);
    }
}
