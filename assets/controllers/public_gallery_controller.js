import { Controller } from '@hotwired/stimulus';

/*
 * Galerie de la fiche d'une annonce (L4-i). Amelioration progressive :
 *  - SANS JavaScript : les vignettes sont des liens vers l'image agrandie, la premiere photo est affichee ;
 *  - AVEC JavaScript : cliquer une vignette (ou Entree/Espace dessus) remplace la photo affichee ; boutons Precedent/Suivant,
 *    fleches gauche/droite (inversees en langue droite-gauche), Debut et Fin au clavier ; position annoncee (role="status").
 *
 * CSP stricte : aucun style en ligne, aucun innerHTML. Texte via textContent ; les adresses d'images viennent de data-* ecrits par le serveur
 * et ne sont acceptees que si elles pointent vers le controleur de medias du site (chemin /media/ de meme origine).
 */
export default class extends Controller {
    static targets = ['stage', 'caption', 'thumb', 'controls', 'status'];

    connect() {
        this.index = 0;
        if (this.hasControlsTarget) {
            this.controlsTarget.hidden = false;
        }
        this.update(false);
    }

    select(event) {
        const index = this.thumbTargets.indexOf(event.currentTarget);
        if (index < 0) {
            return;
        }
        event.preventDefault();
        this.index = index;
        this.update(false);
    }

    previous() {
        this.move(-1);
    }

    next() {
        this.move(1);
    }

    key(event) {
        if (event.altKey || event.ctrlKey || event.metaKey || this.thumbTargets.length < 2) {
            return;
        }
        const rtl = document.documentElement.dir === 'rtl';
        let handled = true;
        switch (event.key) {
            case 'ArrowLeft':
                this.move(rtl ? 1 : -1);
                break;
            case 'ArrowRight':
                this.move(rtl ? -1 : 1);
                break;
            case 'Home':
                this.index = 0;
                this.update(true);
                break;
            case 'End':
                this.index = this.thumbTargets.length - 1;
                this.update(true);
                break;
            default:
                handled = false;
        }
        if (handled) {
            event.preventDefault();
        }
    }

    move(step) {
        const total = this.thumbTargets.length;
        if (total < 2) {
            return;
        }
        this.index = (this.index + step + total) % total;
        this.update(false);
    }

    update(focusThumb) {
        const thumb = this.thumbTargets[this.index];
        if (!thumb || !this.hasStageTarget) {
            return;
        }
        const medium = this.safeMediaPath(thumb.dataset.medium);
        const large = this.safeMediaPath(thumb.dataset.large);
        if (medium && large) {
            this.stageTarget.src = large;
            this.stageTarget.srcset = `${medium} 960w, ${large} 2560w`;
        }
        this.stageTarget.alt = thumb.dataset.caption || '';
        if (thumb.dataset.width && thumb.dataset.height) {
            this.stageTarget.width = Number(thumb.dataset.width);
            this.stageTarget.height = Number(thumb.dataset.height);
        }
        if (this.hasCaptionTarget) {
            this.captionTarget.textContent = thumb.dataset.caption || '';
            this.captionTarget.hidden = !thumb.dataset.caption;
        }
        this.thumbTargets.forEach((item, i) => {
            if (i === this.index) {
                item.setAttribute('aria-current', 'true');
            } else {
                item.removeAttribute('aria-current');
            }
        });
        if (this.hasStatusTarget && this.statusTarget.dataset.template) {
            this.statusTarget.textContent = this.statusTarget.dataset.template
                .replace('{current}', String(this.index + 1))
                .replace('{total}', String(this.thumbTargets.length));
        }
        if (focusThumb) {
            thumb.focus();
        }
    }

    safeMediaPath(value) {
        // Meme origine uniquement, et seulement le controleur de medias : jamais une adresse externe ni un schema (javascript:, data:).
        return typeof value === 'string' && /^\/media\/[0-9a-f-]{36}\/(thumb|medium|large)$/.test(value) ? value : null;
    }
}
