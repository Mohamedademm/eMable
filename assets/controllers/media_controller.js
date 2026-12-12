import { Controller } from '@hotwired/stimulus';

/*
 * Etape "Photos" de l'assistant : amelioration progressive. Sans JavaScript tout fonctionne par formulaires POST
 * (envoi, legende, principale, monter/descendre, supprimer) ; avec JavaScript :
 *  - envoi PHOTO PAR PHOTO avec progression (une requete par fichier : une photo refusee n'empeche pas les autres, et la
 *    limite post_max_size de PHP ne rejette pas tout le lot) ; choix par le champ fichier OU glisser-deposer ;
 *  - actions sur les photos sans rechargement : la zone "gallery" est remplacee par celle que le serveur renvoie
 *    (le serveur reste seul juge : controles, jetons CSRF, droits, ordre) ;
 *  - reordonnancement : boutons Monter/Descendre (clavier), Alt+Fleche haut/bas sur une photo, glisser-deposer a la souris
 *    (traduit en deplacements d'un cran vers les memes routes) ;
 *  - suppression en deux temps (premier appui = "Confirmer la suppression").
 * Le focus est restitue au meme controle apres chaque mise a jour ; les resultats sont annonces (role="status") et les
 * erreurs (role="alert"). Aucun style ni script en ligne, aucune image locale (CSP img-src 'self' data:).
 */
export default class extends Controller {
    static targets = ['form', 'input', 'submit', 'dropzone', 'dropHint', 'queue', 'status', 'alerts', 'gallery', 'rowTemplate', 'alertTemplate'];
    static values = {
        maxFiles: Number,
        maxBytes: Number,
        types: Array,
        texts: Object,
    };

    connect() {
        this.chain = Promise.resolve();
        this.draggedId = null;
        this.armed = null;
        this.armTimer = null;
        this.dragDepth = 0;
        this.dropHintDefault = this.dropHintTarget.textContent;

        this.handlers = {
            change: this.onChange.bind(this),
            submit: this.onSubmit.bind(this),
            keydown: this.onKeydown.bind(this),
            pointerdown: this.onPointerDown.bind(this),
            dragstart: this.onDragStart.bind(this),
            dragenter: this.onDragEnter.bind(this),
            dragover: this.onDragOver.bind(this),
            dragleave: this.onDragLeave.bind(this),
            drop: this.onDrop.bind(this),
            dragend: this.onDragEnd.bind(this),
            focusout: this.onFocusOut.bind(this),
            click: this.onClick.bind(this),
        };
        for (const [type, handler] of Object.entries(this.handlers)) {
            this.element.addEventListener(type, handler);
        }

        // L'envoi est automatique des que les photos sont choisies : le bouton ne sert plus qu'au mode sans JavaScript.
        this.submitTarget.hidden = true;
        this.dropHintTarget.hidden = false;
        this.enhance();
    }

    disconnect() {
        for (const [type, handler] of Object.entries(this.handlers)) {
            this.element.removeEventListener(type, handler);
        }
        clearTimeout(this.armTimer);
    }

    /* ---------- Textes et petits utilitaires ---------- */

    text(key, params = {}) {
        let message = this.textsValue[key] || '';
        for (const [name, value] of Object.entries(params)) {
            message = message.split('%' + name + '%').join(String(value));
        }
        return message;
    }

    say(message) {
        this.statusTarget.textContent = message || '';
    }

    showAlerts(messages) {
        this.alertsTarget.replaceChildren();
        for (const message of new Set(messages.filter(Boolean))) {
            const node = this.alertTemplateTarget.content.firstElementChild.cloneNode(true);
            node.querySelector('[data-text]').textContent = message;
            this.alertsTarget.append(node);
        }
    }

    items() {
        return Array.from(this.galleryTarget.querySelectorAll('li[data-media]'));
    }

    /** Boutons deplacement et poignee : visibles seulement quand le glisser-deposer a un sens (2 photos ou plus). */
    enhance() {
        const grips = this.galleryTarget.querySelectorAll('[data-media-grip]');
        const draggable = this.items().length > 1;
        for (const grip of grips) {
            grip.hidden = !draggable;
        }
    }

