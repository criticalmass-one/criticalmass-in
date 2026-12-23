import L from 'leaflet';
import polylineEncoded from 'polyline-encoded';
import { projectLine } from './heat_line_layer';

// Holt die Linien einer persoenlichen Heatmap und bereitet sie fuer den
// HeatLineLayer vor. Gebraucht von der Heatmap-Seite selbst und von den Karten,
// die die eigenen Aktivitaeten nur als Hintergrund zeigen (Routeneditor,
// Routenansicht).

/**
 * Macht aus den Zeilen eines Heatmap-Endpunkts ({ polyline, … }) Linien fuer den
 * HeatLineLayer: projizierte Punkte, dazu die Grenzen in Grad und alles, was die
 * Zeile sonst mitbringt (Datum, Sportart, Stadt). Linien aus nur einem Punkt
 * fallen weg.
 */
export function heatLinesOf(tracks) {
    const lines = [];

    for (const { polyline, ...track } of tracks) {
        const latLngs = polylineEncoded.decode(polyline);

        if (latLngs.length > 1) {
            lines.push({ ...track, latLngBounds: L.latLngBounds(latLngs), ...projectLine(latLngs) });
        }
    }

    return lines;
}

/**
 * Holt die Adressen nacheinander und reicht die Linien stueckweise weiter.
 * Gibt false zurueck, wenn `alive` unterwegs nein sagt (die Karte ist weg);
 * ein Ladefehler kommt als Ausnahme beim Aufrufer an.
 *
 * @param {string[]} urls
 * @param {(lines: object[]) => void} onLines
 * @param {{alive?: () => boolean, signal?: AbortSignal}} [options]
 */
export async function loadHeatLines(urls, onLines, { alive = () => true, signal } = {}) {
    for (const url of urls) {
        const response = await fetch(url, { signal });

        if (!response.ok) {
            throw new Error('HTTP ' + response.status);
        }

        const data = await response.json();

        if (!alive()) {
            return false;
        }

        onLines(heatLinesOf(data.tracks));
    }

    return true;
}

/**
 * Bei sehr vielen Linien wuerde eine einzige Urlaubsfahrt den Ausschnitt auf
 * halb Europa aufziehen: Eingepasst wird dann nur, wo die meisten liegen.
 */
export function coreOf(lines) {
    if (lines.length < 300) {
        return lines;
    }

    const middle = ({ bounds }, axis) => (bounds.min[axis] + bounds.max[axis]) / 2;
    const ranges = ['x', 'y'].map((axis) => {
        const sorted = Float64Array.from(lines, (line) => middle(line, axis)).sort();

        return [axis, sorted[Math.floor(sorted.length * 0.1)], sorted[Math.floor(sorted.length * 0.9)]];
    });

    return lines.filter((line) => ranges.every(([axis, from, until]) => middle(line, axis) >= from && middle(line, axis) <= until));
}
