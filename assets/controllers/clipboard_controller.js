import { Controller } from '@hotwired/stimulus';

/*
 * Bouton "Copier" : copie une valeur (mot de passe, identifiant...) dans le presse-papiers.
 *
 * Le panel est servi en HTTP : l'API navigator.clipboard n'existe alors pas (reservee au HTTPS),
 * on passe donc par une zone de texte temporaire et la commande de copie du navigateur.
 *
 * Utilisation dans Twig :
 *   <button type="button" data-controller="clipboard"
 *           data-clipboard-text-value="valeur a copier"
 *           data-action="clipboard#copy">Copier</button>
 */
export default class extends Controller {
    static values = {
        text: String,
    };

    /*
     * Memorise le texte d'origine du bouton pour le remettre apres le message "Copié".
     */
    connect() {
        this.originalLabel = this.element.textContent;
    }

    /*
     * Annule le retour au texte d'origine si le bouton disparait de la page entre-temps.
     */
    disconnect() {
        clearTimeout(this.resetTimer);
    }

    /*
     * Copie la valeur, avec l'API moderne si la page est en HTTPS, sinon avec la methode de secours.
     */
    copy() {
        // L'API du presse-papiers n'est disponible que dans un contexte securise (HTTPS ou localhost)
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(this.textValue).then(
                () => this.showResult(true),
                () => this.copyWithTextarea(),
            );
            return;
        }
        this.copyWithTextarea();
    }

    /*
     * Methode de secours : selectionne la valeur dans une zone de texte invisible et lance la copie.
     */
    copyWithTextarea() {
        const textarea = document.createElement('textarea');
        textarea.value = this.textValue;
        textarea.setAttribute('readonly', '');
        textarea.style.position = 'fixed';
        textarea.style.opacity = '0';
        document.body.appendChild(textarea);
        textarea.select();

        let isCopied = false;
        // Certains navigateurs refusent la commande de copie : on l'indique sur le bouton
        try {
            isCopied = document.execCommand('copy');
        } catch (error) {
            isCopied = false;
        }
        textarea.remove();
        this.showResult(isCopied);
    }

    /*
     * Affiche le resultat sur le bouton pendant 2 secondes.
     */
    showResult(isCopied) {
        this.element.textContent = isCopied ? 'Copié' : 'Copie impossible';
        this.element.classList.toggle('is-copied', isCopied);
        clearTimeout(this.resetTimer);
        this.resetTimer = setTimeout(() => {
            this.element.textContent = this.originalLabel;
            this.element.classList.remove('is-copied');
        }, 2000);
    }
}
