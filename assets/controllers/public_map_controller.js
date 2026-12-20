import { Controller } from '@hotwired/stimulus';

/*
 * Carte publique des annonces (Lot 4.C, L4-g/L4-h/L4-r).
 *
 * - Leaflet et leaflet.markercluster sont servis LOCALEMENT (AssetMapper, assets/vendor), charges a la demande (import dynamique) : une page sans
 *   carte ne les telecharge pas. AUCUNE tuile tierce : fond neutre (CSS) + cercles de zone ; aucune requete vers un autre domaine (CSP inchangee).
 * - Vie privee : le serveur ne renvoie que des coordonnees DEJA degradees (0,01 degre, ~1 km). Chaque annonce est un CERCLE DE ZONE, jamais
 *   un point exact ; ce fichier ne calcule ni n'affiche aucune position plus precise.
 * - CSP stricte : aucun style en ligne ni innerHTML avec des donnees (tout texte passe par textContent ; les liens sont des chemins relatifs
 *   verifies), aucun eval. JSON lu apres response.ok ET verification du type application/json.
 * - Synchronisation carte <-> liste : le deplacement met a jour le parametre bbox de l'URL (replaceState) et le lien "liste de cette zone" ;
 *   la liste du catalogue reste la reference accessible (tout ce que montre la carte y figure).
 * - Accessibilite : carte et cercles atteignables au clavier (fleches/+/- pour la carte, Entree ou Espace pour ouvrir un cercle), regions
 *   annoncees (role="status"), mouvement reduit respecte (aucune animation si prefers-reduced-motion).
 */
const MIN_ZOOM = 6;
const MAX_ZOOM = 16;
const REFRESH_DELAY_MS = 350;
const MAX_SPAN_DEGREES = 20;
const FETCH_MARGIN_DEGREES = 0.01;
const MIN_ZONE_PIXELS = 7;
const GROUP_LIST_LIMIT = 10;

export default class extends Controller {
    static targets = ['canvas', 'status', 'listLink'];

    static values = { config: Object, labels: Object };

    async connect() {
        this.gone = false;
        this.requestId = 0;
        this.reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        this.setStatus(this.labelsValue.loading);

        try {
            this.leaflet = await import('leaflet');
            const clusters = await import('leaflet.markercluster');
            this.MarkerClusterGroup = clusters.MarkerClusterGroup;
        } catch (error) {
            this.setStatus(this.labelsValue.unavailable);
            return;
        }
        if (this.gone) {
            return;
        }

        this.canvasTarget.hidden = false;
        this.build();
        this.refresh();
    }

    disconnect() {
        this.gone = true;
        window.clearTimeout(this.timer);
        if (this.abort) {
            this.abort.abort();
        }
        if (this.map) {
            this.map.remove();
        }
        this.map = null;
        this.cluster = null;
        this.zones = null;
    }

    build() {
        const L = this.leaflet;
        const config = this.configValue;
        const motion = !this.reduceMotion;
        const [west, south, east, north] = config.defaultBounds;
        const area = L.latLngBounds([south, west], [north, east]);

        this.map = L.map(this.canvasTarget, {
            minZoom: MIN_ZOOM,
            maxZoom: MAX_ZOOM,
            maxBounds: area.pad(0.1),
            maxBoundsViscosity: 1,
            attributionControl: false,
            zoomControl: false,
            zoomAnimation: motion,
            fadeAnimation: motion,
            markerZoomAnimation: motion,
            inertia: motion,
        });
        this.limitZoomOut();
        L.control.zoom({ zoomInTitle: this.labelsValue.zoomIn, zoomOutTitle: this.labelsValue.zoomOut }).addTo(this.map);

        // Fournisseur de tuiles : DESACTIVE par defaut (decision du commanditaire). Un modele HTTPS n'arrive ici que s'il est configure cote serveur
        // ET que le domaine a ete ajoute a img-src par decision humaine ; sinon le navigateur bloque les tuiles et le fond neutre reste.
        if (typeof config.tilesUrl === 'string' && config.tilesUrl.startsWith('https://')) {
            L.tileLayer(config.tilesUrl, { maxZoom: MAX_ZOOM }).addTo(this.map);
        }

        const [bw, bs, be, bn] = config.bounds;
        this.map.fitBounds(L.latLngBounds([bs, bw], [bn, be]), { animate: false });

        this.cluster = new this.MarkerClusterGroup({
            showCoverageOnHover: false,
            zoomToBoundsOnClick: false,
            spiderfyOnMaxZoom: false,
            maxClusterRadius: 60,
            animate: motion,
            animateAddingMarkers: false,
            chunkedLoading: true,
            iconCreateFunction: (cluster) => this.clusterIcon(cluster),
        });
        this.cluster.on('clusterclick', (event) => this.openCluster(event));
        this.map.addLayer(this.cluster);

        this.map.on('resize', () => this.limitZoomOut());
        this.map.on('moveend', () => this.schedule());
        this.map.on('zoomend', () => this.resizeZones());
    }

