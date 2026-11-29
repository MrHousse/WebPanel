#!/usr/bin/env bash
#
# Script d'installation (et de mise a jour) du panel d'hebergement
#
# Utilisation (en root, sur AlmaLinux / RHEL 9) :
#   ./install.sh [options] [SOURCE]
#
# Installation et mise a jour avec git (cas normal) :
#   git clone <depot> /home/pannel
#   /home/pannel/deploy/install.sh --host <adresse>
#   Mise a jour : cd /home/pannel && git pull && deploy/install.sh --host <adresse>
#   Le projet est alors installe sur place : le script ne copie ni ne deplace le code (git s'en charge).
#   Relancer le script apres chaque git pull : il remet les droits, les dependances, les assets et le cache a jour.
#
# SOURCE (facultatif) : ce qui est installe dans /home/pannel
#   - rien          : le projet qui contient ce script (le clone git)
#   - un dossier    : un projet du panel place ailleurs, copie dans /home/pannel
#   - une archive   : /home/pannel-XXXX.tar.gz creee par deploy/build-archive.sh (serveur sans acces au depot)
#
# Options :
#   --host ADRESSE      adresse (IP ou nom) par laquelle on joint le serveur : nom du vhost du panel,
#                       adresse FTP passive et adresse FTP affichee (defaut : premiere IP de la machine)
#   --http-port PORT    port HTTP d'Apache pour le panel et les sites (defaut : 7941)
#   --ftp-port PORT     port de controle FTP (defaut : 2121)
#   --admin NOM         identifiant du compte admin a creer s'il n'existe aucun admin
#   -h, --help          affiche cette aide
#
# Si le script est lance seul (extrait d'une archive, sans le projet autour), la plus recente
# /home/pannel-*.tar.gz est utilisee.
#
# Le script peut etre relance sans risque :
#   - installation depuis un dossier ou une archive : l'ancienne version du panel est deplacee
#     dans <dossier>.old-<date> (pas supprimee) ;
#   - installation sur place : le code n'est pas touche, seuls les fichiers generes sont refaits ;
#   - la cle APP_SECRET existante est conservee ;
#   - les sites deja crees gardent leurs fichiers, bases et comptes FTP ; leur configuration systeme
#     (utilisateur Unix, pool php-fpm, vhost, droits MariaDB) est resynchronisee avec app:sync-sites ;
#   - les mots de passe MariaDB du panel sont regeneres et reecrits dans .env.local.
#
# Journal complet de chaque execution : /var/log/panel-install-<date>.log

set -Eeuo pipefail

# ---------------------------------------------------------------------------
# Parametres
# ---------------------------------------------------------------------------

# Dossier d'installation du panel (reference dans le vhost du panel et dans la doc)
readonly INSTALL_DIR="/home/pannel"
# Utilisateur systeme qui fait tourner le panel (pool php-fpm, proprietaire des fichiers des sites)
readonly PANEL_USER="panel"
# Base de donnees du panel et comptes MariaDB utilises par le panel
readonly PANEL_DATABASE="panel"
readonly PANEL_DATABASE_USER="panel_app"
readonly PROVISIONER_DATABASE_USER="panel_provisioner"
# Dossiers systeme utilises par le panel (doivent correspondre au fichier .env du projet)
readonly SITES_CONF_DIR="/etc/httpd/sites.d"
readonly SITES_ROOT_DIR="/var/www/sites"
readonly SUSPENDED_PAGE_DIR="/var/www/suspended"
readonly SITES_LOG_DIR="/var/log/httpd/sites"
readonly FTP_VIRTUAL_USERS_DIR="/etc/vsftpd/virtual"
readonly FTP_SSL_DIR="/etc/vsftpd/ssl"
# Un fichier par compte FTP (guest_username=s_<nom>), ecrit par le helper root
readonly FTP_USER_CONF_DIR="/etc/vsftpd/user_conf"
# Helper root appele par le panel via sudo, et modele de pool php-fpm des sites qu'il utilise
readonly SITE_HELPER_BIN="/usr/local/sbin/panel-site-helper"
readonly SITE_POOL_TEMPLATE="/usr/local/share/panel/site-pool.conf"
# Modules Apache desactives : ils executeraient du code ou afficheraient des informations sur tous les sites
# (un .htaccess peut choisir un handler avec RewriteRule [H=...], par exemple server-status ou lua-script)
readonly DISABLED_APACHE_MODULES=(status_module info_module lua_module)
readonly PANEL_SESSION_DIR="/var/lib/php/session-panel"
# Plage des ports FTP passifs (doit correspondre a vsftpd.conf)
readonly FTP_PASSIVE_PORT_MIN="30000"
readonly FTP_PASSIVE_PORT_MAX="30009"
# Composer installe hors depots (absent d'AppStream)
readonly COMPOSER_BIN="/usr/local/bin/composer"
# Paquets necessaires, tous issus des depots officiels AlmaLinux (BaseOS / AppStream)
readonly PACKAGES=(
    httpd
    php-fpm php-cli php-common php-intl php-mbstring php-mysqlnd php-opcache php-pdo php-pecl-zip php-process php-xml
    mariadb-server
    vsftpd libdb-utils
    sudo openssl unzip tar acl git
)

# Valeurs par defaut des options (modifiables en ligne de commande)
PANEL_HOST=""
HTTP_PORT="7941"
FTP_PORT="2121"
ADMIN_NAME=""
SOURCE_PATH=""

# Variables remplies pendant l'installation
WORK_DIR=""
SOURCE_DIR=""
IN_PLACE="false"
APP_SECRET=""
PANEL_DATABASE_PASSWORD=""
PROVISIONER_DATABASE_PASSWORD=""
MARIADB_SERVER_VERSION=""
BACKUP_DIR=""
INSTALL_DATE="$(date +%Y%m%d-%H%M%S)"
readonly INSTALL_DATE
readonly LOG_FILE="/var/log/panel-install-${INSTALL_DATE}.log"

