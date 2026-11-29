import { Controller } from '@hotwired/stimulus';

/*
 * Menu deroulant construit avec <details> / <summary> (fonctionne aussi sans JavaScript).
 * Ce controleur ajoute seulement la fermeture au clic en dehors du menu et a la touche Echap.
 *
 * Utilisation dans Twig :
 *   <details class="menu" data-controller="menu">
 *       <summary>Plus</summary>
 *       <div class="menu-panel">...</div>
 *   </details>
 */
export default class extends Controller {
    /*
     * Branche les ecouteurs sur toute la page.
     */
    connect() {
        this.closeOnOutsideClick = this.closeOnOutsideClick.bind(this);
        this.closeOnEscape = this.closeOnEscape.bind(this);
        document.addEventListener('click', this.closeOnOutsideClick);
        document.addEventListener('keydown', this.closeOnEscape);
    }

    /*
     * Retire les ecouteurs quand le menu quitte la page.
     */
    disconnect() {
        document.removeEventListener('click', this.closeOnOutsideClick);
        document.removeEventListener('keydown', this.closeOnEscape);
    }

    /*
     * Ferme le menu si on clique ailleurs dans la page.
     */
    closeOnOutsideClick(event) {
        // Un clic dans le menu lui-meme ne le ferme pas
        if (this.element.open && !this.element.contains(event.target)) {
            this.element.open = false;
        }
    }

    /*
     * Ferme le menu avec la touche Echap et remet le focus sur son bouton.
     */
    closeOnEscape(event) {
        // Seule la touche Echap est geree, et seulement si le menu est ouvert
        if (event.key === 'Escape' && this.element.open) {
            this.element.open = false;
            this.element.querySelector('summary').focus();
        }
    }
}
