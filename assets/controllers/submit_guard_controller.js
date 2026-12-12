import { Controller } from '@hotwired/stimulus';

/*
 * Garde d'envoi pour les formulaires qui creent ou modifient quelque chose (creation de brouillon, soumission,
 * archivage...) : un second appui pendant l'envoi est ignore, ce qui evite un double brouillon ou une double action.
 * Le bouton n'est PAS desactive (il garderait le focus perdu et sortirait du formulaire envoye) : il passe en
 * aria-disabled avec un indicateur de chargement (classe .is-submitting, CSS seul). L'etat est reinitialise si la page
 * revient du cache de navigation (bouton Precedent).
 */
export default class extends Controller {
    connect() {
        this.submitting = false;
        this.onSubmit = this.onSubmit.bind(this);
        this.reset = this.reset.bind(this);
        this.element.addEventListener('submit', this.onSubmit);
        window.addEventListener('pageshow', this.reset);
    }

    disconnect() {
        this.element.removeEventListener('submit', this.onSubmit);
        window.removeEventListener('pageshow', this.reset);
    }

    onSubmit(event) {
        if (this.submitting) {
            event.preventDefault();
            return;
        }
        if (event.defaultPrevented) {
            return;
        }
        this.submitting = true;
        this.element.setAttribute('aria-busy', 'true');
        this.element.classList.add('is-submitting');
        for (const button of this.element.querySelectorAll('button[type="submit"], button:not([type])')) {
            button.setAttribute('aria-disabled', 'true');
        }
    }

    reset() {
        this.submitting = false;
        this.element.removeAttribute('aria-busy');
        this.element.classList.remove('is-submitting');
        for (const button of this.element.querySelectorAll('button[aria-disabled]')) {
            button.removeAttribute('aria-disabled');
        }
    }
}
