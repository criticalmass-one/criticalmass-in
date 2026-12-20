import BaseMapController from './base_map_controller';
import L from 'leaflet';
import polylineEncoded from 'polyline-encoded';
import { HeatLineLayer, projectLine } from '../../lib/heat_line_layer';

// Alle eigenen Tracks als Heatmap. Der Bestand kommt einmal in einem Stueck,
// Jahr, Zeitraum und Stadt filtern danach im Browser. Das Jahr ist nur eine
// Abkuerzung fuer Von und Bis.
//
// Die Schreibweise der naechsten Zeile ist vorgegeben: Der
// lazy-controller-loader erkennt genau diesen einzeiligen Kommentar.
/* stimulusFetch: 'lazy' */
export default class extends BaseMapController {
    static targets = ['map', 'filter', 'count', 'year', 'from', 'until', 'city'];
    static values = {
        ...BaseMapController.values,
        url: String,
    };

    get mapElement() {
        return this.mapTarget;
    }

    async connect() {
        this.tracks = [];

        super.connect();

        this.map.zoomControl.setPosition('bottomright');
        this.addFullscreenControl();
        this.layer = new HeatLineLayer().addTo(this.map);
        this.restoreFilter();

        let data;

        try {
            data = await this.loadJson(this.urlValue);
        } catch (e) {
            console.warn('[user-heatmap] Tracks konnten nicht geladen werden', e);

            if (this.map) {
                this.countTarget.textContent = 'Laden fehlgeschlagen';
            }

            return;
        }

        if (!this.map) {
            return;
        }

        for (const { date, city, polyline } of data.tracks) {
            const latLngs = polylineEncoded.decode(polyline);

            if (latLngs.length > 1) {
                this.tracks.push({ date, city, latLngBounds: L.latLngBounds(latLngs), ...projectLine(latLngs) });
            }
        }

        this.filter();
        this.fitToTracks();
    }

    // ---------- Filter ----------

    submit(event) {
        event.preventDefault();
    }

    changeYear() {
        const year = this.yearTarget.value;

        this.fromTarget.value = year ? `${year}-01-01` : '';
        this.untilTarget.value = year ? `${year}-12-31` : '';
        this.changeFilter();
    }

    changeDate() {
        this.syncYear();
        this.changeFilter();
    }

    changeCity() {
        this.filter();
        this.fitToTracks();
    }

    // Der Ausschnitt bleibt stehen, damit sich Jahre vergleichen lassen —
    // ausser dort ist nach dem Filtern nichts mehr zu sehen.
    changeFilter() {
        this.filter();

        const view = this.map.getBounds();

        if (!this.visible.some((track) => view.intersects(track.latLngBounds))) {
            this.fitToTracks();
        }
    }

    filter() {
        const from = this.fromTarget.value;
        const until = this.untilTarget.value;
        const city = this.hasCityTarget ? this.cityTarget.value : '';

        this.visible = this.tracks.filter((track) => (!city || track.city === city)
            && (!from || (track.date && track.date >= from))
            && (!until || (track.date && track.date <= until)));

        this.layer.setLines(this.visible);
        this.countTarget.textContent = 1 === this.visible.length ? '1 Track' : `${this.visible.length} Tracks`;
        this.updateAddress({ from, until, city });
    }

    fitToTracks() {
        if (!this.visible.length) {
            return;
        }

        const bounds = L.latLngBounds([]);
        this.visible.forEach((track) => bounds.extend(track.latLngBounds));
        this.map.fitBounds(bounds, {
            paddingTopLeft: this.filterPadding(),
            paddingBottomRight: [50, 30],
            maxZoom: 15,
        });
    }

    // Der Filter schwebt ueber der Karte; eingepasst wird in den freien Teil:
    // rechts daneben oder, wo er die ganze Breite einnimmt, darunter.
    filterPadding() {
        const { offsetLeft, offsetTop, offsetWidth, offsetHeight } = this.filterTarget;

        return offsetWidth < this.element.clientWidth / 2
            ? [offsetLeft + offsetWidth + 20, 30]
            : [30, offsetTop + offsetHeight + 20];
    }

    syncYear() {
        const from = this.fromTarget.value;
        const year = from.slice(0, 4);
        const whole = from === `${year}-01-01` && this.untilTarget.value === `${year}-12-31`;

        this.yearTarget.value = whole ? year : '';

        // Ein Jahr ohne Tracks steht nicht zur Auswahl; die Liste waere sonst leer.
        if (-1 === this.yearTarget.selectedIndex) {
            this.yearTarget.value = '';
        }
    }

    // ---------- Adresse ----------

    restoreFilter() {
        const params = new URLSearchParams(window.location.search);

        this.fromTarget.value = params.get('from') || '';
        this.untilTarget.value = params.get('until') || '';
        this.syncYear();

        if (this.hasCityTarget) {
            this.cityTarget.value = params.get('city') || '';

            if (-1 === this.cityTarget.selectedIndex) {
                this.cityTarget.value = '';
            }
        }
    }

    updateAddress(filter) {
        const params = new URLSearchParams(Object.entries(filter).filter(([, value]) => value));
        const query = params.toString();

        window.history.replaceState(window.history.state, '', window.location.pathname + (query ? `?${query}` : ''));
    }

    // ---------- Vollbild ----------

    // Das iPhone kennt fuer Seiten kein Vollbild; dort entfaellt der Knopf.
    addFullscreenControl() {
        if (!document.fullscreenEnabled) {
            return;
        }

        const control = L.control({ position: 'bottomright' });

        control.onAdd = () => {
            const container = L.DomUtil.create('div', 'leaflet-bar leaflet-control');
            const button = L.DomUtil.create('a', 'user-heatmap__fullscreen', container);
            button.href = '#';
            button.title = 'Vollbild';
            button.setAttribute('role', 'button');
            button.setAttribute('aria-label', button.title);
            button.innerHTML = '<i class="far fa-expand" aria-hidden="true"></i>';

            L.DomEvent.disableClickPropagation(container);
            L.DomEvent.on(button, 'click', (event) => {
                L.DomEvent.preventDefault(event);

                if (document.fullscreenElement) {
                    document.exitFullscreen();
                } else {
                    this.element.requestFullscreen();
                }
            });

            return container;
        };

        control.addTo(this.map);
    }
}
