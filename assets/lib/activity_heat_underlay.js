import L from 'leaflet';
import { HeatLineLayer } from './heat_line_layer';
import { coreOf, loadHeatLines } from './activity_heat_source';

// Die eigene Aktivitaeten-Heatmap als Hintergrund einer Karte, auf der es um
// etwas anderes geht (Routeneditor, Routenansicht): unter allem, was die Karte
// sonst zeichnet, gedaempft, und ueber einen Knopf auf der Karte abschaltbar.
//
// Die Linien kommen erst, wenn die Karte steht, Jahr fuer Jahr in der
// Reihenfolge der Adressen (das juengste zuerst). Ist die Heatmap abgeschaltet,
// wird gar nichts geholt. Schlaegt das Laden fehl, bleibt es still: Die Karte
// funktioniert auch ohne Hintergrund.

// Zwischen den Kacheln (200) und Leaflets Ebene fuer Linien (400): Die Route und
// ihre Marker liegen damit immer darueber.
const PANE = 'activityHeat';
const PANE_Z_INDEX = 250;
const PANE_OPACITY = 0.55;

// Ein Schalter fuer alle Karten mit diesem Hintergrund.
const STORAGE_KEY = 'criticalmass.route.heatmap';

const START_DELAY_MILLISECONDS = 400;

export class ActivityHeatUnderlay {
    /**
     * @param {L.Map} map
     * @param {string[]} urls Jahres-Endpunkte, das juengste Jahr zuerst
     * @param {{position?: string, onFirstLines?: (bounds: L.LatLngBounds) => void}} [options]
     */
    constructor(map, urls, { position = 'topright', onFirstLines = null } = {}) {
        this.map = map;
        this.urls = Array.isArray(urls) ? urls : [];
        this.position = position;
        this.onFirstLines = onFirstLines;

        this.lines = [];
        this.loading = false;
        this.loaded = false;
        this.enabled = readSwitch();
    }

    /** Legt Ebene und Knopf an. Ohne Aktivitaeten gibt es beides nicht. */
    addTo() {
        if (!this.urls.length || this.layer) {
            return this;
        }

        const pane = this.map.getPane(PANE) || this.map.createPane(PANE);
        pane.style.zIndex = String(PANE_Z_INDEX);
        pane.style.opacity = String(PANE_OPACITY);
        pane.style.pointerEvents = 'none';

        this.layer = new HeatLineLayer({ counting: true, pane: PANE });
        this.abort = new AbortController();
        this.control = this.createControl().addTo(this.map);

        if (this.enabled) {
            this.layer.addTo(this.map);
            this.timer = setTimeout(() => this.load(), START_DELAY_MILLISECONDS);
        }

        return this;
    }

    remove() {
        clearTimeout(this.timer);

        if (this.abort) {
            this.abort.abort();
        }

        if (this.control) {
            this.control.remove();
        }

        if (this.layer) {
            this.layer.remove();
        }

        this.map = null;
    }

    toggle() {
        this.enabled = !this.enabled;
        writeSwitch(this.enabled);
        this.updateButton();

        if (this.enabled) {
            this.layer.addTo(this.map);
            this.load();
        } else {
            this.layer.remove();
        }
    }

    async load() {
        if (this.loading || this.loaded || !this.map) {
            return;
        }

        this.loading = true;
        // Ein zweiter Versuch (aus, an) beginnt von vorn.
        this.lines = [];

        try {
            this.loaded = await loadHeatLines(this.urls, (lines) => this.addLines(lines), {
                alive: () => !!this.map,
                signal: this.abort.signal,
            });
        } catch (error) {
            // Bewusst still.
        } finally {
            this.loading = false;
        }
    }

    addLines(lines) {
        const first = !this.lines.length;

        for (const line of lines) {
            this.lines.push(line);
        }

        // Eine neue Liste: Der Layer zaehlt die Linien fuer seine Farbskala.
        this.layer.setLines(this.lines.slice());

        if (first && lines.length && this.onFirstLines) {
            const bounds = L.latLngBounds([]);
            coreOf(lines).forEach((line) => bounds.extend(line.latLngBounds));
            this.onFirstLines(bounds);
        }
    }

    createControl() {
        const control = L.control({ position: this.position });

        control.onAdd = () => {
            const container = L.DomUtil.create('div', 'leaflet-bar leaflet-control');
            const button = L.DomUtil.create('a', 'activity-heat-toggle', container);
            button.href = '#';
            button.title = 'Heatmap';
            button.setAttribute('role', 'button');
            button.setAttribute('aria-label', button.title);
            button.innerHTML = '<i class="far fa-fire" aria-hidden="true"></i>';

            L.DomEvent.disableClickPropagation(container);
            L.DomEvent.on(button, 'click', (event) => {
                L.DomEvent.preventDefault(event);
                this.toggle();
            });

            this.button = button;
            this.updateButton();

            return container;
        };

        return control;
    }

    updateButton() {
        if (this.button) {
            this.button.setAttribute('aria-pressed', this.enabled ? 'true' : 'false');
            this.button.classList.toggle('activity-heat-toggle--off', !this.enabled);
        }
    }
}

// Der Speicher kann fehlen oder gesperrt sein (privates Fenster): dann gilt der Standard „an“.
function readSwitch() {
    try {
        return '0' !== window.localStorage.getItem(STORAGE_KEY);
    } catch (error) {
        return true;
    }
}

function writeSwitch(enabled) {
    try {
        window.localStorage.setItem(STORAGE_KEY, enabled ? '1' : '0');
    } catch (error) {
        // Dann eben nur fuer diese Seite.
    }
}