# ---------------------------------------------------------------------------
# Fonctions utilitaires
# ---------------------------------------------------------------------------

# Affiche le titre d'une etape
print_step() {
    echo
    echo "==> $*"
}

# Affiche une information secondaire
print_info() {
    echo "    $*"
}

# Affiche une erreur et arrete le script
fail() {
    echo
    echo "ERREUR : $*" >&2
    exit 1
}

# Appelee automatiquement si une commande echoue : indique la ligne en cause et ou lire le journal
on_error() {
    local failed_line="$1"
    echo
    echo "ERREUR : l'installation s'est arretee a la ligne ${failed_line} de $(basename "$0")." >&2
    echo "Journal complet : ${LOG_FILE}" >&2
    # Si l'ancienne version a ete deplacee, on indique comment la remettre en place
    if [[ -n "${BACKUP_DIR}" && -d "${BACKUP_DIR}" ]]; then
        echo "L'ancienne version du panel est conservee dans ${BACKUP_DIR}." >&2
    fi
}

# Supprime le dossier temporaire d'extraction a la fin du script (succes ou echec)
cleanup() {
    # On ne supprime que si le dossier a bien ete cree par mktemp
    if [[ -n "${WORK_DIR}" && -d "${WORK_DIR}" ]]; then
        rm -rf -- "${WORK_DIR}"
    fi
}

# Affiche l'aide : le bloc de commentaires en tete de ce fichier (jusqu'a la premiere ligne de code)
print_usage() {
    awk 'NR > 2 && /^#/ { sub(/^# ?/, ""); print; next } NR > 2 { exit }' "$0"
}

# Execute une commande sous l'utilisateur du panel, depuis le dossier du panel, en environnement prod
run_as_panel() {
    sudo -u "${PANEL_USER}" -H env APP_ENV=prod COMPOSER_HOME="${INSTALL_DIR}/var/composer" \
        bash -c 'cd "$1" && shift && "$@"' _ "${INSTALL_DIR}" "$@"
}

# Execute une commande de la console Symfony sous l'utilisateur du panel
run_console() {
    run_as_panel php bin/console --no-interaction "$@"
}

# Genere un secret aleatoire en hexadecimal (pas de caractere a echapper dans une URL ou du SQL)
generate_secret() {
    openssl rand -hex "$1"
}

# Copie un modele de configuration en remplacant les marqueurs __XXX__ par les valeurs de l'installation
install_template() {
    local template_path="$1"
    local target_path="$2"
    local file_mode="$3"
    sed -e "s#__INSTALL_DIR__#${INSTALL_DIR}#g" \
        -e "s#__PANEL_HOST__#${PANEL_HOST}#g" \
        -e "s#__HTTP_PORT__#${HTTP_PORT}#g" \
        -e "s#__FTP_PORT__#${FTP_PORT}#g" \
        "${template_path}" > "${target_path}"
    chmod "${file_mode}" "${target_path}"
}

# Sauvegarde une seule fois le fichier de configuration d'origine d'un paquet (suffixe .origine)
backup_original_file() {
    local file_path="$1"
    # On ne sauvegarde que si le fichier existe et n'a pas deja ete sauvegarde
    if [[ -f "${file_path}" && ! -f "${file_path}.origine" ]]; then
        cp -p "${file_path}" "${file_path}.origine"
    fi
}

# Verifie qu'une valeur est un numero de port valide
assert_port() {
    local option_name="$1"
    local port_value="$2"
    # Uniquement des chiffres, entre 1 et 65535
    if [[ ! "${port_value}" =~ ^[0-9]{1,5}$ ]] || (( port_value < 1 || port_value > 65535 )); then
        fail "${option_name} doit etre un port entre 1 et 65535 (recu : ${port_value})."
    fi
}

# ---------------------------------------------------------------------------
# Etapes de l'installation
# ---------------------------------------------------------------------------

# Lit les options de la ligne de commande
parse_arguments() {
    # Parcours de tous les arguments
    while (( $# > 0 )); do
        # Chaque option connue lit sa valeur, tout autre argument est la source (dossier ou archive)
        case "$1" in
            --host) PANEL_HOST="${2:-}"; shift 2 ;;
            --http-port) HTTP_PORT="${2:-}"; shift 2 ;;
            --ftp-port) FTP_PORT="${2:-}"; shift 2 ;;
            --admin) ADMIN_NAME="${2:-}"; shift 2 ;;
            -h|--help) print_usage; exit 0 ;;
            -*) fail "option inconnue : $1 (voir --help)" ;;
            *) SOURCE_PATH="$1"; shift ;;
        esac
    done
}

