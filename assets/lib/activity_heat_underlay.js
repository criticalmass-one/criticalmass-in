import L from 'leaflet';
import { HeatLineLayer } from './heat_line_layer';
import { coreOf, loadHeatLines } from './activity_heat_source';
import { HeatLoad } from './heat_load.js';
import { heatOpacity } from './heat_opacity.js';
import { iconControl } from './map_helpers';

// Die eigene Aktivitaeten-Heatmap als Hintergrund einer Karte, auf der es um
// etwas anderes geht (Routeneditor, Routenansicht): unter allem, was die Karte
// sonst zeichnet, gedaempft, und ueber einen Knopf auf der Karte abschaltbar.
//
// Die Deckkraft sinkt mit dem Zoom (lib/heat_opacity.js): Von nahem soll die
// Karte darunter lesbar bleiben.
//
// Die Linien kommen erst, wenn die Karte steht, Jahr fuer Jahr in der
// Reihenfolge der Adressen (das juengste zuerst). Gezeichnet wird aber nur
// zweimal: mit den ersten Linien und am Ende (lib/heat_load.js) — jede Zeichnung
// zeichnet den ganzen Bestand neu. Ist die Heatmap abgeschaltet, wird gar nichts
// geholt; Abschalten bricht ein laufendes Laden ab, Einschalten beginnt dann von
// vorn. Was bis dahin gezeichnet war, behaelt der Layer so lange. Schlaegt das
// Laden fehl, bleibt es still: Die Karte funktioniert auch ohne Hintergrund.

// Zwischen den Kacheln (200) und Leaflets Ebene fuer Linien (400): Die Route und
// ihre Marker liegen damit immer darueber.
const PANE = 'activityHeat';
const PANE_Z_INDEX = 250;

// Ein Schalter fuer alle Karten mit diesem Hintergrund.
const STORAGE_KEY = 'criticalmass.route.heatmap';

const START_DELAY_MILLISECONDS = 400;

export class ActivityHeatUnderlay {
    /**
     * @param {L.Map} map
     * @param {string[]} urls Jahres-Endpunkte, das juengste Jahr zuerst
     * @param {{position?: string, onFirstLines?: (bounds: L.LatLngBounds) => void}} [options]
     *     `position`: Leaflets Ecke fuer den Knopf — dort, wo kein Bedienfeld ihn verdeckt
     */
    constructor(map, urls, { position = 'topright', onFirstLines = null } = {}) {
        this.map = map;
        this.urls = Array.isArray(urls) ? urls : [];
        this.position = position;
        this.onFirstLines = onFirstLines;

        this.enabled = readSwitch();
    }

    /** Legt Ebene und Knopf an. Ohne Aktivitaeten gibt es beides nicht. */
    addTo() {
        if (!this.urls.length || this.layer) {
            return this;
        }

        const pane = this.map.getPane(PANE) || this.map.createPane(PANE);
        pane.style.zIndex = String(PANE_Z_INDEX);
        pane.style.opacity = String(heatOpacity(this.map.getZoom()));
        pane.style.pointerEvents = 'none';

        if (!window.matchMedia || !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            pane.style.transition = 'opacity .2s linear';
        }

        this.onZoom = () => {
            pane.style.opacity = String(heatOpacity(this.map.getZoom()));
        };
        this.map.on('zoomend', this.onZoom);

        this.layer = new HeatLineLayer({ counting: true, pane: PANE });
        this.loader = new HeatLoad({
            load: (onLines, options) => loadHeatLines(this.urls, onLines, {
                ...options,
                alive: () => !!this.map && options.alive(),
            }),
            // Eine neue Liste je Zeichnung: Der Layer zaehlt die Linien fuer seine Farbskala.
            show: (lines) => this.layer.setLines(lines),
            onFirst: (lines) => {
                if (this.onFirstLines) {
                    const bounds = L.latLngBounds([]);
                    coreOf(lines).forEach((line) => bounds.extend(line.latLngBounds));
                    this.onFirstLines(bounds);
                }
            },
        });
        this.control = iconControl({
            position: this.position,
            className: 'activity-heat-toggle',
            title: 'Heatmap',
            icon: 'fire',
            onClick: () => this.toggle(),
        }).addTo(this.map);
        this.button = this.control.button;
        this.updateButton();

        if (this.enabled) {
            this.layer.addTo(this.map);
            this.timer = setTimeout(() => this.loader.start(), START_DELAY_MILLISECONDS);
        }

        return this;
    }

    remove() {
        clearTimeout(this.timer);

        if (this.loader) {
            this.loader.stop();
        }

        if (this.map && this.onZoom) {
            this.map.off('zoomend', this.onZoom);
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
            this.loader.start();
        } else {
            // Der Zeitgeber des Aufbaus koennte noch laufen.
            clearTimeout(this.timer);
            this.loader.stop();
            this.layer.remove();
        }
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
