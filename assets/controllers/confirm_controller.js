import { Controller } from '@hotwired/stimulus';

/*
 * Confirmation avant une action destructive (annuler un brouillon, archiver une annonce) sur un <form>.
 * Le message est TRADUIT cote serveur et passe par un attribut (data-confirm-message-value) : aucun script inline (CSP).
 * Si l'utilisateur refuse, l'envoi est annule et AUCUN autre ecouteur de ce formulaire (garde d'envoi, Turbo) ne le voit.
 * Sans message, l'envoi est bloque par prudence plutot que laisse passer sans confirmation.
 */
export default class extends Controller {
    static values = { message: String };

    connect() {
        this.onSubmit = this.onSubmit.bind(this);
        // Phase de capture : execute avant les ecouteurs normaux du meme element (submit-guard) et de Turbo.
        this.element.addEventListener('submit', this.onSubmit, true);
    }

    disconnect() {
        this.element.removeEventListener('submit', this.onSubmit, true);
    }

    onSubmit(event) {
        if (this.messageValue !== '' && window.confirm(this.messageValue)) {
            return;
        }
        event.preventDefault();
        event.stopImmediatePropagation();
    }
}
