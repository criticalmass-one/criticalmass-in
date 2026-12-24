// controllers/query_map_controller.js
import BaseMapController from './base_map_controller';
import L from 'leaflet';
import { compileTemplate } from '../../lib/mini_template';

// Helfer fuer das Popup-Template der Promotionsseite (templates/Promotion/
// index.html.twig, <template id="ride-popup">). Sie hingen frueher am alten
// map_controller.js und gingen beim Umbau auf Stimulus verloren — seitdem
// warf jedes Popup "Missing helper" und die Karte blieb ohne eine Tour.
// Datum und Uhrzeit in der Zeitzone der Stadt, wie die Tour-URL selbst.
const toDate = (value) => {
    if (value === null || value === undefined) {
        return null;
    }

    if (typeof value === 'number') {
        return new Date(value > 2e10 ? value : value * 1000);
    }

    return new Date(value);
};

const formatInCityZone = (item, locale, options) => {
    const date = toDate(item?.date_time ?? item?.dateTime);

    if (!date || Number.isNaN(date.getTime())) {
        return '';
    }

    return new Intl.DateTimeFormat(locale, { timeZone: item?.city?.timezone || 'Europe/Berlin', ...options }).format(date);
};

const DAY = { year: 'numeric', month: '2-digit', day: '2-digit' };

const POPUP_HELPERS = {
    formatDateLocal: (item) => formatInCityZone(item, 'de-DE', DAY),
    formatTimeLocal: (item) => formatInCityZone(item, 'de-DE', { hour: '2-digit', minute: '2-digit' }),
    rideUrl: (item) => {
        const citySlug = item?.city?.main_slug?.slug ?? '';

        // Ohne eigenen Slug liegt die Tour unter ihrem Datum; en-CA liefert JJJJ-MM-TT.
        return `/${citySlug}/${item?.slug || formatInCityZone(item, 'en-CA', DAY)}`;
    },
};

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
        apiQuery: String,
        apiType: { type: String, default: 'generic' },
        popupTemplateId: String
    };

    async connect() {
        super.connect();
        await this.loadAndRender();
    }

    async loadAndRender() {
        const url = this.apiQueryValue || this.element.dataset.apiQuery;
        if (!url) {
            return;
        }

        let json;

        try {
            json = await this.loadJson(url);
        } catch (e) {
            console.warn('[query-map] API-Request fehlgeschlagen', e);

            return;
        }

        const items = this.normalizeList(json);

        if (!items.length) {
            return;
        }

        const group = L.featureGroup();
        const icon = this.getIconForType(this.apiTypeValue);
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

        return tpl ? compileTemplate(tpl, POPUP_HELPERS) : null;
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