    /* ---------- Envoi de photos ---------- */

    onChange(event) {
        if (event.target === this.inputTarget) {
            const files = Array.from(this.inputTarget.files || []);
            this.inputTarget.value = '';
            this.enqueue(files);
        }
    }

    onDragEnter(event) {
        if (!this.hasFiles(event)) {
            return;
        }
        event.preventDefault();
        this.dragDepth += 1;
        this.dropzoneTarget.classList.add('is-active');
        this.dropHintTarget.textContent = this.text('dropActive');
    }

    hasFiles(event) {
        return Boolean(event.dataTransfer && Array.from(event.dataTransfer.types || []).includes('Files'));
    }

    onDragLeave(event) {
        if (!this.hasFiles(event)) {
            return;
        }
        this.dragDepth = Math.max(0, this.dragDepth - 1);
        if (this.dragDepth === 0) {
            this.resetDropzone();
        }
    }

    resetDropzone() {
        this.dragDepth = 0;
        this.dropzoneTarget.classList.remove('is-active');
        this.dropHintTarget.textContent = this.dropHintDefault;
    }

    enqueue(files) {
        if (files.length === 0) {
            return;
        }
        const rows = [];
        let count = Number(this.galleryTarget.dataset.count || 0);
        for (const file of files) {
            const row = this.newRow(file);
            let refusal = null;
            if (!this.typesValue.includes(file.type) && !/\.(jpe?g|png|webp)$/i.test(file.name)) {
                refusal = this.text('typeRefused');
            } else if (file.size > this.maxBytesValue) {
                refusal = this.text('sizeRefused');
            } else if (count >= this.maxFilesValue) {
                refusal = this.text('limitRefused');
            }
            if (refusal) {
                this.setRow(row, 'failed', refusal);
            } else {
                count += 1;
                rows.push({ row, file });
            }
        }
        if (rows.length === 0) {
            this.say(this.text('failed'));
            return;
        }
        this.run(async () => {
            let done = 0;
            for (const { row, file } of rows) {
                if (await this.uploadOne(file, row)) {
                    done += 1;
                }
            }
            this.say(this.text('summary', { done, total: files.length }));
            setTimeout(() => this.cleanQueue(), 2500);
        });
    }

    newRow(file) {
        const row = this.rowTemplateTarget.content.firstElementChild.cloneNode(true);
        row.querySelector('[data-name]').textContent = file.name;
        row.querySelector('[data-size]').textContent = this.formatSize(file.size);
        this.setRow(row, 'waiting');
        row.querySelector('[data-dismiss]').addEventListener('click', () => {
            row.remove();
            this.queueTarget.hidden = this.queueTarget.children.length === 0;
        });
        this.queueTarget.hidden = false;
        this.queueTarget.append(row);
        return row;
    }

    formatSize(bytes) {
        const mb = bytes / (1024 * 1024);
        return mb >= 1 ? mb.toFixed(1) + ' Mo' : Math.max(1, Math.round(bytes / 1024)) + ' Ko';
    }

    setRow(row, state, detail = '') {
        row.dataset.state = state;
        const bar = row.querySelector('[data-bar]');
        const label = row.querySelector('[data-state-text]');
        let message = detail;
        if (state === 'waiting') {
            message = this.text('waiting');
            bar.removeAttribute('value');
        } else if (state === 'uploading') {
            message = this.text('uploading', { percent: detail });
            bar.value = Number(detail);
        } else if (state === 'processing') {
            message = this.text('processing');
            bar.removeAttribute('value');
        } else if (state === 'done') {
            message = this.text('done');
            bar.value = 100;
        }
        label.textContent = message;
        bar.hidden = state === 'done' || state === 'failed';
        row.querySelector('[data-dismiss]').hidden = state !== 'failed';
        row.setAttribute('aria-busy', state === 'uploading' || state === 'processing' ? 'true' : 'false');
    }

