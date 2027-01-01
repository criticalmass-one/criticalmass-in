import { Controller } from '@hotwired/stimulus';
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';

import { setWorkerUrl } from 'maplibre-gl';
import 'maplibre-gl/dist/maplibre-gl.css';
import '@maplibre/maplibre-gl-leaflet';

import iconRetinaUrl from 'leaflet/dist/images/marker-icon-2x.png';
import iconUrl from 'leaflet/dist/images/marker-icon.png';
import shadowUrl from 'leaflet/dist/images/marker-shadow.png';
import { fitOptions } from '../../lib/map_fit';
import { MAP_STYLE_URL, RASTER_TILE_URL } from '../../lib/map_sources';

const SINGLE_POINT_ZOOM = 11;

L.Icon.Default.mergeOptions({ iconRetinaUrl, iconUrl, shadowUrl });

// MapLibre GL 6 sucht seinen Web-Worker neben der eigenen Moduldatei
// (import.meta.url). Im webpack-Buendel steht dort der Pfad auf dem Build-
// Rechner (file:///…), MapLibre macht daraus eine leere Adresse, und der
// Browser laedt statt des Workers die HTML-Seite: keine Karte, nur grau.
// Deshalb die Adresse ausdruecklich setzen; webpack legt die Datei dafuer
// als eigenes Asset nach public/build (Endung .js, siehe webpack.config.js).
setWorkerUrl(new URL('maplibre-gl/dist/maplibre-gl-worker.mjs', import.meta.url).href);

