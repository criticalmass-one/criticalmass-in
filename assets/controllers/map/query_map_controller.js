// controllers/query_map_controller.js
import BaseMapController from './base_map_controller';
import L from 'leaflet';
import 'leaflet.markercluster';
import 'leaflet.markercluster/dist/MarkerCluster.Default.css';
import { compileTemplate } from '../../lib/mini_template';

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
export default class extends BaseMapController {
    static values = {
        ...BaseMapController.values,
        dataUrl: String,
        markerType: { type: String, default: 'generic' },
        popupTemplateId: String
    };

    async connect() {
        super.connect();
        await this.loadAndRender();
    }

    async loadAndRender() {
        if (!this.dataUrlValue) {
            return;
        }

        let json;

        try {
            json = await this.loadJson(this.dataUrlValue);
        } catch (e) {
            console.warn('[query-map] Kartendaten nicht geladen', e);

            return;
        }

        const items = this.normalizeList(json);

        if (!items.length) {
            return;
        }

        const clustered = items.length > 50;

        if (clustered) {
            this.map.setMaxZoom(19);
        }

        const group = clustered ? L.markerClusterGroup({ showCoverageOnHover: false }) : L.featureGroup();
        const icon = this.getIconForType(this.markerTypeValue);
        const popupTemplate = this.getPopupTemplate();

        for (const item of items) {
            const { lat, lng } = this.getLatLngFromItem(item);

            if (!Number.isFinite(lat) || !Number.isFinite(lng)) {
                continue;
            }

            const marker = L.marker([lat, lng], { icon });

            if (popupTemplate) {
                // Erst beim Oeffnen rendern: Ein fehlerhaftes Popup soll nicht
                // alle Markierungen verhindern, und 120 Popups vorab sind unnoetig.
                marker.bindPopup(() => popupTemplate(item));
            }

            group.addLayer(marker);
        }

        if (group.getLayers().length) {
            group.addTo(this.map);
            this.fitTo(group);
        }
    }

    normalizeList(json) {
        if (Array.isArray(json)) {
            return json;
        }

        if (Array.isArray(json.items)) {
            return json.items;
        }

        if (Array.isArray(json.results)) {
            return json.results;
        }

        return [];
    }

    getPopupTemplate() {
        const id = this.popupTemplateIdValue || this.element.dataset.popupTemplateId;

        if (!id) {
            return null;
        }

        const el = document.getElementById(id);

        if (!el) {
            return null;
        }

        const tpl = el.innerHTML.trim();

        return tpl ? compileTemplate(tpl) : null;
    }

    getLatLngFromItem(item) {
        const lat = parseFloat(item.latitude ?? item.lat ?? item?.location?.lat);
        const lng = parseFloat(item.longitude ?? item.lon ?? item.lng ?? item?.location?.lon);

        return { lat, lng };
    }

    getIconForType(type) {
        if (L.ExtraMarkers && typeof L.ExtraMarkers.icon === 'function') {
            const icons = {
                ride: ['fa-bicycle', 'red'],
                city: ['fa-university', 'blue'],
                photo: ['fa-camera', 'yellow'],
                location: ['fa-map-marker-alt', 'green']
            };

            const [icon, color] = icons[type] || ['fa-map-marker-alt', 'orange'];
            return L.ExtraMarkers.icon({
                icon,
                markerColor: color,
                shape: 'circle',
                prefix: 'fas'
            });
        }

        return new L.Icon.Default();
    }
}
