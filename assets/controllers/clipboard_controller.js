import { Controller } from '@hotwired/stimulus';

/*
 * Bouton "copier" (cle TOTP, codes de secours).
 * - Le bouton est rendu avec l'attribut hidden : sans JavaScript ou sans API presse-papiers
 *   (contexte non securise), il reste masque et le texte reste selectionnable a la main.
 * - Le resultat est annonce dans une region role="status" (texte traduit fourni par le gabarit).
 * - Aucun style en ligne (CSP stricte) : l'etat passe par l'attribut data-copied.
 */
export default class extends Controller {
    static targets = ['button', 'status'];

    static values = { text: String, success: String, failure: String };

    connect() {
        if (this.hasButtonTarget && navigator.clipboard && window.isSecureContext) {
            this.buttonTarget.hidden = false;
        }
    }

    disconnect() {
        window.clearTimeout(this.resetTimer);
    }

    async copy() {
        try {
            await navigator.clipboard.writeText(this.textValue);
            this.announce(this.successValue, true);
        } catch (e) {
            this.announce(this.failureValue, false);
        }
    }

    announce(message, copied) {
        if (this.hasStatusTarget) {
            this.statusTarget.textContent = message;
        }
        if (copied) {
            this.element.dataset.copied = 'true';
            window.clearTimeout(this.resetTimer);
            this.resetTimer = window.setTimeout(() => {
                delete this.element.dataset.copied;
            }, 4000);
        }
    }
}
