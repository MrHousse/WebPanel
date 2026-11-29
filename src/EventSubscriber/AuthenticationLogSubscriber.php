<?php

namespace App\EventSubscriber;

use App\Service\ActionLogger;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Journalise les connexions reussies, les connexions refusees et les deconnexions.
 *
 * Les essais bloques par la limite de tentatives (login_throttling) sont regroupes : une seule ligne par
 * identifiant et par adresse IP pendant THROTTLED_LOG_WINDOW_SECONDS, pour qu'un robot ne puisse pas remplir
 * le journal et faire disparaitre les vraies actions de la page des logs.
 */
class AuthenticationLogSubscriber implements EventSubscriberInterface
{
    /**
     * Duree pendant laquelle un seul essai bloque est journalise par identifiant et par IP
     * (identique a l'intervalle de login_throttling dans security.yaml).
     */
    public const int THROTTLED_LOG_WINDOW_SECONDS = 60;

    /**
     * Recoit le service d'ecriture du journal, le traducteur (raison du refus en francais)
     * et le cache de l'application (memorise les essais bloques deja journalises).
     */
    public function __construct(
        private readonly ActionLogger $actionLogger,
        private readonly TranslatorInterface $translator,
        private readonly CacheItemPoolInterface $cache,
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
     * Un essai bloque par la limite de tentatives n'est journalise qu'une fois par identifiant, IP et fenetre.
     */
    public function logLoginFailure(LoginFailureEvent $event): void
    {
        $username = (string) $event->getRequest()->request->get('_username', 'inconnu');
        $exception = $event->getException();
        $reason = $this->translator->trans($exception->getMessageKey(), $exception->getMessageData(), 'security');

        // Si l'essai a ete bloque par la limite de tentatives, il est regroupe avec les precedents
        if ($exception instanceof TooManyLoginAttemptsAuthenticationException) {
            $this->logThrottledLoginOncePerWindow($username, (string) $event->getRequest()->getClientIp(), $reason);

            return;
        }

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

    /**
     * Ecrit une seule ligne "connexion bloquee" par identifiant et par IP pendant la fenetre :
     * les essais suivants de la meme fenetre ne sont pas journalises.
     */
    private function logThrottledLoginOncePerWindow(string $username, string $clientIp, string $reason): void
    {
        // Cle de cache sans caractere reserve : empreinte de l'identifiant (en minuscules) et de l'IP
        $cacheKey = 'throttled_login_'.hash('sha256', mb_strtolower($username).'|'.$clientIp);
        $cacheItem = $this->cache->getItem($cacheKey);

        // Si un essai bloque a deja ete journalise dans cette fenetre, on n'ajoute pas de ligne
        if ($cacheItem->isHit()) {
            return;
        }

        $cacheItem->set(true);
        $cacheItem->expiresAfter(self::THROTTLED_LOG_WINDOW_SECONDS);
        $this->cache->save($cacheItem);

        $this->actionLogger->logAction(
            ActionLogger::ACTION_LOGIN_THROTTLED,
            success: false,
            details: sprintf('%s (les essais suivants pendant %d secondes ne sont pas journalisés)', $reason, self::THROTTLED_LOG_WINDOW_SECONDS),
            username: $username,
        );
    }
}
