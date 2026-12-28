import L from 'leaflet';

// So sieht eine geplante Route auf der Karte aus, im Editor wie in der Ansicht:
// dunkel mit hellem Rand. Die Farben der Heatmap darunter (Blau ueber Rot bis
// Gelb) kommen darin nicht vor, die Route bleibt also ueber jeder Stelle lesbar.
export const ROUTE_COLOR = '#14171a';
export const ROUTE_CASING = '#ffffff';
// Abschnitte, die der Routing-Dienst nicht gerechnet hat (Ausfall, kein Weg).
export const ROUTE_WARNING = '#dc3545';

/**
 * Zeigt auf der Karte die Stelle der Route, auf die der Zeiger im Hoehenprofil
 * zeigt, im Editor wie in der Ansicht. Der Punkt entsteht erst beim ersten
 * Zeigen, mit dem echten Ort: Einen Platzhalter (etwa 0/0) gibt es nicht.
 *
 * @param {L.Map} map
 * @param {L.CircleMarker|null} marker der Punkt vom letzten Mal oder null
 * @param {number[]} place [Breite, Laenge]
 * @returns {L.CircleMarker} zum Merken und fuer marker.remove()
 */
export function placeProfileMarker(map, marker, place) {
    const shown = marker
        ? marker.setLatLng(place)
        : L.circleMarker(place, { radius: 7, color: '#fff', weight: 2, fillColor: '#0d6efd', fillOpacity: 1, interactive: false });

    if (!map.hasLayer(shown)) {
        shown.addTo(map);
    }

    return shown;
}