    /**
     * Le serveur refuse un rectangle de plus de 20 degres (anti-aspiration) : on empeche donc de dezoomer au-dela de ce qu'une vue de cette taille
     * peut couvrir (une carte large a besoin d'un zoom minimal plus eleve), au lieu de laisser l'utilisateur sur une erreur.
     */
    limitZoomOut() {
        const size = this.map.getSize();
        const needed = Math.ceil(Math.log2((Math.max(size.x, size.y, 1) * 360) / (256 * (MAX_SPAN_DEGREES - 2))));
        this.map.setMinZoom(Math.min(MAX_ZOOM, Math.max(MIN_ZOOM, needed)));
    }

    schedule() {
        window.clearTimeout(this.timer);
        this.timer = window.setTimeout(() => this.refresh(), REFRESH_DELAY_MS);
    }

    /** Rectangle de la vue : "ouest,sud,est,nord", 5 decimales (format du parametre bbox du catalogue). */
    static box(west, south, east, north) {
        return [west, south, east, north].map((value) => value.toFixed(5)).join(',');
    }

    async refresh() {
        if (this.gone || !this.map) {
            return;
        }
        const view = this.map.getBounds();
        const viewBox = this.constructor.box(view.getWest(), view.getSouth(), view.getEast(), view.getNorth());
        this.syncUrl(viewBox);

        if (view.getNorth() - view.getSouth() > MAX_SPAN_DEGREES || view.getEast() - view.getWest() > MAX_SPAN_DEGREES) {
            this.show([], this.labelsValue.tooWide);

            return;
        }

        // Une marge d'une cellule (0,01 degre) : un cercle a cheval sur le bord de la vue est quand meme renvoye.
        const fetchBox = this.constructor.box(
            Math.max(-180, view.getWest() - FETCH_MARGIN_DEGREES),
            Math.max(-90, view.getSouth() - FETCH_MARGIN_DEGREES),
            Math.min(180, view.getEast() + FETCH_MARGIN_DEGREES),
            Math.min(90, view.getNorth() + FETCH_MARGIN_DEGREES),
        );
        const params = new URLSearchParams();
        for (const [name, value] of Object.entries(this.configValue.filters || {})) {
            if (Array.isArray(value)) {
                value.forEach((item) => params.append(`${name}[]`, String(item)));
            } else {
                params.set(name, String(value));
            }
        }
        params.set('bbox', fetchBox);

        const id = ++this.requestId;
        if (this.abort) {
            this.abort.abort();
        }
        this.abort = new AbortController();
        this.element.dataset.state = 'loading';
        this.setStatus(this.labelsValue.loading);

        let data = null;
        try {
            const response = await fetch(`${this.configValue.url}?${params.toString()}`, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                signal: this.abort.signal,
            });
            if (response.status === 429) {
                this.fail(id, this.labelsValue.throttled);

                return;
            }
            if (response.status === 400) {
                this.fail(id, this.labelsValue.tooWide);

                return;
            }
            const type = response.headers.get('Content-Type') || '';
            if (!response.ok || !/^application\/json\b/i.test(type)) {
                this.fail(id, this.labelsValue.error);

                return;
            }
            data = await response.json();
        } catch (error) {
            if (error && error.name === 'AbortError') {
                return;
            }
            this.fail(id, this.labelsValue.error);

            return;
        }
        if (id !== this.requestId || this.gone || !this.map) {
            return;
        }
        if (!data || !Array.isArray(data.items)) {
            this.fail(id, this.labelsValue.error);

            return;
        }

