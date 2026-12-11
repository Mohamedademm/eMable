import { Controller } from '@hotwired/stimulus';

/*
 * Apres un envoi refuse, place le focus sur le premier champ en erreur (aria-invalid="true").
 * Le lecteur d'ecran annonce alors le libelle, puis le message d'erreur relie par aria-describedby.
 * Sans champ en erreur, ne fait rien (l'ordre de lecture naturel est conserve).
 */
export default class extends Controller {
    connect() {
        const invalid = this.element.querySelector('[aria-invalid="true"]:not([type="hidden"])');
        if (invalid && typeof invalid.focus === 'function') {
            invalid.focus({ preventScroll: false });
        }
    }
}
