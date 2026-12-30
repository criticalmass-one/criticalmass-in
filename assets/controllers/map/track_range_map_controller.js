import BaseMapController from './base_map_controller';
import L from 'leaflet';
import polylineEncoded from 'polyline-encoded';

// jQuery ausdruecklich importieren: bootstrap-slider haengt sich per AMD an
// genau diese Instanz. Global ist es nicht mehr (kein autoProvidejQuery).
import $ from 'jquery';
import 'bootstrap-slider/dist/bootstrap-slider.min';
import 'bootstrap-slider/dist/css/bootstrap-slider.min.css';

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
    connect() {
        // Der Schieberegler muss auch dann bedienbar sein, wenn die Karte nicht
        // startet (fehlende Kacheln, WebGL aus): erst die Punkte, dann die Karte.
        if (!this.readLatLngs()) {
            return;
        }

        try {
            super.connect();
            this.initTrackRange();
        } catch (error) {
            console.warn('[track-range] Karte konnte nicht gestartet werden', error);
        }

        this.initSlider();
    }

    readLatLngs() {
        const latLngInput = document.getElementById('track_range_latLngList');

        if (!latLngInput) {
            console.warn('[track-range] #track_range_latLngList nicht gefunden');

            return false;
        }

        try {
            this.latLngList = JSON.parse(latLngInput.value);
        } catch (error) {
            console.warn('[track-range] Punkte in #track_range_latLngList sind kein JSON', error);

            return false;
        }

        this.currentLatLngs = this.latLngList.slice();

        return true;
    }

    initTrackRange() {
        this.trackLayer = L.polyline(this.latLngList, {
            color: 'red',
            weight: 4
        }).addTo(this.map);

        this.fitTo(this.trackLayer);

        this.dispatchPolylineAdd(this.encodeLatLngs(this.latLngList));
    }

    initSlider() {
        const sliderEl = document.getElementById('slider');

        if (!sliderEl) {
            console.warn('[track-range] #slider nicht gefunden');

            return;
        }

        const startInput = document.getElementById('track_range_startPoint');
        const endInput = document.getElementById('track_range_endPoint');
        const pointsInput = document.getElementById('track_range_points');

        if (!pointsInput) {
            console.warn('[track-range] #track_range_points nicht gefunden');
            return;
        }

        const startPoint = parseInt(startInput?.value ?? '0', 10);
        const endPoint = parseInt(endInput?.value ?? '0', 10);
        const points = parseInt(pointsInput.value, 10);

        if (!$.fn.slider) {
            console.warn('[track-range] bootstrap-slider nicht verfügbar');
            return;
        }

        const $slider = $(sliderEl);
        $slider.slider({
            id: 'rangeSlider',
            min: 0,
            max: points,
            range: true,
            value: [startPoint, endPoint],
            tooltip: 'hide'
        });

        $slider.on('slide', (evt) => {
            // Nur lesen: Es ist die Liste, mit der der Regler selbst weiterrechnet.
            const [beginValue, endValue] = evt.value;

            if (startInput) {
                startInput.value = beginValue;
            }

            if (endInput) {
                endInput.value = endValue;
            }

            const newLatLngs = this.latLngList.slice();

            const croppedEnd = endValue - beginValue;

            newLatLngs.splice(0, beginValue / 10);

            newLatLngs.splice(croppedEnd / 10, (newLatLngs.length - croppedEnd / 10) + 1);

            if (this.trackLayer) {
                this.trackLayer.setLatLngs(newLatLngs);
            }

            this.dispatchPolylineUpdate(this.encodeLatLngs(newLatLngs));
        });
    }

    encodeLatLngs(latLngs) {
        if (L.PolylineUtil && typeof L.PolylineUtil.encode === 'function') {
            return L.PolylineUtil.encode(latLngs);
        }

        return polylineEncoded.encode(latLngs);
    }

    dispatchPolylineAdd(encoded) {
        const evt = new Event('map-polyline-add');
        evt.identifier = 'range-polyline';
        evt.polylineString = encoded;
        evt.colorString = 'red';
        document.dispatchEvent(evt);
    }

    dispatchPolylineUpdate(encoded) {
        const evt = new Event('map-polyline-update');
        evt.identifier = 'range-polyline';
        evt.polylineString = encoded;
        evt.colorString = 'red';
        document.dispatchEvent(evt);
    }
}
