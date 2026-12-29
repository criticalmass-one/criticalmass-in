import { meters } from './route_model.js';

// Das Hoehenprofil einer Route: Anstieg, Abstieg, die Kurve ueber die Strecke und der Ort
// zu einer Stelle der Kurve. Kennt weder Karte noch Dokument und laesst sich
// deshalb ohne Browser pruefen.

/** Hoehenaenderungen darunter sind Rauschen — dieselbe Schwelle wie TrackAnalysis\ElevationGain. */
export const ASCENT_THRESHOLD_METERS = 3;

/** Wie RouteGeometry::MAX_ELEVATION_GAP_METERS: Wer die eine aendert, aendert die andere. */
export const MAX_HEIGHT_GAP_METERS = 500;

/**
 * Summe der Anstiege in Metern, gerechnet wie auf dem Server; null, wenn keine
 * Hoehe bekannt ist. Der Server rechnet beim Speichern selbst — das hier ist
 * nur die Anzeige waehrend des Zeichnens.
 *
 * @param {Array<number|null>} heights
 * @returns {number|null}
 */
export function ascent(heights) {
    return climb(heights).ascent;
}

/**
 * Summe der Abstiege in Metern, das Spiegelbild von ascent(): dieselbe Schwelle,
 * derselbe Bezugswert. Den Abstieg gibt es nur hier, der Server speichert ihn nicht.
 *
 * @param {Array<number|null>} heights
 * @returns {number|null}
 */
export function descent(heights) {
    return climb(heights).descent;
}

/**
 * Anstieg und Abstieg in einem Durchgang; beide null, wenn keine Hoehe bekannt ist.
 *
 * @param {Array<number|null>} heights
 * @returns {{ascent: number|null, descent: number|null}}
 */
export function climb(heights) {
    let reference = null;
    let gain = 0;
    let loss = 0;

    for (const height of heights) {
        if (null === height || !Number.isFinite(height)) {
            continue;
        }

        if (null === reference) {
            reference = height;

            continue;
        }

        const difference = height - reference;

        if (difference >= ASCENT_THRESHOLD_METERS) {
            gain += difference;
            reference = height;
        } else if (difference <= -ASCENT_THRESHOLD_METERS) {
            loss -= difference;
            reference = height;
        }
    }

    return null === reference ? { ascent: null, descent: null } : { ascent: gain, descent: loss };
}

/**
 * Anstieg, Abstieg und Kurve fuer den Stand des Editors.
 *
 * `series` ist null, solange weniger als zwei Punkte eine Hoehe haben (nur gerade
 * gezeichnete Abschnitte). Sonst: Kilometer, Hoehe und Ort je Stelle der Kurve,
 * hoechstens `maxSamples` Stellen. Kurze Luecken (ein Stuetzpunkt neben dem
 * gerechneten Verlauf) sind in der Kurve gefuellt, siehe fillHeightGaps(); laengere
 * Strecken ohne Hoehe bleiben als Luecke stehen. Anstieg und Abstieg rechnen mit
 * den rohen Hoehen, wie der Server beim Speichern.
 *
 * Das ist eine Stichprobe (jeder n-te Punkt, dazu der letzte), kein Mittelwert:
 * Jede Stelle der Kurve ist ein echter Punkt der Route, und die Karte kann ihn
 * zeigen. Die Ansicht der gespeicherten Route mittelt dagegen je Stueck der
 * Strecke (RouteGeometry::profileSeries(), TrackAnalysis\DistanceSeries, bis zu
 * 400 Stuecke). Dieselbe Route sieht deshalb im Editor etwas kantiger aus als
 * in der Ansicht; Anstieg und Laenge sind dieselben.
 *
 * @param {{segments: Array<{points: Array<number[]>}>}} model
 * @param {number} [maxSamples]
 * @returns {{ascent: number|null, descent: number|null, series: {distance: number[], elevation: Array<number|null>, places: Array<number[]>}|null}}
 */
