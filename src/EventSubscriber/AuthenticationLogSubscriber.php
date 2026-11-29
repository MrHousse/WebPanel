<?php

namespace App\EventSubscriber;

use App\Service\ActionLogger;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Journalise les connexions reussies, les connexions refusees et les deconnexions.
 */
class AuthenticationLogSubscriber implements EventSubscriberInterface
{
    /**
     * Recoit le service d'ecriture du journal et le traducteur (raison du refus en francais).
     */
    public function __construct(
        private readonly ActionLogger $actionLogger,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * Evenements de securite ecoutes.
     */
    public static function getSubscribedEvents(): array
    {
        return [
            LoginSuccessEvent::class => 'logLoginSuccess',
            LoginFailureEvent::class => 'logLoginFailure',
            LogoutEvent::class => 'logLogout',
        ];
    }

    /**
     * Journalise une connexion reussie.
     */
    public function logLoginSuccess(LoginSuccessEvent $event): void
    {
        $this->actionLogger->logAction(ActionLogger::ACTION_LOGIN, username: $event->getUser()->getUserIdentifier());
    }

    /**
     * Journalise une connexion refusee avec l'identifiant saisi et la raison.
     */
    public function logLoginFailure(LoginFailureEvent $event): void
    {
        $username = (string) $event->getRequest()->request->get('_username', 'inconnu');
        $exception = $event->getException();
        $reason = $this->translator->trans($exception->getMessageKey(), $exception->getMessageData(), 'security');
        $this->actionLogger->logAction(ActionLogger::ACTION_LOGIN_FAILURE, success: false, details: $reason, username: $username);
    }

    /**
     * Journalise une deconnexion (volontaire ou forcee par la suspension du site).
     */
    public function logLogout(LogoutEvent $event): void
    {
        $username = $event->getToken()?->getUserIdentifier();

        // Si personne n'etait connecte, il n'y a rien a journaliser
        if (null === $username) {
            return;
        }

        $this->actionLogger->logAction(ActionLogger::ACTION_LOGOUT, username: $username);
    }
}