    cleanQueue() {
        for (const row of Array.from(this.queueTarget.children)) {
            if (row.dataset.state === 'done') {
                row.remove();
            }
        }
        this.queueTarget.hidden = this.queueTarget.children.length === 0;
    }

    /** Envoie UNE photo ; le serveur repond par la redirection vers l'etape (page complete, messages flash compris). */
    async uploadOne(file, row) {
        this.setRow(row, 'uploading', '0');
        const reply = await new Promise((resolve) => {
            const xhr = new XMLHttpRequest();
            const body = new FormData();
            body.append('_token', this.formTarget.querySelector('input[name="_token"]').value);
            body.append('photos[]', file, file.name);
            xhr.open('POST', this.formTarget.getAttribute('action'));
            xhr.withCredentials = true;
            xhr.upload.onprogress = (progress) => {
                if (progress.lengthComputable) {
                    this.setRow(row, 'uploading', String(Math.round((progress.loaded / progress.total) * 100)));
                }
            };
            xhr.upload.onload = () => this.setRow(row, 'processing');
            xhr.onload = () => resolve({ ok: xhr.status >= 200 && xhr.status < 300, html: xhr.responseText });
            xhr.onerror = () => resolve(null);
            xhr.ontimeout = () => resolve(null);
            xhr.send(body);
        });
        if (!reply || !reply.ok) {
            this.setRow(row, 'failed', this.text('network'));
            return false;
        }
        const doc = new DOMParser().parseFromString(reply.html, 'text/html');
        if (!this.applyGallery(doc)) {
            this.setRow(row, 'failed', this.text('session'));
            return false;
        }
        const errors = this.flashes(doc, 'error');
        if (errors.length > 0) {
            this.setRow(row, 'failed', errors.join(' '));
            return false;
        }
        this.setRow(row, 'done');
        return true;
    }

    /* ---------- Actions sur les photos (formulaires de la galerie) ---------- */

    onSubmit(event) {
        const form = event.target;
        if (form === this.formTarget) {
            event.preventDefault();
            this.enqueue(Array.from(this.inputTarget.files || []));
            this.inputTarget.value = '';
            return;
        }
        if (!(form instanceof HTMLFormElement) || !this.galleryTarget.contains(form)) {
            return;
        }
        event.preventDefault();
        const button = event.submitter || form.querySelector('button[type="submit"]');
        if (button && button.hasAttribute('data-media-delete') && !this.confirmed(button)) {
            return;
        }
        this.run(() => this.perform(form));
    }

    /** Suppression en deux temps : le premier appui change le libelle, le second (dans les 6 s) confirme. */
    confirmed(button) {
        if (this.armed === button) {
            this.disarm();
            return true;
        }
        this.disarm();
        this.armed = button;
        const label = button.querySelector('[data-media-delete-label]');
        button.dataset.originalLabel = label.textContent;
        label.textContent = this.text('deleteConfirm');
        button.classList.add('is-armed');
        this.say(this.text('deleteConfirm'));
        this.armTimer = setTimeout(() => this.disarm(), 6000);
        return false;
    }

    disarm() {
        clearTimeout(this.armTimer);
        if (this.armed && this.armed.isConnected) {
            const label = this.armed.querySelector('[data-media-delete-label]');
            if (label && this.armed.dataset.originalLabel) {
                label.textContent = this.armed.dataset.originalLabel;
            }
            this.armed.classList.remove('is-armed');
        }
        this.armed = null;
    }

    onFocusOut(event) {
        if (this.armed && event.target === this.armed && event.relatedTarget !== this.armed) {
            this.disarm();
        }
    }

    onClick(event) {
        const dismiss = event.target.closest && event.target.closest('[data-media-delete]');
        if (this.armed && !dismiss) {
            this.disarm();
        }
    }

    async perform(form) {
        const action = form.getAttribute('action').split('/').pop();
        const id = form.closest('li[data-media]')?.dataset.media || null;
        const doc = await this.post(form);
        if (!doc) {
            return null;
        }
        this.afterAction(doc, id, action);
        return doc;
    }

