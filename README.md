# WebPanel

Panel d'hébergement web pour AlmaLinux 9. Il permet de créer, suspendre, réactiver et supprimer des sites hébergés sur le serveur : pour chaque site, le panel prépare un utilisateur Unix et un pool php-fpm dédiés, le dossier, le vhost Apache, la base MariaDB, son utilisateur et un compte FTP.

Le panel est une application Symfony qui agit sur le système avec des droits limités. Un script installe et configure tout le serveur en une commande.

## Fonctionnalités

- **Connexion** : un compte administrateur qui gère tous les sites, et un compte par site qui ne voit que le sien. Blocage temporaire après 5 essais ratés.
- **Création d'un site** : utilisateur Unix `s_<nom>` et pool php-fpm dédiés, dossier `/var/www/sites/<nom>/public`, vhost Apache (domaine et www), base `site_<nom>` et son utilisateur, compte panel, compte FTP. Les mots de passe sont générés et affichés une seule fois, avec un bouton Copier. Si une étape échoue, les étapes déjà faites sont annulées.
- **Suspension** : page "site suspendu" (HTTP 503), droits MariaDB retirés et compte MariaDB verrouillé, connexions MariaDB, sessions FTP et scripts PHP en cours coupés, compte FTP et compte panel bloqués. Rien n'est supprimé.
- **Réactivation** : tout est remis en place avec les mêmes mots de passe.
- **Suppression** : vhost, fichiers, base, utilisateur MariaDB, compte panel et compte FTP.
- **FTP** : comptes virtuels vsftpd, chaque compte est enfermé dans le dossier de son site et agit en tant que l'utilisateur Unix du site. FTPS possible.
- **Etat des sites** : chaque site actif est testé en HTTP à l'affichage de la liste (Fonctionne, Suspendu, Erreur avec le détail).
- **Journal des actions** : connexions, créations, suspensions, suppressions... avec le compte, le résultat et l'adresse IP.
- **Documentation technique** intégrée, réservée à l'admin (`/admin/documentation`).
- **Interface** responsive, mode sombre automatique, confirmation avant chaque action critique.

## Stack technique

| Composant | Choix |
|---|---|
| Système | AlmaLinux 9 |
| Panel | Symfony 8.1, Twig, Stimulus (AssetMapper, sans build Node) |
| PHP | 8.4 (module AppStream) |
| Serveur web | Apache 2.4 + php-fpm |
| Base de données | MariaDB 10.5 (écoute locale uniquement) |
| FTP | vsftpd, comptes virtuels via PAM |

Tous les paquets viennent des dépôts officiels AlmaLinux. Seul Composer est téléchargé à part (installeur officiel, signature vérifiée).

## Installation

### Prérequis

- Un serveur AlmaLinux 9 (ou RHEL 9 et dérivés) avec systemd, et un accès root.
- SELinux en mode Permissive : la configuration n'a pas été validée avec SELinux actif, le script s'arrête s'il est en mode Enforcing.
- Un accès réseau aux dépôts AlmaLinux, à Packagist et à cdn.jsdelivr.net (dépendances PHP et JavaScript).

### Installer

```bash
git clone git@github.com:MrHousse/WebPanel.git /home/pannel
/home/pannel/deploy/install.sh --host <adresse_du_serveur>
```

Le script `deploy/install.sh` :

1. installe les paquets (Apache, PHP 8.4, MariaDB, vsftpd...) et Composer ;
2. crée l'utilisateur système `panel` ;
3. configure MariaDB : base `panel` et deux comptes dédiés, mots de passe aléatoires ;
4. écrit `.env.local` (secrets propres au serveur, lisible uniquement par `panel`) ;
5. configure Apache, php-fpm, sudo, vsftpd et la rotation des journaux à partir des modèles de `deploy/config/` ;
6. installe les dépendances, compile les assets, applique les migrations et prépare le cache ;
7. applique les droits sur les fichiers, démarre les services et ouvre les ports dans firewalld s'il est actif ;
8. crée le compte admin (identifiant et mot de passe demandés au clavier) ;
9. vérifie que le panel répond.

Options :

