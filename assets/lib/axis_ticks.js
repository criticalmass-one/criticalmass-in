// Die Beschriftung der Laengsachse einer Kurve (lib/series_chart.js): Kilometer
// oder Minuten. Ganze Zahlen, solange die Marken ganze Schritte machen — bei einer
// kurzen Strecke (Schritt 0,2 km) staende sonst mehrmals „0 km“ nebeneinander.

const MAX_DECIMALS = 3;

/**
 * Nachkommastellen, mit denen eine Achse dieser Schrittweite lesbar ist: 0 bis 3.
 *
 * @param {number} step Abstand zweier Marken
 * @returns {number}
 */
export function tickDecimals(step) {
    if (!Number.isFinite(step) || step <= 0) {
        return 0;
    }

    for (let decimals = 0; decimals < MAX_DECIMALS; decimals++) {
        const scaled = step * 10 ** decimals;

        if (Math.abs(scaled - Math.round(scaled)) < 1e-6) {
            return decimals;
        }
    }

    return MAX_DECIMALS;
}

/**
 * Die Beschriftung einer Marke: „5 km“, „0,2 km“, „2,5 km“. Alle Marken einer
 * Achse bekommen gleich viele Stellen.
 *
 * @param {number} value
 * @param {number} step Abstand zweier Marken
 * @param {string} unit
 * @returns {string}
 */
export function tickLabel(value, step, unit) {
    const decimals = tickDecimals(step);

    if (0 === decimals) {
        return `${Math.round(value)} ${unit}`;
    }

    return `${Number(value).toLocaleString('de-DE', { minimumFractionDigits: decimals, maximumFractionDigits: decimals })} ${unit}`;
}
