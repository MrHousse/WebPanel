/*
 * Fenetre de dialogue du panel (balise <dialog id="app-dialog"> de base.html.twig).
 * Remplace les fenetres natives window.confirm() et window.alert() par une fenetre a l'image du panel.
 * Tous les textes sont inseres en texte brut (textContent) : aucun HTML n'est interprete.
 */

/*
 * Ouvre la fenetre et renvoie une promesse : true si l'utilisateur a clique sur le bouton de confirmation,
 * false s'il a annule (bouton Annuler, touche Echap ou clic a cote de la fenetre).
 *
 * options.title        titre de la fenetre
 * options.message      texte de la fenetre (les retours a la ligne sont conserves)
 * options.confirmLabel texte du bouton de confirmation ; sans valeur, la fenetre n'a qu'un bouton Fermer
 * options.tone         couleur du bouton de confirmation : primary, warning ou danger
 */
export function openDialog({ title, message, confirmLabel = null, tone = 'primary' }) {
    const dialog = document.getElementById('app-dialog');

    // Navigateur trop ancien ou fenetre absente de la page : on se rabat sur les fenetres natives
    if (!dialog || typeof dialog.showModal !== 'function') {
        // Avec un bouton de confirmation c'est une question, sinon un simple message
        if (confirmLabel) {
            return Promise.resolve(window.confirm(message));
        }
        window.alert(message);
        return Promise.resolve(false);
    }

    const titleElement = dialog.querySelector('[data-dialog-title]');
    const messageElement = dialog.querySelector('[data-dialog-message]');
    const cancelButton = dialog.querySelector('[data-dialog-cancel]');
    const confirmButton = dialog.querySelector('[data-dialog-confirm]');

    titleElement.textContent = title;
    messageElement.textContent = message;
    confirmButton.className = 'button button-' + tone;

    // Avec un bouton de confirmation on propose Annuler / Confirmer, sinon un seul bouton Fermer
    if (confirmLabel) {
        confirmButton.textContent = confirmLabel;
        confirmButton.hidden = false;
        cancelButton.textContent = 'Annuler';
    } else {
        confirmButton.hidden = true;
        cancelButton.textContent = 'Fermer';
    }

    return new Promise((resolve) => {
        /*
         * Ferme la fenetre si l'utilisateur clique sur le fond, a cote du contenu.
         */
        const closeOnBackdropClick = (event) => {
            // Le clic sur le fond a pour cible la balise <dialog> elle-meme, pas son contenu
            if (event.target === dialog) {
                dialog.close('cancel');
            }
        };

        /*
         * A la fermeture : on nettoie l'ecouteur et on indique si l'action est confirmee.
         */
        const handleClose = () => {
            dialog.removeEventListener('click', closeOnBackdropClick);
            resolve(dialog.returnValue === 'confirm');
        };

        dialog.returnValue = '';
        dialog.addEventListener('click', closeOnBackdropClick);
        dialog.addEventListener('close', handleClose, { once: true });
        dialog.showModal();
        // Le focus va sur Annuler / Fermer : Entree par reflexe ne declenche jamais une action critique
        cancelButton.focus();
    });
}
