<?php

namespace App\Service;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Enregistre les actions faites dans le panel dans la table action_log (visible par l'admin sur /admin/logs).
 *
 * L'ecriture se fait par une requete preparee directe, independante de Doctrine ORM : un journal n'enregistre
 * jamais par erreur une modification en cours, et une erreur d'ecriture du journal ne fait jamais echouer l'action.
 */
class ActionLogger
{
    public const string ACTION_LOGIN = 'connexion';
    public const string ACTION_LOGIN_FAILURE = 'connexion_refusee';
    public const string ACTION_LOGIN_THROTTLED = 'connexion_bloquee';
    public const string ACTION_LOGOUT = 'deconnexion';
    public const string ACTION_SITE_CREATE = 'creation_site';
    public const string ACTION_SITE_SUSPEND = 'suspension_site';
    public const string ACTION_SITE_REACTIVATE = 'reactivation_site';
    public const string ACTION_SITE_DELETE = 'suppression_site';
    public const string ACTION_FTP_PASSWORD = 'mot_de_passe_ftp';

    /**
     * Libelles affiches dans la page des logs pour chaque code d'action.
     */
    public const array ACTION_LABELS = [
        self::ACTION_LOGIN => 'Connexion',
        self::ACTION_LOGIN_FAILURE => 'Connexion refusée',
        self::ACTION_LOGIN_THROTTLED => 'Connexion bloquée (trop d\'essais)',
        self::ACTION_LOGOUT => 'Déconnexion',
        self::ACTION_SITE_CREATE => 'Création de site',
        self::ACTION_SITE_SUSPEND => 'Suspension de site',
        self::ACTION_SITE_REACTIVATE => 'Réactivation de site',
        self::ACTION_SITE_DELETE => 'Suppression de site',
        self::ACTION_FTP_PASSWORD => 'Mot de passe FTP',
    ];

    /**
     * Recoit la connexion a la base du panel et les outils pour connaitre l'utilisateur et sa requete.
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly Security $security,
        private readonly RequestStack $requestStack,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Enregistre une action. Sans identifiant donne, on prend celui de l'utilisateur connecte.
     */
    public function logAction(string $action, ?string $siteName = null, bool $success = true, ?string $details = null, ?string $username = null): void
    {
        // Si aucun identifiant n'est donne, on prend celui du compte connecte (ou "inconnu")
        if (null === $username) {
            $username = $this->security->getUser()?->getUserIdentifier() ?? 'inconnu';
        }

        // Ecriture du journal par requete preparee, une erreur est seulement signalee dans les logs techniques
        try {
            $this->connection->insert('action_log', [
                'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                'username' => mb_substr($username, 0, 180),
                'action' => $action,
                'site_name' => $siteName,
                'success' => $success ? 1 : 0,
                'details' => $details,
                'ip_address' => $this->requestStack->getMainRequest()?->getClientIp(),
            ]);
        } catch (\Throwable $exception) {
            $this->logger->error('Ecriture du journal des actions impossible', ['action' => $action, 'erreur' => $exception->getMessage()]);
        }
    }
}
