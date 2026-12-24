import BaseMapController from './base_map_controller';
import L from 'leaflet';
import polylineEncoded from 'polyline-encoded';
import { safeUrl } from '../../lib/safe_html';

const COLORS = {
    tracks: '#337ab7',
    criticalmaps: '#d63384',
};

/**
 * Legt alle Routen einer Stadt halbtransparent übereinander: je Tour den
 * längsten Track und die Critical-Maps-Gruppenroute. Häufig gefahrene
 * Strecken werden dadurch dunkler. Ein Klick öffnet die Tour.
 */
/* stimulusFetch: 'lazy' */
export default class extends BaseMapController {
    static values = {
        ...BaseMapController.values,
        url: String,
    };

    async connect() {
        super.connect();

        let data;

        try {
            data = await this.loadJson(this.urlValue);
        } catch (error) {
            return;
        }

        if (!this.map || !data || !Array.isArray(data.lines)) {
            return;
        }

        const group = L.featureGroup();

        data.lines.forEach((line) => {
            const latLngs = polylineEncoded.decode(line.polyline);

            if (!latLngs.length) {
                return;
            }

            const link = document.createElement('a');
            link.href = safeUrl(line.url) ?? '#';
            link.textContent = `${line.date} ${line.title}`;

            L.polyline(latLngs, {
                color: COLORS[line.source] || COLORS.tracks,
                weight: 3,
                opacity: 0.35,
            }).bindPopup(link).addTo(group);
        });

        group.addTo(this.map);
        this.fitTo(group);
    }
}