| Option | Rôle | Défaut |
|---|---|---|
| `--host ADRESSE` | Adresse par laquelle on joint le serveur (vhost du panel, adresse FTP) | Première IP de la machine |
| `--http-port PORT` | Port HTTP du panel et des sites | `7941` |
| `--ftp-port PORT` | Port de contrôle FTP | `2121` |
| `--admin NOM` | Identifiant de l'admin à créer s'il n'en existe aucun | demandé au clavier |

Le journal complet de chaque installation est écrit dans `/var/log/panel-install-<date>.log`.

Une fois l'installation terminée, le panel est accessible sur `http://<adresse_du_serveur>:7941`.

### Ports à ouvrir

| Port | Usage |
|---|---|
| 7941/tcp | Panel et sites (HTTP) |
| 2121/tcp | FTP (contrôle) |
| 30000-30009/tcp | FTP (mode passif) |

Si le serveur est derrière un NAT ou dans un conteneur, ces ports doivent aussi être redirigés.

### Mettre à jour

```bash
cd /home/pannel && git pull && deploy/install.sh --host <adresse_du_serveur>
```

Il faut relancer le script après chaque `git pull` : il remet à jour les dépendances, les assets compilés, le schéma de la base, le cache et les droits. Le script peut être relancé sans risque : la clé `APP_SECRET` est conservée, les sites existants ne sont pas touchés, et les mots de passe MariaDB du panel sont régénérés.

### Sans accès au dépôt

Sur un serveur qui a le projet, `deploy/build-archive.sh` crée une archive `/home/pannel-<date>.tar.gz` (sans dépendances, cache ni secrets). Sur le serveur cible :

```bash
tar -xzf pannel-XXXX.tar.gz pannel/deploy/install.sh --strip-components=2
./install.sh --host <adresse_du_serveur> /home/pannel-XXXX.tar.gz
```

## Fonctionnement sur le système

Le panel ne tourne jamais en root.

| Compte | Rôle et droits |
|---|---|
| `panel` (système) | Exécute le PHP du panel (pool php-fpm dédié, open_basedir limité à ses dossiers). Propriétaire du code et des comptes FTP. Ecrit les vhosts dans `/etc/httpd/sites.d`. Via sudo, peut **uniquement** lancer `apachectl configtest`, `apachectl graceful` et le helper des sites `/usr/local/sbin/panel-site-helper`. Ne peut pas lire les fichiers des sites. |
| `s_<nom>` (système) | Un par site : exécute le PHP du site (son propre pool, open_basedir limité à son dossier) et ses sessions FTP. Ne peut lire ni les autres sites ni le panel. |
| `apache` (système) | Processus Apache : lit la racine web des sites (groupe `apache`) et transmet le PHP aux pools. Aucun code de site ne tourne sous cet utilisateur. |
| `panel_app` (MariaDB) | Tous les droits sur la base `panel` uniquement. |
| `panel_provisioner` (MariaDB) | Crée les utilisateurs des sites, coupe leurs connexions (CONNECTION ADMIN) et gère uniquement les bases dont le nom commence par `site`. Aucun accès à la base `panel`. |
| `site_<nom>` (MariaDB) | Sur sa propre base uniquement : liste explicite de droits, sans `EVENT`. |

Avant chaque rechargement d'Apache, le panel teste la configuration. Si le test échoue, le vhost qu'il vient d'écrire est retiré et Apache n'est pas rechargé.

Les opérations système d'un site (utilisateur Unix, dossiers, pool php-fpm, lien FTP, arrêt des processus) passent toutes par le helper root `panel-site-helper` (source : `deploy/config/sbin/`), qui vérifie chaque argument par liste blanche. Après une mise à jour, `app:sync-sites` (lancée par `install.sh`) remet tous les sites existants à l'état attendu.

## Sécurité

- Requêtes SQL préparées. Pour les commandes que MariaDB refuse de paramétrer (CREATE, GRANT, REVOKE, DROP), les noms passent une liste blanche puis sont échappés, et seul le hash du mot de passe est inséré.
- Validation stricte des noms de sites et des domaines, jeton CSRF sur tous les formulaires, affichage échappé par Twig.
- Mots de passe hachés, limitation des essais de connexion, en-têtes de sécurité HTTP sur le panel. Déconnexion en POST avec jeton CSRF ; refus des comptes de sites suspendus seulement après vérification du mot de passe.
- Isolation des sites : un utilisateur Unix, un pool php-fpm et un open_basedir par site ; `.htaccess` limités (pas de `SetHandler`, `AddHandler` ni `Action`, `Options` restreint) ; `mod_status`, `mod_info` et `mod_lua` désactivés ; OPcache avec `validate_permission` et `restrict_api`.
- Aucun fichier du panel modifiable par un autre utilisateur, vhosts en 640, umask 0027 pour php-fpm.
- Pages affichant des mots de passe envoyées en `Cache-Control: no-store` et exclues du cache de Turbo.
- Confirmation dans le navigateur avant chaque action critique, et journal de toutes les actions (essais bloqués regroupés, pagination, purge après 90 jours).