        this.show(data.items, typeof data.message === 'string' ? data.message : '');
        this.element.dataset.truncated = data.truncated === true ? 'true' : 'false';
    }

    fail(id, message) {
        if (id === this.requestId) {
            this.show([], message);
        }
    }

    /**
     * Met la carte a jour SANS tout reconstruire : les zones deja affichees (meme reference) sont conservees, seules les nouvelles sont ajoutees et
     * les sorties retirees. Une bulle ouverte ne se referme donc pas quand la carte se deplace (la bulle fait elle-meme bouger la carte).
     */
    show(items, message) {
        const L = this.leaflet;
        this.zones = this.zones || new Map();
        const wanted = new Map();
        for (const item of items) {
            if (item && typeof item.ref === 'string' && Number.isFinite(item.lat) && Number.isFinite(item.lng) && this.isLocalPath(item.url)) {
                wanted.set(item.ref, item);
            }
        }
        const gone = [];
        for (const [ref, layer] of this.zones) {
            const previous = layer.listing;
            const next = wanted.get(ref);
            if (!next || next.lat !== previous.lat || next.lng !== previous.lng || next.title !== previous.title || next.price !== previous.price || next.url !== previous.url) {
                gone.push(layer);
                this.zones.delete(ref);
            }
        }
        this.cluster.removeLayers(gone);
        const added = [];
        for (const [ref, item] of wanted) {
            if (!this.zones.has(ref)) {
                const layer = this.zone(L, item);
                this.zones.set(ref, layer);
                added.push(layer);
            }
        }
        this.cluster.addLayers(added);
        this.resizeZones();
        this.element.dataset.state = 'ready';
        this.setStatus(message);
    }

    /** Cercle de zone d'une annonce (jamais un marqueur ponctuel). */
    zone(L, item) {
        const circle = L.circle([item.lat, item.lng], {
            radius: this.configValue.radius,
            color: '#173b67',
            weight: 2,
            opacity: 0.9,
            fillColor: '#2f6fb5',
            fillOpacity: 0.25,
            bubblingMouseEvents: false,
        });
        circle.listing = item;
        circle.bindPopup(() => this.popup([item]), { maxWidth: 280 });
        circle.on('add', () => {
            const element = circle.getElement();
            if (!element) {
                return;
            }
            element.setAttribute('tabindex', '0');
            element.setAttribute('role', 'button');
            element.setAttribute('aria-label', `${item.title} - ${item.price}`);
            element.addEventListener('keydown', (event) => {
                if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();
                    circle.openPopup();
                }
            });
        });

        return circle;
    }

    /** Taille minimale lisible a petite echelle : le cercle ne rapetisse jamais sous MIN_ZONE_PIXELS (la zone n'est jamais REDUITE, seulement agrandie). */
    resizeZones() {
        if (!this.cluster || !this.map) {
            return;
        }
        const zoom = this.map.getZoom();
        const base = this.configValue.radius;
        this.cluster.eachLayer((layer) => {
            const latitude = layer.getLatLng().lat;
            const metersPerPixel = (156543.03392 * Math.cos((latitude * Math.PI) / 180)) / 2 ** zoom;
            layer.setRadius(Math.max(base, MIN_ZONE_PIXELS * metersPerPixel));
        });
    }

    clusterIcon(cluster) {
        const count = cluster.getChildCount();
        const size = count < 10 ? 'small' : count < 100 ? 'medium' : 'large';
        const inner = document.createElement('div');
        const hidden = document.createElement('span');
        hidden.className = 'visually-hidden';
        hidden.textContent = String(this.labelsValue.cluster || '').replace('{count}', String(count));
        const visible = document.createElement('span');
        visible.setAttribute('aria-hidden', 'true');
        visible.textContent = String(count);
        inner.append(hidden, visible);

        return this.leaflet.divIcon({ html: inner, className: `marker-cluster marker-cluster-${size}`, iconSize: this.leaflet.point(40, 40) });
    }

    /** Clic (ou Entree) sur un groupe : zoom sur son etendue ; si toutes ses annonces partagent la meme zone (ou zoom maximal), liste dans une bulle. */
    openCluster(event) {
        const cluster = event.layer;
        const bounds = cluster.getBounds();
        if (bounds.getSouthWest().equals(bounds.getNorthEast()) || this.map.getZoom() >= this.map.getMaxZoom()) {
            const items = cluster.getAllChildMarkers().map((layer) => layer.listing).filter(Boolean);
            this.leaflet.popup({ maxWidth: 300 }).setLatLng(cluster.getLatLng()).setContent(this.popup(items)).openOn(this.map);

            return;
        }
        this.map.fitBounds(bounds, { padding: [32, 32], animate: !this.reduceMotion, maxZoom: this.map.getMaxZoom() });
    }

    /** Contenu d'une bulle, construit par le DOM (textContent) : aucun HTML issu des donnees. */
    popup(items) {
        const root = document.createElement('div');
        root.dir = document.documentElement.dir || 'ltr';
        root.lang = document.documentElement.lang || '';
        const list = document.createElement('ul');
        for (const item of items.slice(0, GROUP_LIST_LIMIT)) {
            const row = document.createElement('li');
            const link = document.createElement('a');
            link.href = item.url;
            link.textContent = item.title;
            const price = document.createElement('bdi');
            price.textContent = ` ${item.price}`;
            row.append(link, price);
            list.append(row);
        }
        const note = document.createElement('small');
        note.textContent = items.length > GROUP_LIST_LIMIT ? `${this.labelsValue.group} (${items.length})` : this.labelsValue.zone;
        root.append(list, note);

        return root;
    }

    /** Reflete la vue dans l'URL (bbox) et dans le lien vers la liste de cette zone ; ne recharge rien. */
    syncUrl(viewBox) {
        const url = new URL(window.location.href);
        url.searchParams.set('bbox', viewBox);
        window.history.replaceState(window.history.state, '', url);

        if (this.hasListLinkTarget) {
            const params = new URLSearchParams();
            for (const [name, value] of Object.entries(this.configValue.filters || {})) {
                if (Array.isArray(value)) {
                    value.forEach((item) => params.append(`${name}[]`, String(item)));
                } else {
                    params.set(name, String(value));
                }
            }
            params.set('bbox', viewBox);
            this.listLinkTarget.href = `${this.configValue.listUrl}?${params.toString()}`;
        }
    }

    /** Chemin relatif au site (jamais un autre domaine, jamais javascript:). */
    isLocalPath(value) {
        return typeof value === 'string' && value.startsWith('/') && !value.startsWith('//') && !value.includes('\\');
    }

    setStatus(message) {
        if (this.hasStatusTarget) {
            this.statusTarget.textContent = message || '';
        }
    }
}
