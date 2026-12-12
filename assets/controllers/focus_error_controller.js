import { Controller } from '@hotwired/stimulus';

/*
 * Apres un envoi refuse :
 *  - place le focus sur le premier champ en erreur VISIBLE (aria-invalid="true", ou premier choix d'un groupe en erreur) ;
 *  - si ce champ est hors de l'ecran (frequent sur mobile), le fait defiler au centre avant le focus ;
 *  - un lien du resume d'erreurs (action "goto") fait la meme chose pour le champ qu'il designe.
 * Le lecteur d'ecran annonce alors le libelle, puis le message d'erreur relie par aria-describedby.
 * Sans champ en erreur, ne fait rien (l'ordre de lecture naturel est conserve). Defilement instantane : pas d'animation.
 */
const INVALID = '[aria-invalid="true"]:not([type="hidden"]), fieldset.field--invalid :is(input, select, textarea):not([type="hidden"])';
const FOCUSABLE = 'input:not([type="hidden"]), select, textarea, button';

function isVisible(element) {
    return element.getClientRects().length > 0 && getComputedStyle(element).visibility !== 'hidden';
}

function reveal(element) {
    if (!element || typeof element.focus !== 'function') {
        return;
    }
    const box = element.getBoundingClientRect();
    const viewport = window.innerHeight || document.documentElement.clientHeight;
    if (box.top < 0 || box.bottom > viewport) {
        element.scrollIntoView({ block: 'center', inline: 'nearest', behavior: 'instant' });
    }
    element.focus({ preventScroll: true });
}

export default class extends Controller {
    connect() {
        const invalid = [...this.element.querySelectorAll(INVALID)].find(isVisible);
        if (invalid) {
            reveal(invalid);
        }
    }

    goto(event) {
        const href = event.currentTarget.getAttribute('href') || '';
        if (!href.startsWith('#') || href.length < 2) {
            return;
        }
        let target = document.getElementById(decodeURIComponent(href.slice(1)));
        if (target && !target.matches(FOCUSABLE)) {
            target = target.querySelector(FOCUSABLE);
        }
        if (target && isVisible(target)) {
            event.preventDefault();
            reveal(target);
        }
    }
}
