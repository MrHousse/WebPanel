<?php

namespace App\Entity;

use App\Repository\ActionLogRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Une ligne du journal des actions faites dans le panel (connexions, creations, suspensions, suppressions...).
 * L'identifiant et le site sont stockes en texte : la ligne reste lisible meme apres la suppression du compte ou du site.
 */
#[ORM\Entity(repositoryClass: ActionLogRepository::class)]
#[ORM\Index(columns: ['created_at'])]
class ActionLog
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    private ?\DateTimeImmutable $createdAt = null;

    /**
     * Identifiant du compte qui a fait l'action (ou celui saisi pour une connexion ratee).
     */
    #[ORM\Column(length: 180)]
    private ?string $username = null;

    /**
     * Code de l'action (voir les constantes de ActionLogger).
     */
    #[ORM\Column(length: 50)]
    private ?string $action = null;

    /**
     * Nom du site concerne, vide pour les actions qui ne concernent pas un site (connexion, deconnexion).
     */
    #[ORM\Column(length: 30, nullable: true)]
    private ?string $siteName = null;

    #[ORM\Column]
    private bool $success = true;

    /**
     * Precisions : message d'erreur, domaine du site...
     */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $details = null;

    #[ORM\Column(length: 45, nullable: true)]
    private ?string $ipAddress = null;

    /**
     * Retourne l'identifiant de la ligne.
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * Retourne la date de l'action.
     */
    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * Retourne l'identifiant du compte qui a fait l'action.
     */
    public function getUsername(): ?string
    {
        return $this->username;
    }

    /**
     * Retourne le code de l'action.
     */
    public function getAction(): ?string
    {
        return $this->action;
    }

    /**
     * Retourne le nom du site concerne.
     */
    public function getSiteName(): ?string
    {
        return $this->siteName;
    }

    /**
     * Indique si l'action a reussi.
     */
    public function isSuccess(): bool
    {
        return $this->success;
    }

    /**
     * Retourne les precisions de l'action.
     */
    public function getDetails(): ?string
    {
        return $this->details;
    }

    /**
     * Retourne l'adresse IP d'ou venait la requete.
     */
    public function getIpAddress(): ?string
    {
        return $this->ipAddress;
    }
}
