<?php

namespace App\Entity;

use App\Repository\SiteRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Un site heberge sur le serveur : un vhost Apache, un dossier de fichiers,
 * une base de donnees et un utilisateur de base de donnees.
 */
#[ORM\Entity(repositoryClass: SiteRepository::class)]
#[UniqueEntity(fields: ['name'], message: 'Un site porte déjà ce nom.')]
#[UniqueEntity(fields: ['domain'], message: 'Ce domaine est déjà utilisé par un autre site.')]
class Site
{
    /**
     * Prefixe commun des bases et utilisateurs MariaDB des sites.
     * Le compte MariaDB du panel n'a des droits que sur les bases qui commencent par "site".
     */
    public const string DATABASE_PREFIX = 'site_';

    /**
     * Prefixe des utilisateurs Unix des sites (s_<nom>, 32 caracteres maximum pour Linux).
     * Doit correspondre a SITE_USER_PREFIX dans deploy/config/sbin/panel-site-helper.
     */
    public const string SYSTEM_USER_PREFIX = 's_';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /**
     * Nom technique du site : sert pour le dossier, le fichier vhost, la base et l'utilisateur MariaDB.
     * Uniquement des minuscules et des chiffres pour etre utilisable partout sans risque
     * (dossier, conf Apache, SQL). Le \z en fin de regex interdit aussi un retour a la ligne final.
     */
    #[ORM\Column(length: 30, unique: true)]
    #[Assert\NotBlank(message: 'Le nom est obligatoire.')]
    #[Assert\Regex(
        pattern: '/^[a-z][a-z0-9]{2,29}\z/',
        message: 'Le nom doit faire de 3 à 30 caractères, commencer par une lettre et ne contenir que des lettres minuscules et des chiffres.',
    )]
    private ?string $name = null;

    /**
     * Domaine principal du site (ex : monsite.fr). Le vhost repond aussi sur www.monsite.fr.
     * La regex n'autorise que lettres, chiffres, points et tirets : rien qui puisse modifier la conf Apache.
     */
    #[ORM\Column(length: 253, unique: true)]
    #[Assert\NotBlank(message: 'Le domaine est obligatoire.')]
    #[Assert\Regex(
        pattern: '/^(?=.{4,253}\z)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/',
        message: 'Le domaine n\'est pas valide (exemple attendu : monsite.fr, en minuscules, sans http:// ni www).',
    )]
    #[Assert\Regex(
        pattern: '/^www\./',
        match: false,
        message: 'Saisis le domaine sans www : le vhost répond automatiquement sur www.',
    )]
    private ?string $domain = null;

    #[ORM\Column]
    private ?\DateTimeImmutable $createdAt = null;

    /**
     * Site suspendu : vhost remplace par la page "site suspendu", droits MariaDB retires,
     * connexion au panel refusee. Rien n'est supprime.
     */
    #[ORM\Column(options: ['default' => false])]
    private bool $suspended = false;

    /**
     * Hash (crypt SHA-512) du mot de passe du compte FTP du site, vide si le site n'a pas encore de compte FTP.
     * Le mot de passe en clair n'est jamais stocke : il est affiche une seule fois a sa creation.
     */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $ftpPasswordHash = null;

    /**
     * Utilisateur du panel rattache a ce site (un seul utilisateur par site).
     * Il est supprime en meme temps que le site.
     */
    #[ORM\OneToOne(mappedBy: 'site', cascade: ['remove'])]
    private ?User $user = null;

    /**
     * Initialise la date de creation au moment ou le site est instancie.
     */
    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    /**
     * Retourne l'identifiant du site en base.
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * Retourne le nom technique du site.
     */
    public function getName(): ?string
    {
        return $this->name;
    }

    /**
     * Definit le nom technique du site (converti en minuscules et sans espaces autour).
     */
    public function setName(?string $name): static
    {
        $this->name = null === $name ? null : strtolower(trim($name));

        return $this;
    }

    /**
     * Retourne le domaine principal du site.
     */
    public function getDomain(): ?string
    {
        return $this->domain;
    }

    /**
     * Definit le domaine principal du site (converti en minuscules et sans espaces autour).
     */
    public function setDomain(?string $domain): static
    {
        $this->domain = null === $domain ? null : strtolower(trim($domain));

        return $this;
    }

    /**
     * Retourne la date de creation du site.
     */
    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * Indique si le site est suspendu.
     */
    public function isSuspended(): bool
    {
        return $this->suspended;
    }

    /**
     * Marque le site comme suspendu ou actif.
     */
    public function setSuspended(bool $suspended): static
    {
        $this->suspended = $suspended;

        return $this;
    }

    /**
     * Retourne le hash du mot de passe FTP du site (null si pas de compte FTP).
     */
    public function getFtpPasswordHash(): ?string
    {
        return $this->ftpPasswordHash;
    }

    /**
     * Definit le hash du mot de passe FTP du site.
     */
    public function setFtpPasswordHash(?string $ftpPasswordHash): static
    {
        $this->ftpPasswordHash = $ftpPasswordHash;

        return $this;
    }

    /**
     * Indique si le site a un compte FTP.
     */
    public function hasFtpAccount(): bool
    {
        return null !== $this->ftpPasswordHash;
    }

    /**
     * Retourne l'identifiant FTP du site (identique au nom du site).
     */
    public function getFtpUser(): ?string
    {
        return $this->name;
    }

    /**
     * Retourne l'utilisateur du panel rattache au site.
     */
    public function getUser(): ?User
    {
        return $this->user;
    }

    /**
     * Rattache un utilisateur du panel au site (et le site a l'utilisateur).
     */
    public function setUser(?User $user): static
    {
        // Si un utilisateur est donne, on renseigne aussi le lien dans l'autre sens
        if (null !== $user) {
            $user->setSite($this);
        }

        $this->user = $user;

        return $this;
    }

    /**
     * Retourne le nom de la base MariaDB du site (ex : site_monsite).
     */
    public function getDatabaseName(): string
    {
        return self::DATABASE_PREFIX.$this->name;
    }

    /**
     * Retourne le nom de l'utilisateur MariaDB du site (identique au nom de la base).
     */
    public function getDatabaseUser(): string
    {
        return self::DATABASE_PREFIX.$this->name;
    }

    /**
     * Retourne l'utilisateur Unix du site (ex : s_monsite), sous lequel tournent son PHP et son compte FTP.
     */
    public function getSystemUser(): string
    {
        return self::SYSTEM_USER_PREFIX.$this->name;
    }

    /**
     * Retourne le socket du pool php-fpm du site (ex : /run/php-fpm/site-monsite.sock), cree par le helper root.
     */
    public function getPhpFpmSocketPath(): string
    {
        return '/run/php-fpm/site-'.$this->name.'.sock';
    }
}
