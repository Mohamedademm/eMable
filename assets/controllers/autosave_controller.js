import { Controller } from '@hotwired/stimulus';

/*
 * Brouillon automatique de l'assistant d'annonce : apres une pause de saisie, renvoie le MEME formulaire (jeton CSRF
 * compris) en arriere-plan avec l'en-tete X-Autosave. Le serveur applique les memes controles qu'a l'envoi normal :
 * 200 = enregistre, 422 = refuse (rien n'est modifie). Le bouton "Enregistrer et continuer" reste la voie sure :
 * sans JavaScript, l'assistant fonctionne entierement.
 *
 * Textes d'etat fournis par le gabarit (traduits cote serveur) ; zone annoncee poliment aux lecteurs d'ecran.
 * L'etat est aussi porte par data-state (pending, saving, saved, error) : la feuille de style y associe un symbole,
 * jamais la couleur seule. Aucun style ni script en ligne : tout passe par les attributs data-autosave-*.
 */
export default class extends Controller {
    static targets = ['status'];
    static values = {
        delay: { type: Number, default: 1500 },
        pendingText: String,
        savingText: String,
        savedText: String,
        errorText: String,
    };

    connect() {
        this.timer = null;
        this.inFlight = false;
        this.again = false;
        this.schedule = this.schedule.bind(this);
        this.cancel = this.cancel.bind(this);
        this.element.addEventListener('input', this.schedule);
        this.element.addEventListener('change', this.schedule);
        // L'envoi normal prend le relais : plus de sauvegarde en arriere-plan qui course avec lui.
        this.element.addEventListener('submit', this.cancel);
    }

    disconnect() {
        clearTimeout(this.timer);
        this.element.removeEventListener('input', this.schedule);
        this.element.removeEventListener('change', this.schedule);
        this.element.removeEventListener('submit', this.cancel);
    }

    cancel() {
        clearTimeout(this.timer);
        this.again = false;
    }

    schedule() {
        clearTimeout(this.timer);
        this.show('pending', this.pendingTextValue);
        this.timer = setTimeout(() => this.save(), this.delayValue);
    }

    async save() {
        if (this.inFlight) {
            this.again = true;
            return;
        }
        this.inFlight = true;
        this.show('saving', this.savingTextValue);
        try {
            const response = await fetch(this.element.getAttribute('action'), {
                method: 'POST',
                body: new FormData(this.element),
                headers: { 'X-Autosave': '1', Accept: 'application/json' },
                credentials: 'same-origin',
            });
            // Une reponse qui n'est pas du JSON (ex. page de connexion apres expiration de session) n'est PAS un enregistrement.
            const saved = response.ok && (response.headers.get('content-type') || '').includes('json');
            this.show(saved ? 'saved' : 'error', saved ? this.savedTextValue : this.errorTextValue);
        } catch (error) {
            this.show('error', this.errorTextValue);
        } finally {
            this.inFlight = false;
            if (this.again) {
                this.again = false;
                this.save();
            }
        }
    }

    show(state, text) {
        if (this.hasStatusTarget) {
            this.statusTarget.dataset.state = state;
            this.statusTarget.textContent = text || '';
        }
    }
}
