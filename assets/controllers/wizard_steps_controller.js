import { Controller } from '@hotwired/stimulus';

/*
 * Progression de l'assistant : sur petit ecran la liste des etapes defile horizontalement ; amene l'etape courante
 * dans la zone visible (sans faire defiler la page). Sans JavaScript la liste reste utilisable (defilement manuel).
 */
export default class extends Controller {
    connect() {
        const list = this.element.querySelector('.wizard-steps__list');
        const current = list && list.querySelector('[aria-current="step"]');
        if (!list || !current || list.scrollWidth <= list.clientWidth) {
            return;
        }
        const listBox = list.getBoundingClientRect();
        const box = current.getBoundingClientRect();
        list.scrollLeft += box.left - listBox.left - (listBox.width - box.width) / 2;
    }
}