    /** POST du formulaire tel quel (jeton compris) ; renvoie le document de la reponse, ou null apres avoir signale l'echec. */
    async post(form) {
        let response;
        try {
            response = await fetch(form.getAttribute('action'), {
                method: 'POST',
                body: new FormData(form),
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            });
        } catch (error) {
            this.showAlerts([this.text('network')]);
            return null;
        }
        const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
        if (!doc.querySelector('[data-media-target="gallery"]')) {
            // Pas de page d'etape en retour : session expiree, droit retire ou jeton refuse. Le serveur n'a rien change.
            this.showAlerts([this.text('session')]);
            return null;
        }
        return doc;
    }

    afterAction(doc, id, action) {
        this.applyGallery(doc);
        const errors = this.flashes(doc, 'error');
        this.showAlerts(errors);
        if (errors.length > 0) {
            return;
        }
        if ((action === 'up' || action === 'down') && id) {
            const items = this.items();
            const position = items.findIndex((li) => li.dataset.media === id) + 1;
            this.say(this.text('moved', { position, total: items.length }));
        } else {
            this.say(this.flashes(doc, 'success')[0] || '');
        }
    }

    flashes(doc, tone) {
        return Array.from(doc.querySelectorAll('.identity__flashes .alert--' + tone + ' p')).map((p) => p.textContent.trim());
    }

    /* ---------- Remplacement de la galerie et focus ---------- */

    focusSpec() {
        const active = document.activeElement;
        if (!active || !this.galleryTarget.contains(active)) {
            return null;
        }
        const li = active.closest('li[data-media]');
        const form = active.closest('form');
        return {
            id: li ? li.dataset.media : null,
            action: form ? form.getAttribute('action').split('/').pop() : null,
            input: active.matches('input'),
        };
    }

    /**
     * Remplace la zone par celle du serveur. Le focus revient au meme controle et une legende en cours de saisie
     * (non enregistree) n'est pas perdue : un envoi qui se termine pendant la frappe ne doit rien effacer.
     */
    applyGallery(doc) {
        const fresh = doc.querySelector('[data-media-target="gallery"]');
        if (!fresh) {
            return false;
        }
        const gallery = this.galleryTarget;
        const spec = this.focusSpec();
        const typed = new Map();
        for (const input of gallery.querySelectorAll('input[name="caption"]')) {
            if (input.value !== input.defaultValue) {
                typed.set(input.id, { value: input.value, start: input.selectionStart, end: input.selectionEnd });
            }
        }
        gallery.replaceChildren(...Array.from(fresh.childNodes).map((node) => document.importNode(node, true)));
        gallery.dataset.count = fresh.dataset.count;
        this.enhance();
        for (const [id, draft] of typed) {
            const input = document.getElementById(id);
            if (input) {
                input.value = draft.value;
            }
        }
        if (spec) {
            this.restoreFocus(spec);
            const active = document.activeElement;
            if (active && typed.has(active.id) && typeof active.setSelectionRange === 'function') {
                active.setSelectionRange(typed.get(active.id).start, typed.get(active.id).end);
            }
        }
        return true;
    }

    restoreFocus(spec) {
        let target = null;
        const li = spec.id ? this.items().find((item) => item.dataset.media === spec.id) : null;
        if (li) {
            if (spec.input) {
                target = li.querySelector('input[name="caption"]');
            } else if (spec.action) {
                const fallback = { up: 'down', down: 'up' }[spec.action];
                target = li.querySelector('form[action$="/' + spec.action + '"] button')
                    || (fallback && li.querySelector('form[action$="/' + fallback + '"] button'))
                    || li.querySelector('form[action$="/caption"] input');
            }
            target = target || li;
        }
        (target || this.galleryTarget).focus();
    }

    /* ---------- Clavier : Alt + fleche haut/bas deplace la photo ---------- */

    onKeydown(event) {
        if (!event.altKey || (event.key !== 'ArrowUp' && event.key !== 'ArrowDown')) {
            return;
        }
        const li = event.target.closest && event.target.closest('li[data-media]');
        if (!li || !this.galleryTarget.contains(li)) {
            return;
        }
        const direction = event.key === 'ArrowUp' ? 'up' : 'down';
        const form = li.querySelector('form[action$="/' + direction + '"]');
        if (form) {
            event.preventDefault();
            form.requestSubmit(form.querySelector('button[type="submit"]'));
        }
    }

