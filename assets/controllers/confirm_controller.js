import { Controller } from '@hotwired/stimulus';
import { openDialog } from '../lib/dialog.js';

/*
 * Demande une confirmation avant d'envoyer un formulaire d'action critique (suppression, suspension...).
 * La requete n'est envoyee au serveur qu'apres un clic sur le bouton de confirmation de la fenetre.
 *
 * Utilisation dans Twig :
 *   <form data-controller="confirm"
 *         data-confirm-title-value="Supprimer le site ?"
 *         data-confirm-message-value="Texte de la question"
 *         data-confirm-button-value="Supprimer"
 *         data-confirm-tone-value="danger"
 *         data-action="submit->confirm#askConfirmation">
 */
export default class extends Controller {
    static values = {
        title: { type: String, default: 'Confirmer cette action ?' },
        message: { type: String, default: '' },
        button: { type: String, default: 'Confirmer' },
        tone: { type: String, default: 'primary' },
    };

    /*
     * Bloque l'envoi du formulaire, affiche la question, puis renvoie le formulaire si l'utilisateur confirme.
     */
    askConfirmation(event) {
        // Second passage, apres confirmation : on laisse partir le formulaire normalement
        if (this.isConfirmed) {
            this.isConfirmed = false;
            return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();
        const submitter = event.submitter;

        openDialog({
            title: this.titleValue,
            message: this.messageValue,
            confirmLabel: this.buttonValue,
            tone: this.toneValue,
        }).then((isConfirmed) => {
            // Si l'utilisateur annule, la requete n'est jamais envoyee au serveur
            if (!isConfirmed) {
                return;
            }
            this.isConfirmed = true;
            // Le bouton qui a declenche l'envoi est repris s'il existe (sa valeur fait partie du formulaire)
            if (submitter) {
                this.element.requestSubmit(submitter);
            } else {
                this.element.requestSubmit();
            }
        });
    }
}
