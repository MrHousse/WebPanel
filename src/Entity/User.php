<?php

namespace App\Entity;

use App\Repository\UserRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Un utilisateur du panel : soit l'admin (gere tous les sites), soit l'utilisateur d'un site (ne voit que son site).
 */
#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: '`user`')]
#[UniqueEntity(fields: ['username'], message: 'Cet identifiant est déjà utilisé.')]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    /**
     * Role de l'admin : acces a tous les sites, creation et suppression.
     */
    public const string ROLE_ADMIN = 'ROLE_ADMIN';

    /**
     * Role de l'utilisateur d'un site : acces a son site uniquement.
     */
    public const string ROLE_SITE_USER = 'ROLE_SITE_USER';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /**
     * Identifiant de connexion (pour l'utilisateur d'un site : le nom du site).
     */
    #[ORM\Column(length: 180, unique: true)]
    private ?string $username = null;

    /**
     * Roles en plus de ROLE_USER (ROLE_ADMIN ou ROLE_SITE_USER).
     *
     * @var list<string>
     */
    #[ORM\Column]
    private array $roles = [];

    /**
     * Mot de passe hache (jamais le mot de passe en clair).
     */
    #[ORM\Column]
    private ?string $password = null;

    /**
     * Site rattache a l'utilisateur (vide pour l'admin).
     * La base supprime l'utilisateur automatiquement quand son site est supprime.
     */
    #[ORM\OneToOne(inversedBy: 'user')]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?Site $site = null;

    /**
     * Retourne l'identifiant de l'utilisateur en base.
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * Retourne l'identifiant de connexion.
     */
    public function getUsername(): ?string
    {
        return $this->username;
    }

    /**
     * Definit l'identifiant de connexion.
     */
    public function setUsername(string $username): static
    {
        $this->username = $username;

        return $this;
    }

    /**
     * Identifiant utilise par Symfony pour retrouver l'utilisateur a la connexion.
     */
    public function getUserIdentifier(): string
    {
        return (string) $this->username;
    }

    /**
     * Retourne les roles de l'utilisateur, ROLE_USER etant toujours present.
     *
     * @return list<string>
     */
    public function getRoles(): array
    {
        $roles = $this->roles;
        $roles[] = 'ROLE_USER';

        return array_values(array_unique($roles));
    }

    /**
     * Definit les roles de l'utilisateur.
     *
     * @param list<string> $roles
     */
    public function setRoles(array $roles): static
    {
        $this->roles = $roles;

        return $this;
    }

    /**
     * Indique si l'utilisateur est l'admin du panel.
     */
    public function isAdmin(): bool
    {
        return in_array(self::ROLE_ADMIN, $this->roles, true);
    }

    /**
     * Retourne le mot de passe hache.
     */
    public function getPassword(): ?string
    {
        return $this->password;
    }

    /**
     * Definit le mot de passe hache.
     */
    public function setPassword(string $password): static
    {
        $this->password = $password;

        return $this;
    }

    /**
     * Retourne le site rattache a l'utilisateur (null pour l'admin).
     */
    public function getSite(): ?Site
    {
        return $this->site;
    }

    /**
     * Rattache l'utilisateur a un site.
     */
    public function setSite(?Site $site): static
    {
        $this->site = $site;

        return $this;
    }

    /**
     * Evite de stocker le hash complet du mot de passe dans la session.
     */
    public function __serialize(): array
    {
        $data = (array) $this;
        $data["\0".self::class."\0password"] = hash('crc32c', (string) $this->password);

        return $data;
    }
}
