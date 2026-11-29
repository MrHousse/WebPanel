#!/usr/bin/env bash
#
# Cree l'archive du panel a installer avec deploy/install.sh
#
# Utilisation : ./deploy/build-archive.sh [dossier_de_sortie]
#   (dossier de sortie par defaut : /home)
#
# L'archive contient le code et les modeles de configuration (deploy/config), mais rien de propre a une machine :
# pas de vendor/ (reinstalle par Composer), pas de var/ (cache, logs), pas de .env.local (secrets),
# pas de public/assets (recompile a l'installation).

set -Eeuo pipefail

# Racine du projet : le dossier parent de deploy/
PROJECT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
readonly PROJECT_DIR
# Nom du dossier du projet, prefixe de tous les chemins dans l'archive
PROJECT_NAME="$(basename "${PROJECT_DIR}")"
readonly PROJECT_NAME
OUTPUT_DIR="${1:-/home}"
readonly OUTPUT_DIR
ARCHIVE_PATH="${OUTPUT_DIR}/pannel-$(date +%Y%m%d-%H%M%S).tar.gz"
readonly ARCHIVE_PATH

# Le dossier de sortie doit exister
if [[ ! -d "${OUTPUT_DIR}" ]]; then
    echo "ERREUR : dossier de sortie introuvable : ${OUTPUT_DIR}" >&2
    exit 1
fi

# Creation de l'archive (dossier racine "pannel" dans l'archive)
tar -czf "${ARCHIVE_PATH}" \
    -C "$(dirname "${PROJECT_DIR}")" \
    --exclude="${PROJECT_NAME}/vendor" \
    --exclude="${PROJECT_NAME}/var" \
    --exclude="${PROJECT_NAME}/.env.local" \
    --exclude="${PROJECT_NAME}/.env.*.local" \
    --exclude="${PROJECT_NAME}/.env.local.php" \
    --exclude="${PROJECT_NAME}/public/assets" \
    --exclude="${PROJECT_NAME}/.git" \
    --exclude="*.swp" \
    --transform="s#^${PROJECT_NAME}#pannel#" \
    "${PROJECT_NAME}"

# Le .env.local ne doit jamais se retrouver dans l'archive : on verifie quand meme
if tar -tzf "${ARCHIVE_PATH}" | grep -qE '(^|/)\.env\.local$'; then
    rm -f -- "${ARCHIVE_PATH}"
    echo "ERREUR : .env.local s'est retrouve dans l'archive, archive supprimee." >&2
    exit 1
fi

echo "Archive creee : ${ARCHIVE_PATH} ($(du -h "${ARCHIVE_PATH}" | cut -f1))"
echo "Installation sur le serveur cible (en root) :"
echo "  tar -xzf ${ARCHIVE_PATH##*/} pannel/deploy/install.sh --strip-components=2 && ./install.sh ${ARCHIVE_PATH}"
