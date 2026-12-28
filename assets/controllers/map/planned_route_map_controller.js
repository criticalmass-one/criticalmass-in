import BaseMapController from './base_map_controller';
import L from 'leaflet';
import polylineEncoded from 'polyline-encoded';
import { ActivityHeatUnderlay } from '../../lib/activity_heat_underlay';
import { removeDraft } from '../../lib/route_draft';
import { segmentLook } from '../../lib/route_look';
import { cumulativeKilometers, placeAt } from '../../lib/route_profile';
import { routeRuns } from '../../lib/route_runs';
import { SEGMENT_OPEN } from '../../lib/route_segment_queue';
import { ROUTE_CASING, placeProfileMarker } from '../../lib/route_style';

// Die Ansicht einer geplanten Route: der Verlauf mit Anfang und Ende, darunter
// die eigene Heatmap (lib/activity_heat_underlay.js). Abschnitte, die Wegen folgen
// sollten, aber nicht gerechnet sind (lib/route_runs.js), sind gestrichelt wie im
// Editor — eine Gerade ist dort kein Weg.
//
// Hat die Route Hoehen, steht unter der Karte ihr Hoehenprofil
// (track_analysis_controller.js). Dessen Ereignisse `track-analysis:hover` und
// `track-analysis:leave` setzen hier einen Punkt an die Stelle unter dem Zeiger.
//
// Die Karte steht mitten in der Seite: Das Mausrad bewegt die Seite, bis jemand
// die Karte mit der Maus anfasst; danach zoomt es, bis die Seite verlassen wird.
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
        waypoints: Array,
        heatUrls: Array,
        savedDraft: String,
    };

    connect() {
        if (this.savedDraftValue) {
            removeDraft(this.savedDraftValue);
        }

        super.connect();

        // Das Mausrad soll die Seite bewegen, bis jemand die Karte anfasst.
        this.map.scrollWheelZoom.disable();
        this.map.once('mousedown', () => this.map?.scrollWheelZoom.enable());

        const latLngs = polylineEncoded.decode(this.polylineValue);

        if (latLngs.length) {
            const casing = L.polyline(latLngs, { color: ROUTE_CASING, weight: 8, opacity: 0.9, interactive: false }).addTo(this.map);

            for (const run of routeRuns(latLngs.length, this.waypointsValue)) {
                const look = segmentLook(run.open ? SEGMENT_OPEN : null);

                L.polyline(latLngs.slice(run.from, run.to + 1), {
                    color: look.color,
                    weight: 4,
                    dashArray: look.dashArray,
                    lineCap: look.lineCap,
                    interactive: false,
                }).addTo(this.map);
            }

            for (const [latLng, color] of [[latLngs[latLngs.length - 1], '#dc3545'], [latLngs[0], '#198754']]) {
                L.circleMarker(latLng, { radius: 7, color: '#fff', weight: 2, fillColor: color, fillOpacity: 1, interactive: false }).addTo(this.map);
            }

            this.fitTo(casing);
        }

        this.latLngs = latLngs;
        this.kilometers = cumulativeKilometers(latLngs);
        // Entsteht erst, wenn der Zeiger zum ersten Mal auf dem Hoehenprofil liegt.
        this.profileMarker = null;

        this.onProfileHover = (event) => {
            const place = placeAt(this.latLngs, this.kilometers, event.detail?.kilometers);

            if (place && this.map) {
                this.profileMarker = placeProfileMarker(this.map, this.profileMarker, place);
            }
        };
        this.onProfileLeave = () => this.profileMarker?.remove();

        document.addEventListener('track-analysis:hover', this.onProfileHover);
        document.addEventListener('track-analysis:leave', this.onProfileLeave);

        this.heat = new ActivityHeatUnderlay(this.map, this.heatUrlsValue).addTo();
    }

    disconnect() {
        document.removeEventListener('track-analysis:hover', this.onProfileHover);
        document.removeEventListener('track-analysis:leave', this.onProfileLeave);

        if (this.heat) {
            this.heat.remove();
            this.heat = null;
        }

        super.disconnect();
    }
}