// Erst holen, wenn wirklich eine Karte im Dokument steht. Ohne diese Zeile
// landet die gesamte Kartenmaschine im Startbuendel und wird auf JEDER Seite
// geladen — auch im Impressum und in der Datenschutzerklaerung, wo keine
// Karte steht. Es geht dabei nicht um ein paar Kilobyte: base_map_controller
// zieht MapLibre GL samt Leaflet herein, zusammen ueber fuenf Megabyte, die
// der Browser entpacken und auswerten muss, bevor irgendetwas bedienbar ist.
//
// Die Schreibweise ist vorgegeben: Der lazy-controller-loader erkennt genau
// diesen einzeiligen Kommentar und lehnt jede andere Form ab.
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static values = {
        centerLatitude: Number,
        centerLongitude: Number,
        zoom: { type: Number, default: 12 },
        lockMap: String,
        vector: { type: Boolean, default: true }
    };

    connect() {
        this.initMap();
        this.observeSize();
    }

    // Leaflet und MapLibre kennen nur die Groesse beim Aufbau. Waechst der
    // Kasten danach (auf der Tourseite etwa, wenn das Hoehenprofil
    // nachgeladen wird und die Karte in der Hoehe mitzieht), bleibt der neue
    // Teil grau. Der Beobachter zieht die Karte bei jeder Groessenaenderung
    // nach, hoechstens einmal je Bild.
    observeSize() {
        if (typeof ResizeObserver === 'undefined') {
            return;
        }

        this._resizeObserver = new ResizeObserver(() => {
            if (this._resizeFrame) {
                return;
            }

            this._resizeFrame = requestAnimationFrame(() => {
                this._resizeFrame = null;

                if (this.map) {
                    this.map.invalidateSize();
                }
            });
        });

        this._resizeObserver.observe(this.mapElement);
    }

    disconnect() {
        if (this._resizeObserver) {
            this._resizeObserver.disconnect();
            this._resizeObserver = null;
        }

        if (this._resizeFrame) {
            cancelAnimationFrame(this._resizeFrame);
            this._resizeFrame = null;
        }

        if (this._glLayer) {
            this.map.removeLayer(this._glLayer);
            this._glLayer = null;
        }

        if (this.map) {
            this.map.remove();
            this.map = null;
        }
    }

    // Wo die Karte sitzt. Ueblicherweise ist das Controller-Element selbst die
    // Karte; wer daneben noch eine Seitenleiste fuehrt, gibt hier das Feld an.
    get mapElement() {
        return this.element;
    }

    initMap() {
        const locked = this.hasLockMapValue && this.lockMapValue === 'true';

        this.map = L.map(this.mapElement, {
            zoomControl: !locked,
            maxBounds: [[180, -Infinity], [-180, Infinity]],
            maxBoundsViscosity: 1,
            minZoom: 1,
        });

        const lat = this.hasCenterLatitudeValue ? this.centerLatitudeValue : 51.1657;
        const lng = this.hasCenterLongitudeValue ? this.centerLongitudeValue : 10.4515;
        const zoom = this.zoomValue ?? 12;
        this.map.setView([lat, lng], zoom);

        if (this.vectorValue) {
            this._glLayer = L.maplibreGL({
                style: MAP_STYLE_URL,
            }).addTo(this.map);
        } else {
            L.tileLayer(RASTER_TILE_URL, {
                attribution: '&copy; OpenStreetMap contributors',
                maxZoom: 19
            }).addTo(this.map);
        }

        setTimeout(() => this.map.invalidateSize(), 80);
    }

    createMarker(lat, lng, options = {}) {
        return L.marker([lat, lng], options).addTo(this.map);
    }

    createFeatureGroup() {
        return L.featureGroup().addTo(this.map);
    }

    fitTo(layer) {
        const bounds = layer.getBounds ? layer.getBounds() : null;
        if (!bounds || !bounds.isValid()) {
            return;
        }

        // Ein einzelner Ort hat keine Ausdehnung. fitBounds() rechnet dafuer eine
        // unendliche Zoomstufe aus, und die Karte bleibt leer.
        if (bounds.getNorthEast().equals(bounds.getSouthWest())) {
            this.map.setView(bounds.getCenter(), SINGLE_POINT_ZOOM);
            return;
        }

        this.map.fitBounds(bounds, fitOptions(this.map.getSize()));
    }

    async loadJson(url) {
        const res = await fetch(url);
        if (!res.ok) {
            throw new Error('HTTP ' + res.status);
        }
        return res.json();
    }

    normalizeColor(input) {
        if (!input) return null;
        const c = String(input).trim();

        if (/^rgb\s*\(/i.test(c)) {
            const m = c.match(/rgb\s*\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)\s*\)/i);

            if (!m) {
                return c;
            }

            const toHex = (v) => {
                const n = Math.max(0, Math.min(255, parseInt(v, 10)));
                return n.toString(16).padStart(2, '0');
            };

            return `#${toHex(m[1])}${toHex(m[2])}${toHex(m[3])}`;
        }

        if (c.startsWith('#')) {
            return c;
        }

        if (/^[0-9a-fA-F]{6}$/.test(c)) {
            return `#${c}`;
        }

        if (/^[0-9a-fA-F]{3}$/.test(c)) {
            return `#${c}`;
        }

        return c;
    }

    disableInteraction() {
        if (!this.map) return;

        this.map.dragging.disable();
        this.map.touchZoom.disable();
        this.map.doubleClickZoom.disable();
        this.map.scrollWheelZoom.disable();
        this.map.boxZoom.disable();
        this.map.keyboard.disable();

        if (this.map.zoomControl) {
            this.map.removeControl(this.map.zoomControl);
            this.map.zoomControl = null;
        }

        // Nur kleine Vorschaukarten verzichten auf die Quellenangabe, sie steht dann in der Fusszeile.
        if (this.map.attributionControl && this.mapElement.clientHeight < 200) {
            this.map.attributionControl.remove();
            this.map.attributionControl = null;
        }

        this.element.style.cursor = 'default';
        this.element.classList.add('leaflet-interactions-disabled');

        this._interactionDisabled = true;
    }

    enableInteraction() {
        if (!this.map) return;

        this.map.dragging.enable();
        this.map.touchZoom.enable();
        this.map.doubleClickZoom.enable();
        this.map.scrollWheelZoom.enable();
        this.map.boxZoom.enable();
        this.map.keyboard.enable();

        if (!this.map.zoomControl) {
            this.map.zoomControl = L.control.zoom().addTo(this.map);
        }

        this.element.style.cursor = '';
        this.element.classList.remove('leaflet-interactions-disabled');
        this._interactionDisabled = false;
    }

    isInteractionDisabled() {
        return !!this._interactionDisabled;
    }
}
