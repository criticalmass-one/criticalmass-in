import BaseMapController from './base_map_controller';
import L from 'leaflet';
import { ActivityHeatUnderlay } from '../../lib/activity_heat_underlay';
import { decodePolyline } from '../../lib/route_model';
import { ROUTE_CASING, ROUTE_COLOR } from '../../lib/route_style';

// Die Ansicht einer geplanten Route: der Verlauf mit Anfang und Ende, darunter
// die eigene Heatmap (lib/activity_heat_underlay.js).
//
// Die Schreibweise der naechsten Zeile ist vorgegeben: Der
// lazy-controller-loader erkennt genau diesen einzeiligen Kommentar.
/* stimulusFetch: 'lazy' */
export default class extends BaseMapController {
    static values = {
        ...BaseMapController.values,
        polyline: String,
        heatUrls: Array,
    };

    connect() {
        super.connect();

        const latLngs = decodePolyline(this.polylineValue);

        if (latLngs.length) {
            const casing = L.polyline(latLngs, { color: ROUTE_CASING, weight: 8, opacity: 0.9, interactive: false }).addTo(this.map);
            L.polyline(latLngs, { color: ROUTE_COLOR, weight: 4, interactive: false }).addTo(this.map);

            for (const [latLng, color] of [[latLngs[latLngs.length - 1], '#dc3545'], [latLngs[0], '#198754']]) {
                L.circleMarker(latLng, { radius: 7, color: '#fff', weight: 2, fillColor: color, fillOpacity: 1, interactive: false }).addTo(this.map);
            }

            this.fitTo(casing);
        }

        this.heat = new ActivityHeatUnderlay(this.map, this.heatUrlsValue).addTo();
    }

    disconnect() {
        if (this.heat) {
            this.heat.remove();
            this.heat = null;
        }

        super.disconnect();
    }
}