    /* ---------- Souris : glisser-deposer d'une photo ---------- */

    onPointerDown(event) {
        const grip = event.target.closest && event.target.closest('[data-media-grip]');
        if (grip && event.pointerType !== 'touch') {
            // Seule la poignee rend la ligne deplacable : les champs de legende gardent la selection de texte a la souris.
            grip.closest('li[data-media]').draggable = true;
        }
    }

    onDragStart(event) {
        const li = event.target.closest && event.target.closest('li[data-media]');
        if (!li || !li.draggable || !this.galleryTarget.contains(li)) {
            return;
        }
        this.draggedId = li.dataset.media;
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', this.draggedId);
        li.classList.add('is-dragging');
    }

    onDragOver(event) {
        if (this.hasFiles(event)) {
            event.preventDefault(); // autorise le depot de fichiers sur toute la zone d'envoi
            return;
        }
        if (!this.draggedId) {
            return;
        }
        const target = event.target.closest && event.target.closest('li[data-media]');
        if (!target || !this.galleryTarget.contains(target)) {
            return;
        }
        event.preventDefault();
        event.dataTransfer.dropEffect = 'move';
        for (const item of this.items()) {
            item.classList.toggle('is-drop-target', item === target && item.dataset.media !== this.draggedId);
        }
    }

    onDrop(event) {
        if (this.hasFiles(event)) {
            event.preventDefault();
            this.resetDropzone();
            this.enqueue(Array.from(event.dataTransfer.files));
            return;
        }
        if (!this.draggedId) {
            return;
        }
        const target = event.target.closest && event.target.closest('li[data-media]');
        const id = this.draggedId;
        this.endDrag();
        if (!target || !this.galleryTarget.contains(target)) {
            return;
        }
        event.preventDefault();
        const items = this.items();
        const from = items.findIndex((li) => li.dataset.media === id);
        const to = items.indexOf(target);
        if (from >= 0 && to >= 0 && from !== to) {
            this.run(() => this.moveTo(id, from, to));
        }
    }

    onDragEnd() {
        this.endDrag();
    }

    endDrag() {
        this.draggedId = null;
        for (const item of this.items()) {
            item.classList.remove('is-dragging', 'is-drop-target');
            item.draggable = false;
        }
    }

    /** Un deplacement de n crans = n appels aux routes "monter"/"descendre" existantes (le serveur valide chacun). */
    async moveTo(id, from, to) {
        const direction = to > from ? 'down' : 'up';
        for (let step = 0; step < Math.abs(to - from); step += 1) {
            const li = this.items().find((item) => item.dataset.media === id);
            const form = li && li.querySelector('form[action$="/' + direction + '"]');
            if (!form) {
                return;
            }
            const doc = await this.post(form);
            if (!doc) {
                return;
            }
            this.applyGallery(doc);
            const errors = this.flashes(doc, 'error');
            if (errors.length > 0) {
                this.showAlerts(errors);
                return;
            }
        }
        const items = this.items();
        const position = items.findIndex((li) => li.dataset.media === id) + 1;
        this.say(this.text('moved', { position, total: items.length }));
        const moved = items[position - 1];
        if (moved) {
            moved.focus();
        }
    }

    /* ---------- Une seule operation a la fois ---------- */

    run(task) {
        this.chain = this.chain.then(async () => {
            this.galleryTarget.setAttribute('aria-busy', 'true');
            this.galleryTarget.classList.add('is-busy');
            this.say(this.text('busy'));
            this.showAlerts([]);
            try {
                await task();
            } catch (error) {
                this.showAlerts([this.text('network')]);
            } finally {
                this.galleryTarget.setAttribute('aria-busy', 'false');
                this.galleryTarget.classList.remove('is-busy');
            }
        });
        return this.chain;
    }
}