# Verifie que le script peut tourner sur cette machine et que les options sont valides
check_prerequisites() {
    print_step "Verification des prerequis"

    # Le script modifie la configuration systeme : il faut etre root
    if (( EUID != 0 )); then
        fail "ce script doit etre lance en root (sudo $0 ...)."
    fi

    # Seuls AlmaLinux / RHEL 9 et derives sont prevus (noms de paquets, chemins, module php:8.4)
    # shellcheck disable=SC1091
    source /etc/os-release
    if [[ "${VERSION_ID%%.*}" != "9" || ! " ${ID} ${ID_LIKE:-} " =~ \ (rhel|almalinux|centos|rocky)\  ]]; then
        fail "systeme non supporte (${PRETTY_NAME}) : AlmaLinux / RHEL 9 attendu."
    fi

    # Les services sont geres par systemd
    if [[ "$(cat /proc/1/comm)" != "systemd" ]]; then
        fail "systemd n'est pas le gestionnaire de services (PID 1) de cette machine."
    fi

    # La configuration du panel n'a pas ete validee avec SELinux en mode Enforcing : on prefere s'arreter
    if command -v getenforce > /dev/null && [[ "$(getenforce)" == "Enforcing" ]]; then
        fail "SELinux est en mode Enforcing. Cette installation n'a pas ete validee avec SELinux actif
(le panel ecrit dans /etc/httpd/sites.d et appelle sudo depuis php-fpm). Passez SELinux en
Permissive (setenforce 0 et SELINUX=permissive dans /etc/selinux/config) en connaissance de cause, puis relancez."
    fi

    # Sans source donnee : le projet qui contient ce script (clone git), sinon la plus recente archive de /home
    if [[ -z "${SOURCE_PATH}" ]]; then
        local script_project_dir
        script_project_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd -P)"
        # Le script fait partie d'un projet complet : c'est ce projet qu'on installe
        if [[ -f "${script_project_dir}/composer.json" && -d "${script_project_dir}/deploy/config" ]]; then
            SOURCE_PATH="${script_project_dir}"
        else
            SOURCE_PATH="$(ls -1t /home/pannel-*.tar.gz 2> /dev/null | head -n 1 || true)"
        fi
    fi
    # La source doit exister : un dossier de projet ou une archive
    if [[ -z "${SOURCE_PATH}" || ! -e "${SOURCE_PATH}" ]]; then
        fail "source introuvable. Lancez le script depuis le projet (git clone) ou donnez une archive : $0 /home/pannel-XXXX.tar.gz"
    fi

    # Sans adresse donnee, on prend la premiere IP de la machine
    if [[ -z "${PANEL_HOST}" ]]; then
        PANEL_HOST="$(hostname -I 2> /dev/null | awk '{print $1}' || true)"
    fi
    # Adresse introuvable automatiquement : il faut la donner
    if [[ -z "${PANEL_HOST}" ]]; then
        fail "impossible de trouver l'adresse de la machine, donnez-la avec --host ADRESSE."
    fi
    # L'adresse ne doit contenir que des lettres, chiffres, points et tirets (elle est ecrite dans des fichiers de conf)
    if [[ ! "${PANEL_HOST}" =~ ^[A-Za-z0-9.-]+$ ]]; then
        fail "--host invalide (recu : ${PANEL_HOST})."
    fi

    assert_port "--http-port" "${HTTP_PORT}"
    assert_port "--ftp-port" "${FTP_PORT}"

    # Le nom de l'admin, s'il est donne, suit des regles simples (lettres, chiffres, point, tiret, souligne)
    if [[ -n "${ADMIN_NAME}" && ! "${ADMIN_NAME}" =~ ^[A-Za-z0-9._-]{3,180}$ ]]; then
        fail "--admin invalide (lettres, chiffres, . _ -, 3 caracteres minimum)."
    fi

    print_info "Source          : ${SOURCE_PATH}"
    print_info "Adresse         : ${PANEL_HOST}"
    print_info "Port HTTP       : ${HTTP_PORT}"
    print_info "Port FTP        : ${FTP_PORT} (passif ${FTP_PASSIVE_PORT_MIN}-${FTP_PASSIVE_PORT_MAX})"
    print_info "Dossier du panel: ${INSTALL_DIR}"
}

# Repere le projet a installer : archive extraite dans un dossier temporaire, dossier a copier,
# ou projet deja en place dans le dossier d'installation (clone git)
prepare_source() {
    print_step "Preparation de la source"

    # Dossier temporaire pour les fichiers de travail (et l'extraction d'une archive), supprime a la fin
    WORK_DIR="$(mktemp -d /tmp/panel-install.XXXXXX)"

    # Une archive est extraite dans le dossier temporaire, un dossier est utilise tel quel
    if [[ -f "${SOURCE_PATH}" ]]; then
        tar -xzf "${SOURCE_PATH}" -C "${WORK_DIR}" --no-same-owner
        # La racine du projet est le dossier qui contient composer.json (a la racine de l'archive ou un niveau en dessous)
        local composer_file
        composer_file="$(find "${WORK_DIR}" -maxdepth 2 -name composer.json -print -quit)"
        if [[ -z "${composer_file}" ]]; then
            fail "composer.json introuvable dans l'archive : ce n'est pas une archive du panel."
        fi
        SOURCE_DIR="$(dirname "${composer_file}")"
        print_info "archive extraite dans ${SOURCE_DIR}"
    else
        SOURCE_DIR="$(cd "${SOURCE_PATH}" && pwd -P)"
        # Le projet est deja dans le dossier d'installation (git clone dans /home/pannel) : installation sur place
        if [[ "${SOURCE_DIR}" == "$(realpath -m "${INSTALL_DIR}")" ]]; then
            IN_PLACE="true"
            print_info "installation sur place dans ${INSTALL_DIR} (le code est mis a jour par git)"
        else
            print_info "projet copie depuis ${SOURCE_DIR}"
        fi
    fi

    # Une source valide est un projet du panel avec ses modeles de configuration systeme
    if [[ ! -f "${SOURCE_DIR}/composer.json" || ! -d "${SOURCE_DIR}/deploy/config" ]]; then
        fail "${SOURCE_PATH} n'est pas un projet du panel (composer.json ou deploy/config absent)."
    fi
}

