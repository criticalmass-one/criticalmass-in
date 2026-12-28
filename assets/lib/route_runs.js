// Teilt den Verlauf einer gespeicherten Route in Stuecke, die gleich aussehen:
// gerechnet oder noch offen. Offen ist ein Abschnitt, der Wegen folgen soll, aber
// nicht gerechnet ist — sein Stuetzpunkt traegt `pending`, oder er besteht nur aus
// zwei Punkten (so legt ihn der Editor an, wenn der Dienst nicht antwortet). Der
// Editor zeichnet solche Abschnitte gestrichelt; die Ansicht soll sie nicht als
// Weg ausgeben.
//
// Ohne Leaflet, damit die Tests (tests/js) das Modul laden koennen.

const MODE_ROUTED = 'routed';

/**
 * @param {number} count Punkte im Verlauf
 * @param {Array<{i: number, mode: string, pending?: boolean}>|null} waypoints wie gespeichert
 * @returns {Array<{from: number, to: number, open: boolean}>} Stuecke von Punkt `from` bis `to`
 *          (beide einschliesslich), lueckenlos von 0 bis `count - 1`; leer ohne Verlauf
 */
export function routeRuns(count, waypoints) {
    if (!Number.isInteger(count) || count < 2) {
        return [];
    }

    const whole = [{ from: 0, to: count - 1, open: false }];

    if (!Array.isArray(waypoints) || waypoints.length < 2) {
        return whole;
    }

    const runs = [];
    let previous = null;

    for (const mark of waypoints) {
        if (!mark || !Number.isInteger(mark.i) || mark.i < 0 || mark.i >= count || (null !== previous && mark.i <= previous)) {
            return whole;
        }

        if (null !== previous) {
            const open = MODE_ROUTED === mark.mode && (true === mark.pending || 1 === mark.i - previous);
            const last = runs[runs.length - 1];

            if (last && last.open === open) {
                last.to = mark.i;
            } else {
                runs.push({ from: previous, to: mark.i, open });
            }
        }

        previous = mark.i;
    }

    // Die Stuetzpunkte muessen den ganzen Verlauf abdecken, sonst gilt er als ein Stueck.
    return runs.length && 0 === runs[0].from && count - 1 === runs[runs.length - 1].to ? runs : whole;
}
