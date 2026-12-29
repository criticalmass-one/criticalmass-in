// Was die Karten zum Verorten von Fotos gemeinsam haben: die Linien der Tour
// zur Orientierung und der Tastenschritt eines Markers.
import L from 'leaflet';
import polylineEncoded from 'polyline-encoded';

function addLine(group, polyline, style) {
    let latLngs;

    try {
        latLngs = polylineEncoded.decode(polyline);
    } catch (error) {
        return;
    }

    if (latLngs.length >= 2) {
        // Nicht anklickbar: Ein Klick auf eine Linie soll ein Foto setzen koennen.
        L.polyline(latLngs, { ...style, interactive: false }).addTo(group);
    }
}

/**
 * Zeichnet den Routenverlauf (breit, durchscheinend) und darueber die Tracks
 * der Tour in der Farbe ihrer Fahrer.
 *
 * @param {L.Map} map
 * @param {Array<{polyline: string, color: ?string}>} lines
 * @param {string} route kodierte Polylinie oder leer
 * @param {function(?string): ?string} normalizeColor
 * @returns {L.FeatureGroup}
 */
export function addOrientation(map, lines, route, normalizeColor) {
    const group = L.featureGroup();

    if (route) {
        addLine(group, route, { color: '#0d6efd', weight: 6, opacity: 0.55 });
    }

    for (const line of lines) {
        if (line && typeof line.polyline === 'string') {
            addLine(group, line.polyline, { color: normalizeColor(line.color) || '#337ab7', weight: 3 });
        }
    }

    return group.addTo(map);
}

/** So viele Breitengrade, wie `pixels` Bildpunkte an dieser Stelle der Karte messen. */
export function degreesPerPixels(map, position, pixels) {
    const point = map.latLngToContainerPoint([position.latitude, position.longitude]);
    const above = map.containerPointToLatLng([point.x, point.y - pixels]);

    return Math.abs(above.lat - position.latitude);
}