export function routeProfile(model, maxSamples = 300) {
    const points = [];

    model.segments.forEach((segment, k) => {
        if (0 === k) {
            points.push(segment.points[0]);
        } else if (null === points[points.length - 1][2] && null !== segment.points[0][2]) {
            // Kennt nur einer der beiden Abschnitte die Hoehe am gemeinsamen Punkt, gilt die.
            points[points.length - 1] = segment.points[0];
        }

        for (let j = 1; j < segment.points.length; j++) {
            points.push(segment.points[j]);
        }
    });

    const heights = points.map((point) => (Number.isFinite(point[2]) ? point[2] : null));
    const known = heights.reduce((count, height) => count + (null === height ? 0 : 1), 0);

    if (known < 2) {
        return { ...climb(heights), series: null };
    }

    const kilometers = cumulativeKilometers(points);
    const shown = fillHeightGaps(heights, kilometers);
    const last = points.length - 1;
    const step = Math.max(1, Math.ceil(points.length / Math.max(2, maxSamples)));
    const series = { distance: [], elevation: [], places: [] };

    for (let i = 0; i <= last; i += step) {
        push(series, points[i], kilometers[i], shown[i]);
    }

    if (last % step) {
        push(series, points[last], kilometers[last], shown[last]);
    }

    return { ...climb(heights), series: kilometers[last] > 0 ? series : null };
}

function push(series, point, kilometers, height) {
    series.distance.push(Math.round(kilometers * 1000) / 1000);
    series.elevation.push(null === height ? null : Math.round(height * 10) / 10);
    series.places.push([point[0], point[1]]);
}

/**
 * Fuellt kurze Luecken in den Hoehen fuer die Anzeige, wie RouteGeometry::fillElevationGaps():
 * Eine Folge ohne Hoehe wird nur als Ganzes gefuellt — zwischen zwei bekannten Hoehen linear
 * nach Wegstrecke, wenn der Weg von der einen zur anderen hoechstens `maxGapMeters` lang ist;
 * am Anfang und Ende mit dem Wert des Nachbarn, wenn der Weg vom Rand bis zu ihm so kurz ist.
 * Nie fuer Anstieg und Abstieg, nie fuer das, was gespeichert wird.
 *
 * @param {Array<number|null>} heights
 * @param {number[]} kilometers aus cumulativeKilometers()
 * @param {number} [maxGapMeters]
 * @returns {Array<number|null>} neue Liste; `heights` bleibt
 */
export function fillHeightGaps(heights, kilometers, maxGapMeters = MAX_HEIGHT_GAP_METERS) {
    const filled = heights.slice();
    const count = heights.length;
    let index = 0;

    while (index < count) {
        if (null !== heights[index]) {
            index++;

            continue;
        }

        const first = index;

        while (index < count && null === heights[index]) {
            index++;
        }

        const before = first > 0 ? first - 1 : null;
        const after = index < count ? index : null;

        if (null === before && null === after) {
            break;
        }

        const span = (kilometers[null === after ? count - 1 : after] - kilometers[null === before ? 0 : before]) * 1000;

        if (span > maxGapMeters) {
            continue;
        }

        for (let i = first; i < index; i++) {
            let height;

            if (null === before) {
                height = heights[after];
            } else if (null === after || span <= 0) {
                height = heights[before];
            } else {
                height = heights[before] + (heights[after] - heights[before]) * ((kilometers[i] - kilometers[before]) * 1000) / span;
            }

            filled[i] = Math.round(height * 10) / 10;
        }
    }

    return filled;
}

/**
 * Die Strecke bis zu jedem Punkt, in Kilometern.
 *
 * @param {Array<number[]>} points [Breite, Laenge, …]
 * @returns {number[]}
 */
export function cumulativeKilometers(points) {
    const kilometers = points.length ? [0] : [];

    for (let i = 1; i < points.length; i++) {
        kilometers.push(kilometers[i - 1] + meters(points[i - 1], points[i]) / 1000);
    }

    return kilometers;
}

/**
 * Der Ort nach `at` Kilometern auf dem Verlauf, zwischen zwei Punkten gemittelt;
 * null ohne Verlauf.
 *
 * @param {Array<number[]>} points [Breite, Laenge, …]
 * @param {number[]} kilometers aus cumulativeKilometers()
 * @param {number} at
 * @returns {number[]|null} [Breite, Laenge]
 */
export function placeAt(points, kilometers, at) {
    if (!points.length || !Number.isFinite(at)) {
        return null;
    }

    const last = points.length - 1;

    if (at <= 0) {
        return [points[0][0], points[0][1]];
    }

    if (at >= kilometers[last]) {
        return [points[last][0], points[last][1]];
    }

    let low = 0;
    let high = last;

    // Der letzte Punkt, der nicht hinter der Stelle liegt.
    while (high - low > 1) {
        const middle = (low + high) >> 1;

        if (kilometers[middle] <= at) {
            low = middle;
        } else {
            high = middle;
        }
    }

    const span = kilometers[high] - kilometers[low];
    const t = span > 0 ? (at - kilometers[low]) / span : 0;

    return [
        points[low][0] + t * (points[high][0] - points[low][0]),
        points[low][1] + t * (points[high][1] - points[low][1]),
    ];
}
