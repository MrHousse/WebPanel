import { Controller } from '@hotwired/stimulus';
import { openDialog } from '../lib/dialog.js';

/*
 * Affiche un message dans la fenetre de dialogue du panel au clic sur un element.
 *
 * Utilisation dans Twig :
 *   <button type="button" data-controller="alert"
 *           data-alert-title-value="Titre"
 *           data-alert-message-value="Texte a afficher"
 *           data-action="alert#showMessage">
 */
export default class extends Controller {
    static values = {
        title: { type: String, default: 'Information' },
        message: String,
    };

    /*
     * Affiche le message (en texte brut : aucun HTML n'est interprete).
     */
    showMessage() {
        openDialog({ title: this.titleValue, message: this.messageValue });
    }
}
