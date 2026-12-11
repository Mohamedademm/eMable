import { Controller } from '@hotwired/stimulus';

/*
 * Bascule clair / sombre.
 * - Par defaut : preference systeme (prefers-color-scheme), suivie en direct.
 * - Un clic memorise le choix dans localStorage (cle "emable-theme").
 * - Le script anti-flash de base.html.twig applique le theme avant le premier rendu ;
 *   ce controleur le reapplique a chaque connexion (navigations Turbo comprises).
 */
const STORAGE_KEY = 'emable-theme';

export default class extends Controller {
    connect() {
        this.media = window.matchMedia('(prefers-color-scheme: dark)');
        this.onSystemChange = () => {
            if (!this.storedTheme()) {
                this.apply(this.systemTheme());
            }
        };
        this.media.addEventListener('change', this.onSystemChange);
        this.apply(this.storedTheme() || this.systemTheme());
    }

    disconnect() {
        this.media?.removeEventListener('change', this.onSystemChange);
    }

    toggle() {
        const next = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
        try {
            localStorage.setItem(STORAGE_KEY, next);
        } catch (e) {
            // Stockage indisponible (navigation privee stricte) : le choix vaut pour la page.
        }
        this.apply(next);
    }

    apply(theme) {
        document.documentElement.dataset.theme = theme;
        this.element.setAttribute('aria-pressed', theme === 'dark' ? 'true' : 'false');
    }

    storedTheme() {
        try {
            const value = localStorage.getItem(STORAGE_KEY);
            return value === 'dark' || value === 'light' ? value : null;
        } catch (e) {
            return null;
        }
    }

    systemTheme() {
        return this.media.matches ? 'dark' : 'light';
    }
}