# Installe les paquets systeme (PHP 8.4 via le module AppStream)
install_packages() {
    print_step "Installation des paquets (depots officiels AlmaLinux)"

    # PHP 8.4 est fourni par le module AppStream php:8.4
    if ! dnf -q module list --enabled php 2> /dev/null | grep -qE '^php +8\.4'; then
        dnf -y -q module reset php
        dnf -y -q module enable php:8.4
    fi

    dnf -y -q install "${PACKAGES[@]}"
    print_info "$(php -r 'echo "PHP ", PHP_VERSION;'), $(httpd -v | head -n 1), $(mysql --version)"
}

# Installe Composer s'il est absent, en verifiant la signature de l'installeur officiel
install_composer() {
    print_step "Composer"

    # Rien a faire si Composer est deja installe
    if [[ -x "${COMPOSER_BIN}" ]]; then
        print_info "deja installe : $(php "${COMPOSER_BIN}" --version 2> /dev/null | head -n 1)"
        return
    fi

    local installer_path="${WORK_DIR}/composer-setup.php"
    local expected_signature
    expected_signature="$(curl -fsSL https://composer.github.io/installer.sig)"
    curl -fsSL https://getcomposer.org/installer -o "${installer_path}"

    # L'installeur n'est execute que si sa signature SHA-384 correspond a celle publiee
    if [[ "$(sha384sum "${installer_path}" | awk '{print $1}')" != "${expected_signature}" ]]; then
        fail "signature de l'installeur Composer invalide."
    fi

    php "${installer_path}" --quiet --install-dir="$(dirname "${COMPOSER_BIN}")" --filename="$(basename "${COMPOSER_BIN}")"
    print_info "installe : $(php "${COMPOSER_BIN}" --version | head -n 1)"
}

# Cree l'utilisateur systeme du panel (sans shell, sans mot de passe)
create_panel_user() {
    print_step "Utilisateur systeme ${PANEL_USER}"

    # Creation seulement s'il n'existe pas deja
    if id "${PANEL_USER}" > /dev/null 2>&1; then
        print_info "existe deja"
    else
        useradd --system --user-group --home-dir "${INSTALL_DIR}" --no-create-home --shell /sbin/nologin "${PANEL_USER}"
        print_info "cree"
    fi
}

