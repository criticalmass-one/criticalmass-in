import BaseMapController from './base_map_controller';
import L from 'leaflet';
import polylineEncoded from 'polyline-encoded';
import { ActivityHeatUnderlay } from '../../lib/activity_heat_underlay';
import { removeDraft } from '../../lib/route_draft';
import { ROUTE_CASING, ROUTE_COLOR } from '../../lib/route_style';

// Die Ansicht einer geplanten Route: der Verlauf mit Anfang und Ende, darunter
// die eigene Heatmap (lib/activity_heat_underlay.js).
//
// Kommt die Seite nach dem Speichern aus dem Editor, nennt sie dessen Entwurf
// (`savedDraft`): Erst jetzt steht fest, dass die Route gespeichert ist, und der
// Entwurf kann weg.
//
// Die Schreibweise der naechsten Zeile ist vorgegeben: Der
// lazy-controller-loader erkennt genau diesen einzeiligen Kommentar.
/* stimulusFetch: 'lazy' */
export default class extends BaseMapController {
    static values = {
        ...BaseMapController.values,
        polyline: String,
        heatUrls: Array,
        savedDraft: String,
    };

    connect() {
        if (this.savedDraftValue) {
            removeDraft(this.savedDraftValue);
        }

        super.connect();

        const latLngs = polylineEncoded.decode(this.polylineValue);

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
