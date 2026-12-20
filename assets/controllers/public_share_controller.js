import { Controller } from '@hotwired/stimulus';

/*
 * Partage d'une fiche (L4-i) : lien copiable et API Web Share quand le navigateur la fournit. AUCUN script ni pixel de reseau social, aucune
 * requete reseau. Les boutons restent masques (attribut hidden) sans JavaScript ou sans l'API ; le lien permanent reste toujours affiche par le gabarit.
 * L'adresse partagee est construite a partir du CHEMIN ecrit par le serveur et de l'origine du navigateur (jamais d'un en-tete Host reflete).
 */
export default class extends Controller {
    static targets = ['copy', 'native', 'status'];
    static values = { path: String, title: String, copied: String, failed: String };

    connect() {
        if (this.hasCopyTarget && navigator.clipboard && window.isSecureContext) {
            this.copyTarget.hidden = false;
        }
        if (this.hasNativeTarget && typeof navigator.share === 'function') {
            this.nativeTarget.hidden = false;
        }
    }

    get url() {
        return new URL(this.pathValue, window.location.origin).toString();
    }

    async copy() {
        try {
            await navigator.clipboard.writeText(this.url);
            this.announce(this.copiedValue);
        } catch (e) {
            this.announce(this.failedValue);
        }
    }

    async share() {
        try {
            await navigator.share({ title: this.titleValue, url: this.url });
        } catch (e) {
            // Partage annule par la personne : ce n'est pas une erreur a annoncer.
        }
    }

    announce(message) {
        if (this.hasStatusTarget) {
            this.statusTarget.textContent = message;
        }
    }
}