# Configure et demarre MariaDB, cree la base du panel et ses deux comptes
setup_mariadb() {
    print_step "MariaDB"

    install_template "${SOURCE_DIR}/deploy/config/mariadb/panel.cnf" /etc/my.cnf.d/panel.cnf 644
    systemctl enable -q mariadb
    systemctl restart mariadb

    MARIADB_SERVER_VERSION="$(mysql -N -B -e 'SELECT VERSION()' | sed 's/-log$//')"
    PANEL_DATABASE_PASSWORD="$(generate_secret 24)"
    PROVISIONER_DATABASE_PASSWORD="$(generate_secret 24)"

    # Equivalent de mysql_secure_installation : suppression des comptes anonymes et de la base test
    local anonymous_host
    # Boucle sur chaque compte anonyme existant
    while read -r anonymous_host; do
        mysql -e "DROP USER IF EXISTS ''@'${anonymous_host}'"
    done < <(mysql -N -B -e "SELECT host FROM mysql.global_priv WHERE user = ''")
    mysql -e "DROP DATABASE IF EXISTS test"

    # Base du panel et comptes du panel (mots de passe en hexadecimal : rien a echapper)
    # - panel_app : tous les droits sur la base du panel uniquement
    # - panel_provisioner : cree les utilisateurs des sites et gere uniquement les bases dont le nom commence par site ;
    #   CONNECTION ADMIN lui permet de couper les connexions d'un site suspendu ou supprime (KILL CONNECTION USER)
    #   (le motif echappe site\_% ne fonctionne pas pour GRANT en MariaDB 10.5, d'ou site%)
    mysql <<SQL
CREATE DATABASE IF NOT EXISTS \`${PANEL_DATABASE}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '${PANEL_DATABASE_USER}'@'localhost' IDENTIFIED BY '${PANEL_DATABASE_PASSWORD}';
ALTER USER '${PANEL_DATABASE_USER}'@'localhost' IDENTIFIED BY '${PANEL_DATABASE_PASSWORD}';
GRANT ALL PRIVILEGES ON \`${PANEL_DATABASE}\`.* TO '${PANEL_DATABASE_USER}'@'localhost';
CREATE USER IF NOT EXISTS '${PROVISIONER_DATABASE_USER}'@'localhost' IDENTIFIED BY '${PROVISIONER_DATABASE_PASSWORD}';
ALTER USER '${PROVISIONER_DATABASE_USER}'@'localhost' IDENTIFIED BY '${PROVISIONER_DATABASE_PASSWORD}';
GRANT CREATE USER, CONNECTION ADMIN ON *.* TO '${PROVISIONER_DATABASE_USER}'@'localhost';
GRANT ALL PRIVILEGES ON \`site%\`.* TO '${PROVISIONER_DATABASE_USER}'@'localhost' WITH GRANT OPTION;
FLUSH PRIVILEGES;
SQL

    print_info "version ${MARIADB_SERVER_VERSION}, base ${PANEL_DATABASE}, comptes ${PANEL_DATABASE_USER} et ${PROVISIONER_DATABASE_USER} prets"
}

# Met en place les fichiers du projet dans le dossier d'installation :
# - sur place (clone git dans le dossier d'installation) : le code reste tel quel ;
# - depuis une archive ou un autre dossier : copie, l'ancienne version etant conservee a cote
deploy_project_files() {
    # La cle APP_SECRET d'une installation existante est conservee (sinon les sessions ouvertes sont invalidees)
    if [[ -f "${INSTALL_DIR}/.env.local" ]]; then
        APP_SECRET="$(sed -n 's/^APP_SECRET=//p' "${INSTALL_DIR}/.env.local" | tail -n 1)"
    fi
    # Nouvelle installation (ou ancienne cle vide) : nouvelle cle
    if [[ -z "${APP_SECRET}" ]]; then
        APP_SECRET="$(generate_secret 32)"
    fi

    # Sur place, seuls les fichiers generes sont retires ; sinon le projet est copie dans le dossier d'installation
    if [[ "${IN_PLACE}" == "true" ]]; then
        print_step "Projet sur place dans ${INSTALL_DIR}"
        # Les assets compiles sont regeneres plus loin : on retire les anciens pour ne jamais servir de fichiers perimes
        rm -rf -- "${INSTALL_DIR}/public/assets" "${INSTALL_DIR}/.env.local.php"
        print_info "code laisse tel quel (version : $(git -C "${INSTALL_DIR}" -c safe.directory="${INSTALL_DIR}" log -1 --format='%h %s' 2> /dev/null || echo 'hors git'))"
    else
        print_step "Copie du projet dans ${INSTALL_DIR}"
        # Mise a jour : l'ancienne version est deplacee (pas supprimee)
        if [[ -d "${INSTALL_DIR}" ]]; then
            BACKUP_DIR="${INSTALL_DIR}.old-${INSTALL_DATE}"
            mv "${INSTALL_DIR}" "${BACKUP_DIR}"
            print_info "ancienne version deplacee dans ${BACKUP_DIR}"
        fi
        mkdir -p "${INSTALL_DIR}"
        # Copie du projet, fichiers caches compris (.env, .gitignore...), sans ce qui est propre a une machine
        # ou regenere a l'installation (historique git, dependances, cache, secrets, assets compiles)
        tar -C "${SOURCE_DIR}" \
            --exclude=./.git --exclude=./vendor --exclude=./var \
            --exclude=./.env.local --exclude=./.env.local.php --exclude=./public/assets \
            -cf - . | tar -C "${INSTALL_DIR}" --no-same-owner -xf -
    fi

    # var/tmp : fichiers temporaires du pool du panel (open_basedir) ; var/lock : verrous du panel
    mkdir -p "${INSTALL_DIR}/var/tmp" "${INSTALL_DIR}/var/lock"
    chown -R "${PANEL_USER}:${PANEL_USER}" "${INSTALL_DIR}"
}

# Depot git appartenant a panel : autorise root a y lancer git (git pull pour les mises a jour)
# sans l'erreur "detected dubious ownership in repository"
allow_git_for_root() {
    # Rien a faire si le dossier d'installation n'est pas un depot git
    if [[ ! -d "${INSTALL_DIR}/.git" ]]; then
        return
    fi
    # L'autorisation n'est ajoutee qu'une fois dans la configuration git de root
    if ! git config --global --get-all safe.directory 2> /dev/null | grep -qxF "${INSTALL_DIR}"; then
        git config --global --add safe.directory "${INSTALL_DIR}"
    fi
    print_info "git : root peut lancer git pull dans ${INSTALL_DIR}"
}

# Ecrit le fichier .env.local (secrets et valeurs propres a ce serveur), lisible uniquement par le panel
write_env_local() {
    print_step "Ecriture de ${INSTALL_DIR}/.env.local"

    local env_local_path="${INSTALL_DIR}/.env.local"
    # umask 077 dans un sous-shell : le fichier n'est jamais lisible par d'autres, meme un instant
    (
        umask 077
        cat > "${env_local_path}" <<ENV
# Configuration locale du panel (secrets, ne pas versionner)
# Fichier genere par deploy/install.sh le ${INSTALL_DATE}

# Cle secrete de Symfony (jetons de securite), propre a ce serveur
APP_SECRET=${APP_SECRET}

# Base de donnees du panel (utilisateurs, sites)
DATABASE_URL="mysql://${PANEL_DATABASE_USER}:${PANEL_DATABASE_PASSWORD}@127.0.0.1:3306/${PANEL_DATABASE}?serverVersion=${MARIADB_SERVER_VERSION}&charset=utf8mb4"

# Compte MariaDB qui cree et supprime les bases et utilisateurs des sites
# Il ne peut agir que sur les bases dont le nom commence par site (ex : site_monsite)
PROVISIONER_DATABASE_HOST=127.0.0.1
PROVISIONER_DATABASE_PORT=3306
PROVISIONER_DATABASE_USER=${PROVISIONER_DATABASE_USER}
PROVISIONER_DATABASE_PASSWORD=${PROVISIONER_DATABASE_PASSWORD}

# Port HTTP d'Apache (directive Listen), utilise dans les vhosts des sites et les liens du panel
APACHE_HTTP_PORT=${HTTP_PORT}

# Adresse et port du serveur FTP affiches aux utilisateurs
FTP_HOST=${PANEL_HOST}
FTP_PORT=${FTP_PORT}
ENV
    )
    chown "${PANEL_USER}:${PANEL_USER}" "${env_local_path}"
    chmod 600 "${env_local_path}"
}

# Cree les dossiers systeme utilises par le panel, avec les bons proprietaires et droits
create_system_directories() {
    print_step "Dossiers systeme"

    # Vhosts des sites : seul le panel (et root) peut lire et ecrire (un vhost modifiable = commandes en root)
    install -d -o root -g "${PANEL_USER}" -m 2770 "${SITES_CONF_DIR}"
    # Fichiers des sites : un sous-dossier par site, cree par le helper root (le panel n'y ecrit plus)
    install -d -o root -g root -m 755 "${SITES_ROOT_DIR}"
    # Page affichee a la place d'un site suspendu
    install -d -o root -g root -m 755 "${SUSPENDED_PAGE_DIR}"
    install -o root -g root -m 644 "${SOURCE_DIR}/deploy/config/www/suspended.html" "${SUSPENDED_PAGE_DIR}/index.html"
    # Journaux Apache des sites
    install -d -o root -g root -m 755 "${SITES_LOG_DIR}"
    # Sessions PHP du panel, separees de celles des sites
    install -d -o "${PANEL_USER}" -g "${PANEL_USER}" -m 700 "${PANEL_SESSION_DIR}"
    # Base des comptes FTP virtuels, regeneree par le panel
    install -d -o "${PANEL_USER}" -g "${PANEL_USER}" -m 700 "${FTP_VIRTUAL_USERS_DIR}"
    # Utilisateur Unix de chaque compte FTP, ecrit par le helper root (le panel ne peut pas le modifier)
    install -d -o root -g root -m 755 "${FTP_USER_CONF_DIR}"

    # Les vhosts deja presents (mise a jour) sont remis a des droits surs
    local vhost_file
    # Boucle sur chaque vhost de site existant
    for vhost_file in "${SITES_CONF_DIR}"/*.conf; do
        # Le motif reste tel quel s'il n'y a aucun fichier : on l'ignore
        if [[ -f "${vhost_file}" ]]; then
            chown "${PANEL_USER}:${PANEL_USER}" "${vhost_file}"
            chmod 640 "${vhost_file}"
        fi
    done
}

# Configure php-fpm : pool dedie au panel, modele des pools des sites, helper root, OPcache et umask restrictif
setup_php_fpm() {
    print_step "php-fpm"

    install_template "${SOURCE_DIR}/deploy/config/php-fpm/panel.conf" /etc/php-fpm.d/panel.conf 644
    # Delai laisse aux requetes en cours quand le helper recharge php-fpm (creation ou suppression d'un site)
    install_template "${SOURCE_DIR}/deploy/config/php-fpm/00-panel-global.conf" /etc/php-fpm.d/00-panel-global.conf 644
    # Modele des pools des sites et helper qui les cree (root uniquement : un pool modifiable = code en root)
    install -d -o root -g root -m 755 "$(dirname "${SITE_POOL_TEMPLATE}")"
    install -o root -g root -m 644 "${SOURCE_DIR}/deploy/config/php-fpm/site-pool.conf" "${SITE_POOL_TEMPLATE}"
    install -o root -g root -m 755 "${SOURCE_DIR}/deploy/config/sbin/panel-site-helper" "${SITE_HELPER_BIN}"
    # OPcache : verification des droits avant d'utiliser un script en cache, API reservee au panel
    install_template "${SOURCE_DIR}/deploy/config/php/99-panel-opcache.ini" /etc/php.d/99-panel-opcache.ini 644
    # Fichiers crees par PHP (panel et sites) non lisibles et non modifiables par les autres utilisateurs
    install -d -m 755 /etc/systemd/system/php-fpm.service.d
    install_template "${SOURCE_DIR}/deploy/config/php-fpm/umask.conf" /etc/systemd/system/php-fpm.service.d/umask.conf 644
    systemctl daemon-reload
    php-fpm -t 2>&1 | tail -n 1 | sed 's/^/    /'
}

# Configure Apache : port d'ecoute, vhost du panel, inclusion des vhosts des sites
setup_apache() {
    print_step "Apache"

    backup_original_file /etc/httpd/conf/httpd.conf
    # Un seul port d'ecoute : celui du panel et des sites
    sed -i -E "s/^Listen .*/Listen ${HTTP_PORT}/" /etc/httpd/conf/httpd.conf
    # Nom global du serveur (evite l'avertissement "Could not reliably determine the server's fully qualified domain name")
    echo "ServerName localhost" > /etc/httpd/conf.d/00-servername.conf
    install_template "${SOURCE_DIR}/deploy/config/httpd/00-panel.conf" /etc/httpd/conf.d/00-panel.conf 644
    install_template "${SOURCE_DIR}/deploy/config/httpd/zz-sites.conf" /etc/httpd/conf.d/zz-sites.conf 644
    # Rotation des journaux des sites
    install_template "${SOURCE_DIR}/deploy/config/logrotate/panel-sites" /etc/logrotate.d/panel-sites 644
    disable_apache_modules
}

# Commente les LoadModule des modules dangereux pour un hebergement mutualise (fichiers d'origine sauvegardes)
disable_apache_modules() {
    local module_name
    local module_file
    # Boucle sur chaque module a desactiver
    for module_name in "${DISABLED_APACHE_MODULES[@]}"; do
        # Boucle sur chaque fichier de chargement de modules qui contient ce module
        while read -r module_file; do
            backup_original_file "${module_file}"
            sed -i -E "s/^([[:space:]]*LoadModule[[:space:]]+${module_name}[[:space:]])/# Desactive par le panel : \1/" "${module_file}"
        done < <(grep -lE "^[[:space:]]*LoadModule[[:space:]]+${module_name}[[:space:]]" /etc/httpd/conf.modules.d/*.conf 2> /dev/null || true)
    done
    print_info "modules desactives : ${DISABLED_APACHE_MODULES[*]}"
}

# Autorise le panel a tester et recharger la configuration Apache, et rien d'autre
setup_sudoers() {
    print_step "sudo pour ${PANEL_USER}"

    local sudoers_temporary_path="${WORK_DIR}/sudoers-panel"
    install_template "${SOURCE_DIR}/deploy/config/sudoers/panel" "${sudoers_temporary_path}" 440
    # Le fichier n'est mis en place que si sa syntaxe est valide (un sudoers casse peut bloquer sudo)
    if ! visudo -cqf "${sudoers_temporary_path}"; then
        fail "fichier sudoers invalide : deploy/config/sudoers/panel"
    fi
    install -o root -g root -m 440 "${sudoers_temporary_path}" /etc/sudoers.d/panel
    print_info "$(grep -v '^#' /etc/sudoers.d/panel)"
}

# Configure vsftpd : comptes virtuels par site, chroot, mode passif, FTPS
setup_vsftpd() {
    print_step "vsftpd"

    backup_original_file /etc/vsftpd/vsftpd.conf
    install_template "${SOURCE_DIR}/deploy/config/vsftpd/vsftpd.conf" /etc/vsftpd/vsftpd.conf 600
    install_template "${SOURCE_DIR}/deploy/config/vsftpd/vsftpd-virtual" /etc/pam.d/vsftpd-virtual 644

    # Certificat auto-signe pour FTPS, cree seulement s'il n'existe pas deja
    install -d -o root -g root -m 755 "${FTP_SSL_DIR}"
    if [[ ! -f "${FTP_SSL_DIR}/vsftpd.crt" || ! -f "${FTP_SSL_DIR}/vsftpd.key" ]]; then
        (
            umask 077
            openssl req -x509 -nodes -newkey rsa:2048 -days 3650 -subj "/CN=${PANEL_HOST}" \
                -keyout "${FTP_SSL_DIR}/vsftpd.key" -out "${FTP_SSL_DIR}/vsftpd.crt" 2> /dev/null
        )
        chmod 644 "${FTP_SSL_DIR}/vsftpd.crt"
        print_info "certificat auto-signe cree pour ${PANEL_HOST}"
    fi
}

# Installe la purge quotidienne du journal des actions (timer systemd)
setup_action_log_purge() {
    print_step "Purge du journal des actions"

    install_template "${SOURCE_DIR}/deploy/config/systemd/panel-action-log-purge.service" /etc/systemd/system/panel-action-log-purge.service 644
    install_template "${SOURCE_DIR}/deploy/config/systemd/panel-action-log-purge.timer" /etc/systemd/system/panel-action-log-purge.timer 644
    systemctl daemon-reload
    systemctl enable -q --now panel-action-log-purge.timer
    print_info "timer : $(systemctl is-active panel-action-log-purge.timer)"
}

# Installe les dependances PHP, compile les assets, met a jour le schema de la base et prepare le cache
build_project() {
    print_step "Construction du panel (Composer, assets, migrations, cache)"

    run_as_panel php "${COMPOSER_BIN}" install --no-dev --optimize-autoloader --no-interaction --no-progress
    run_console importmap:install
    run_console asset-map:compile
    run_console doctrine:migrations:migrate --allow-no-migration
    run_console cache:clear
    run_console cache:warmup
    run_console lint:container
    # Le cache de Composer ne sert plus une fois l'installation finie
    rm -rf -- "${INSTALL_DIR}/var/composer"
}

# Applique les droits definitifs sur les fichiers du panel
apply_project_permissions() {
    print_step "Droits sur ${INSTALL_DIR}"

    chown -R "${PANEL_USER}:${PANEL_USER}" "${INSTALL_DIR}"
    # Par defaut, rien n'est accessible aux autres utilisateurs (dont apache, qui execute le PHP des sites)
    chmod -R u=rwX,g=rX,o= "${INSTALL_DIR}"
    # Apache doit seulement traverser le dossier du panel et lire public/ (index.php et assets compiles)
    chmod o+x "${INSTALL_DIR}"
    chmod -R o+rX "${INSTALL_DIR}/public"
    chmod 600 "${INSTALL_DIR}/.env.local"
    # La console doit rester executable
    chmod u+x "${INSTALL_DIR}/bin/console"
    allow_git_for_root
}

# Active et (re)demarre les services, apres verification de la configuration Apache
start_services() {
    print_step "Demarrage des services"

    # On ne redemarre Apache que si sa configuration est valide
    if ! apachectl configtest; then
        fail "configuration Apache invalide (voir ci-dessus)."
    fi

    local service_name
    # Boucle sur chaque service du panel
    for service_name in mariadb php-fpm httpd vsftpd; do
        systemctl enable -q "${service_name}"
        systemctl restart "${service_name}"
        print_info "${service_name} : $(systemctl is-active "${service_name}")"
    done
}

# Resynchronise la configuration systeme des sites existants (utilisateur Unix, pool php-fpm, vhost,
# lien FTP, droits MariaDB). Sert aussi a migrer les sites crees avant l'isolation par site.
sync_existing_sites() {
    print_step "Resynchronisation des sites existants"
    run_console app:sync-sites
}

# Ouvre les ports dans le pare-feu, seulement si firewalld est actif
open_firewall_ports() {
    print_step "Pare-feu"

    # Sans firewalld actif, il n'y a rien a ouvrir sur cette machine
    if ! systemctl is-active -q firewalld 2> /dev/null; then
        print_info "firewalld inactif, rien a faire (pensez aux redirections de ports si la machine est derriere un NAT ou Docker)"
        return
    fi

    firewall-cmd -q --permanent --add-port="${HTTP_PORT}/tcp"
    firewall-cmd -q --permanent --add-port="${FTP_PORT}/tcp"
    firewall-cmd -q --permanent --add-port="${FTP_PASSIVE_PORT_MIN}-${FTP_PASSIVE_PORT_MAX}/tcp"
    firewall-cmd -q --reload
    print_info "ports ouverts : ${HTTP_PORT}, ${FTP_PORT}, ${FTP_PASSIVE_PORT_MIN}-${FTP_PASSIVE_PORT_MAX} (tcp)"
}

# Cree le compte admin s'il n'en existe aucun (mot de passe demande au clavier)
create_admin_account() {
    print_step "Compte administrateur"

    local admin_count
    admin_count="$(mysql -N -B -e "SELECT COUNT(*) FROM \`${PANEL_DATABASE}\`.\`user\` WHERE JSON_CONTAINS(roles, '\"ROLE_ADMIN\"')")"

    # Un admin existe deja : rien a faire
    if (( admin_count > 0 )); then
        print_info "un compte admin existe deja"
        return
    fi

    # Sans terminal, on ne peut pas demander le mot de passe : on indique la commande a lancer
    if [[ ! -t 0 ]]; then
        print_info "aucun admin : creez-le avec"
        print_info "  sudo -u ${PANEL_USER} php ${INSTALL_DIR}/bin/console app:create-admin <identifiant>"
        return
    fi

    # Identifiant demande au clavier s'il n'a pas ete donne avec --admin
    while [[ -z "${ADMIN_NAME}" ]]; do
        read -r -p "    Identifiant de l'admin : " ADMIN_NAME < /dev/tty
        # On redemande tant que l'identifiant ne respecte pas les regles
        if [[ ! "${ADMIN_NAME}" =~ ^[A-Za-z0-9._-]{3,180}$ ]]; then
            echo "    Lettres, chiffres, . _ - uniquement, 3 caracteres minimum."
            ADMIN_NAME=""
        fi
    done

    # Le mot de passe est demande par la commande du panel, directement sur le terminal (jamais dans le journal)
    run_console_interactive app:create-admin "${ADMIN_NAME}"
}

# Comme run_console, mais branche sur le terminal pour les saisies masquees
run_console_interactive() {
    sudo -u "${PANEL_USER}" -H env APP_ENV=prod bash -c 'cd "$1" && shift && php bin/console "$@"' _ "${INSTALL_DIR}" "$@" \
        < /dev/tty > /dev/tty 2>&1
}

# Verifie que le panel repond et affiche le resume de l'installation
check_installation() {
    print_step "Verification"

    local login_status
    login_status="$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:${HTTP_PORT}/login" || true)"
    # La page de connexion doit repondre 200
    if [[ "${login_status}" == "200" ]]; then
        print_info "page de connexion : OK (200)"
    else
        fail "la page de connexion repond ${login_status} au lieu de 200. Voir ${INSTALL_DIR}/var/log/prod.log, /var/log/httpd/panel-error.log et ${INSTALL_DIR}/var/log/php-error.log"
    fi

    # Aucun module dangereux ne doit rester charge par Apache
    local loaded_module
    # Boucle sur chaque module qui devait etre desactive
    for loaded_module in "${DISABLED_APACHE_MODULES[@]}"; do
        # Module encore present dans la liste des modules charges : la desactivation a echoue
        if httpd -M 2> /dev/null | grep -qw "${loaded_module}"; then
            fail "le module Apache ${loaded_module} est encore charge (voir /etc/httpd/conf.modules.d/)."
        fi
    done
    print_info "modules Apache dangereux : desactives"

    # La feuille de style compilee doit etre servie (sinon le panel s'affiche sans mise en forme)
    local stylesheet_path
    local stylesheet_status
    stylesheet_path="$(curl -s "http://127.0.0.1:${HTTP_PORT}/login" | grep -oE '/assets/styles/app-[^"]+\.css' | head -n 1 || true)"
    stylesheet_status="000"
    # On ne teste l'adresse que si la page de connexion contient bien un lien vers la feuille de style
    if [[ -n "${stylesheet_path}" ]]; then
        stylesheet_status="$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:${HTTP_PORT}${stylesheet_path}" || true)"
    fi
    # Feuille de style absente ou non servie : les assets n'ont pas ete compiles correctement
    if [[ "${stylesheet_status}" == "200" ]]; then
        print_info "feuille de style : OK (200)"
    else
        fail "la feuille de style du panel n'est pas servie (${stylesheet_path:-lien absent}, code ${stylesheet_status}). Relancer : sudo -u ${PANEL_USER} php ${INSTALL_DIR}/bin/console asset-map:compile"
    fi

    echo
    echo "Installation terminee."
    echo "  Panel        : http://${PANEL_HOST}:${HTTP_PORT}"
    echo "  FTP          : ${PANEL_HOST}:${FTP_PORT} (passif ${FTP_PASSIVE_PORT_MIN}-${FTP_PASSIVE_PORT_MAX}, FTPS possible)"
    echo "  Journal      : ${LOG_FILE}"
    # Rappel de l'emplacement de l'ancienne version en cas de mise a jour
    if [[ -n "${BACKUP_DIR}" ]]; then
        echo "  Ancienne version : ${BACKUP_DIR} (a supprimer une fois la nouvelle validee)"
    fi
    # Rappel de la procedure de mise a jour quand le panel est un depot git
    if [[ -d "${INSTALL_DIR}/.git" ]]; then
        echo "  Mise a jour  : cd ${INSTALL_DIR} && git pull && deploy/install.sh --host ${PANEL_HOST}"
    fi
}

# ---------------------------------------------------------------------------
# Programme principal
# ---------------------------------------------------------------------------

main() {
    parse_arguments "$@"

    # Toute la sortie est aussi ecrite dans le journal d'installation
    exec > >(tee -a "${LOG_FILE}") 2>&1
    chmod 600 "${LOG_FILE}"
    trap 'on_error ${LINENO}' ERR
    trap cleanup EXIT

    check_prerequisites
    install_packages
    prepare_source
    install_composer
    create_panel_user
    setup_mariadb
    deploy_project_files
    write_env_local
    create_system_directories
    setup_php_fpm
    setup_apache
    setup_sudoers
    setup_vsftpd
    build_project
    setup_action_log_purge
    apply_project_permissions
    start_services
    sync_existing_sites
    open_firewall_ports
    create_admin_account
    check_installation
}

main "$@"
