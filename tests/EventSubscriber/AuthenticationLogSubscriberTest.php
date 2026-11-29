<?php

namespace App\Tests\EventSubscriber;

use App\EventSubscriber\AuthenticationLogSubscriber;
use App\Service\ActionLogger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Verifie le regroupement des essais de connexion bloques par la limite de tentatives dans le journal.
 */
class AuthenticationLogSubscriberTest extends TestCase
{
    /**
     * Plusieurs essais bloques du meme identifiant et de la meme IP ne donnent qu'une seule ligne.
     */
    public function testThrottledFailuresAreLoggedOncePerUsernameAndIp(): void
    {
        $loggedActions = [];
        $subscriber = $this->createSubscriber($loggedActions);

        // Dix essais bloques identiques, comme un robot qui insiste
        for ($attemptNumber = 0; $attemptNumber < 10; ++$attemptNumber) {
            $subscriber->logLoginFailure($this->createLoginFailureEvent('admin', '203.0.113.5', new TooManyLoginAttemptsAuthenticationException(1)));
        }

        $this->assertSame([ActionLogger::ACTION_LOGIN_THROTTLED], $loggedActions);
    }

    /**
     * Un autre identifiant ou une autre IP ouvre sa propre ligne.
     */
    public function testThrottledFailuresAreSeparatedByUsernameAndIp(): void
    {
        $loggedActions = [];
        $subscriber = $this->createSubscriber($loggedActions);

        $subscriber->logLoginFailure($this->createLoginFailureEvent('admin', '203.0.113.5', new TooManyLoginAttemptsAuthenticationException(1)));
        $subscriber->logLoginFailure($this->createLoginFailureEvent('autre', '203.0.113.5', new TooManyLoginAttemptsAuthenticationException(1)));
        $subscriber->logLoginFailure($this->createLoginFailureEvent('admin', '198.51.100.7', new TooManyLoginAttemptsAuthenticationException(1)));

        $this->assertCount(3, $loggedActions);
    }

    /**
     * Les autres refus (mauvais mot de passe) restent journalises un par un.
     */
    public function testOrdinaryFailuresAreAllLogged(): void
    {
        $loggedActions = [];
        $subscriber = $this->createSubscriber($loggedActions);

        // Trois mauvais mots de passe, chacun doit apparaitre dans le journal
        for ($attemptNumber = 0; $attemptNumber < 3; ++$attemptNumber) {
            $subscriber->logLoginFailure($this->createLoginFailureEvent('admin', '203.0.113.5', new BadCredentialsException()));
        }

        $this->assertSame(array_fill(0, 3, ActionLogger::ACTION_LOGIN_FAILURE), $loggedActions);
    }

    /**
     * Cree l'abonne avec un faux journal qui note chaque code d'action recu et un cache en memoire.
     *
     * @param string[] $loggedActions
     */
    private function createSubscriber(array &$loggedActions): AuthenticationLogSubscriber
    {
        $actionLogger = $this->createStub(ActionLogger::class);
        $actionLogger->method('logAction')->willReturnCallback(
            static function (string $action) use (&$loggedActions): void {
                $loggedActions[] = $action;
            },
        );
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        return new AuthenticationLogSubscriber($actionLogger, $translator, new ArrayAdapter());
    }

    /**
     * Cree l'evenement d'echec de connexion d'un formulaire envoye avec l'identifiant et l'IP donnes.
     */
    private function createLoginFailureEvent(string $username, string $clientIp, AuthenticationException $exception): LoginFailureEvent
    {
        $request = Request::create('/login', 'POST', ['_username' => $username], server: ['REMOTE_ADDR' => $clientIp]);

        return new LoginFailureEvent($exception, $this->createStub(AuthenticatorInterface::class), $request, null, 'main');
    }
}
