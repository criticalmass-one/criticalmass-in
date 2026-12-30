import L from 'leaflet';
import { iconControl } from './map_helpers';

// Ein Knopf auf der Karte, der sie auf den eigenen Standort stellt und ihn mit
// Punkt und Genauigkeitskreis zeigt. Die Position bleibt im Browser: Sie wird
// weder gespeichert noch gesendet noch protokolliert.
//
// Punkt und Kreis nehmen keine Klicks an. Auf einer Karte, auf der Klicks etwas
// bedeuten (Routeneditor), geht der Klick durch sie hindurch an die Karte.

const MAX_ZOOM = 14;
const TIMEOUT_MILLISECONDS = 10000;
// Die Frist des Browsers laeuft erst, wenn die Erlaubnis erteilt ist. Bleibt die
// Frage unbeantwortet, endet der Beschaeftigt-Zustand trotzdem.
const GUARD_MILLISECONDS = 20000;
const FAILED_MILLISECONDS = 2500;
const COLOR = '#1c7ed6';

export class LocateControl {
    /**
     * @param {L.Map} map
     * @param {object} [options]
     * @param {string} [options.position] Leaflets Ecke fuer den Knopf
     * @param {() => object} [options.fitOptions] Optionen fuer fitBounds(), etwa der Rand neben einem Bedienfeld
     * @param {() => void} [options.onLocate] gerufen, bevor die Karte auf den Standort gestellt wird
     */
    constructor(map, { position = 'topleft', fitOptions = null, onLocate = null } = {}) {
        this.map = map;
        this.position = position;
        this.fitOptions = fitOptions;
        this.onLocate = onLocate;
        this.busy = false;
        this.layer = null;

        this.onFound = this.onFound.bind(this);
        this.onError = this.onError.bind(this);
    }

    addTo() {
        if (this.control) {
            return this;
        }

        this.control = iconControl({
            position: this.position,
            className: 'map-locate',
            title: 'Mein Standort',
            icon: 'location-arrow',
            onClick: () => this.locate(),
        }).addTo(this.map);
        this.button = this.control.button;

        this.map.on('locationfound', this.onFound);
        this.map.on('locationerror', this.onError);

        return this;
    }

    remove() {
        clearTimeout(this.guard);
        clearTimeout(this.failedTimer);

        if (!this.map) {
            return;
        }

        this.map.stopLocate();
        this.map.off('locationfound', this.onFound);
        this.map.off('locationerror', this.onError);

        if (this.layer) {
            this.layer.remove();
            this.layer = null;
        }

        if (this.control) {
            this.control.remove();
        }

        this.map = null;
    }

    locate() {
        if (this.busy || !this.map) {
            return;
        }

        this.setBusy(true);
        this.setFailed(false);
        this.guard = setTimeout(() => this.fail(), GUARD_MILLISECONDS);
        // Ohne setView: Eingepasst wird selbst, neben einem Bedienfeld.
        this.map.locate({ setView: false, enableHighAccuracy: true, timeout: TIMEOUT_MILLISECONDS, maximumAge: 0 });
    }

    onFound(event) {
        if (!this.map) {
            return;
        }

        clearTimeout(this.guard);
        this.setBusy(false);
        this.setFailed(false);

        if (this.layer) {
            this.layer.remove();
        }

        const radius = Number.isFinite(event.accuracy) ? event.accuracy : 0;

        this.layer = L.layerGroup([
            L.circle(event.latlng, { radius, color: COLOR, weight: 1, fillOpacity: 0.12, interactive: false }),
            L.circleMarker(event.latlng, { radius: 6, color: '#fff', weight: 2, fillColor: COLOR, fillOpacity: 1, interactive: false }),
        ]).addTo(this.map);

        if (this.onLocate) {
            this.onLocate();
        }

        this.map.fitBounds(event.latlng.toBounds(Math.max(radius, 1) * 2), { ...(this.fitOptions ? this.fitOptions() : {}), maxZoom: MAX_ZOOM });
    }

    // Abgelehnt, nicht verfuegbar oder Frist abgelaufen.
    onError() {
        this.fail();
    }

    fail() {
        clearTimeout(this.guard);

        if (!this.map || !this.busy) {
            return;
        }

        this.setBusy(false);
        this.setFailed(true);
        this.failedTimer = setTimeout(() => this.setFailed(false), FAILED_MILLISECONDS);
    }

    setBusy(busy) {
        this.busy = busy;
        this.button.classList.toggle('map-locate--busy', busy);
        this.button.setAttribute('aria-busy', busy ? 'true' : 'false');
    }

    setFailed(failed) {
        clearTimeout(this.failedTimer);
        this.button.classList.toggle('map-locate--failed', failed);
    }
}
