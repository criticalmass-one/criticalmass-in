import L from 'leaflet';

// Die Farben der Route stehen in route_look.js (ohne Leaflet, fuer die Tests);
// Karten-Code liest sie von hier.
export { ROUTE_CASING, ROUTE_COLOR, ROUTE_WARNING } from './route_look.js';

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