Limites connues, à traiter avant un usage en production ouverte :

- L'utilisateur `panel` écrit les vhosts que root charge : une faille du panel donnerait la main sur le serveur.
- Le panel et le FTP sont en clair (pas de HTTPS, FTPS non obligatoire).
- SELinux doit être en mode Permissive.

## Organisation du projet

```
src/
  Controller/      pages et actions (sites, connexion, logs, documentation)
  Service/         SiteManager (orchestration et annulation), vhosts Apache, bases MariaDB,
                   dossiers, comptes FTP, vérification des sites, journal des actions
  Entity/          Site, User, ActionLog
  Security/        refus de connexion des sites suspendus
  EventSubscriber/ journal des connexions, déconnexion des sites suspendus
  Command/         app:create-admin, app:sync-sites, app:purge-action-logs
templates/         pages Twig et modèles des vhosts Apache (templates/apache/)
assets/            CSS et contrôleurs Stimulus (confirmation, bouton Copier, menu)
migrations/        migrations Doctrine de la base panel
deploy/
  install.sh       installation et mise à jour du serveur
  build-archive.sh archive pour un serveur sans accès au dépôt
  config/          modèles des fichiers de configuration système, helper root (config/sbin/)
tests/             tests PHPUnit (base SQLite jetable)
```

## Commandes utiles

Depuis `/home/pannel` :

```bash
sudo -u panel php bin/console app:create-admin <identifiant>   # créer un admin ou changer son mot de passe
sudo -u panel php bin/console asset-map:compile                # recompiler CSS et JS (obligatoire en prod après une modification de assets/)
sudo -u panel php bin/console cache:clear                      # vider le cache
sudo -u panel php bin/console doctrine:migrations:migrate      # appliquer les migrations
sudo -u panel php bin/console app:sync-sites                   # resynchroniser la configuration système de tous les sites
sudo -u panel php bin/console app:purge-action-logs            # purger le journal des actions (fait chaque nuit par un timer systemd)
sudo -u panel php bin/phpunit                                  # lancer les tests
```

Le schéma de la base évolue uniquement par migrations Doctrine (`make:migration` puis `doctrine:migrations:migrate`).

Toute modification de la configuration système (Apache, php-fpm, vsftpd...) doit aussi être reportée dans `deploy/config/`, sinon une réinstallation l'effacera.

## Journaux et dépannage

| Fichier | Contenu |
|---|---|
| `/home/pannel/var/log/prod.log` | Erreurs Symfony du panel |
| `/home/pannel/var/log/php-error.log` | Erreurs PHP du panel |
| `/var/log/httpd/panel-error.log` | Erreurs Apache du panel |
| `/var/log/httpd/sites/<nom>-error.log` | Erreurs Apache de chaque site |
| `/var/www/sites/<nom>/logs/php-error.log` | Erreurs PHP de chaque site |
| `/var/log/vsftpd.log` | Connexions et transferts FTP |
| `/var/log/panel-install-<date>.log` | Journal de chaque installation |

Le panel s'affiche sans mise en forme : relancer `asset-map:compile` puis `cache:clear`. Les autres cas courants sont décrits dans la documentation intégrée au panel (`/admin/documentation`, section Dépannage).

## Feuille de route

- Choix de la version de PHP par site (chaque site a déjà son propre pool php-fpm).
- Vhosts écrits par le helper root plutôt que par l'utilisateur `panel`.
- HTTPS automatique avec Let's Encrypt.
- SFTP ou FTPS obligatoire.
- Affichage de l'espace disque utilisé par site (fichiers et base de données).
- Etendre les tests automatisés (la gestion système des sites est testée à la main sur le serveur).
