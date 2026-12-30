import { SEGMENT_FAILED, SEGMENT_NO_ROUTE, SEGMENT_WORKING } from './route_segment_queue.js';

// So sieht eine geplante Route auf der Karte aus, im Editor wie in der Ansicht:
// dunkel mit hellem Rand. Die Farben der Heatmap darunter (Blau ueber Rot bis
// Gelb) kommen darin nicht vor, die Route bleibt also ueber jeder Stelle lesbar.
//
// Ohne Leaflet, damit die Tests (tests/js) das Modul laden koennen; Karten-Code
// liest die Farben weiter ueber route_style.js.
export const ROUTE_COLOR = '#14171a';
export const ROUTE_CASING = '#ffffff';
// Abschnitte, die der Routing-Dienst nicht gerechnet hat (Ausfall, kein Weg). Die
// Heatmap (heat_line_layer.js) belegt die Farbtoene von Blau ueber Violett und Rot
// bis Gelb; frei ist nur Gruen bis Cyan, und Gruen ist der Startpunkt.
export const ROUTE_WARNING = '#0c8599';

// Deckkraft des hellen Randes. Jeder Zustand hat ihn: Erst der Rand trennt die
// Linie von der Heatmap, auch eine gestrichelte.
const CASING = 0.9;

// Striche fuer alles, was nicht gerechnet ist. Mit stumpfem Ende: Ein rundes
// verlaengerte jeden Strich um die Linienstaerke und schloesse die Luecke fast.
// Die Animation in _route_editor.scss laeuft ueber genau eine Periode (16).
export const DASH = '8 8';

/**
 * Wie ein Abschnitt aussieht.
 *
 * @param {string|null} state null: gerechnet; sonst der Zustand aus SegmentQueue.status(),
 *                            jeder andere Text heisst „offen“
 * @returns {{color: string, casing: number, dashArray: string|null, lineCap: string, className: string}}
 */
export function segmentLook(state) {
    if (null === state) {
        return { color: ROUTE_COLOR, casing: CASING, dashArray: null, lineCap: 'round', className: '' };
    }

    if (SEGMENT_WORKING === state) {
        return { color: ROUTE_COLOR, casing: CASING, dashArray: DASH, lineCap: 'butt', className: 'route-editor__line--working' };
    }

    // Auch ein Abschnitt, dessen Rechenzeit beim Dienst abgelaufen ist.
    if (SEGMENT_FAILED === state) {
        return { color: ROUTE_WARNING, casing: CASING, dashArray: DASH, lineCap: 'butt', className: '' };
    }

    if (SEGMENT_NO_ROUTE === state) {
        return { color: ROUTE_WARNING, casing: CASING, dashArray: null, lineCap: 'round', className: '' };
    }

    // Offen: wie „wird gerechnet“, nur ohne Bewegung.
    return { color: ROUTE_COLOR, casing: CASING, dashArray: DASH, lineCap: 'butt', className: '' };
}
