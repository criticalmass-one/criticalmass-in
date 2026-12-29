import { OUT_OF_TIME, UNANSWERED } from './route_segment_queue.js';

// Der Aufruf des Abschnitts-Endpunkts (PlannedRouteSegmentController) fuer die
// Warteschlange in route_segment_queue.js. Ohne Dokument: `fetch` und das Lesen
// der Polylinie gibt der Aufrufer mit, damit sich der Weg des Abbruchsignals
// ohne Browser pruefen laesst.

/**
 * @param {object} options
 * @param {typeof fetch} options.fetch
 * @param {string} options.url
 * @param {string} options.csrf
 * @param {(polyline: string) => Array<number[]>} options.decode
 * @returns {(batch: object, signal?: AbortSignal) => Promise<{status: number, retryAfter?: number, segments?: Array<Array<number[]>|null|false|'out-of-time'>}>}
 */
export function segmentRequester({ fetch, url, csrf, decode }) {
    // Das Signal der Warteschlange muss bis zu fetch reichen: Sonst liefe ein Aufruf nach
    // Frist oder stop() weiter, und der naechste kaeme beim Server neben ihm an.
    return async (batch, signal) => {
        const response = await fetch(url, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrf,
            },
            credentials: 'same-origin',
            body: JSON.stringify(batch),
            signal,
        });

        // Ohne Anmeldung leitet der Server auf die Anmeldeseite um; fetch folgt und bekaeme deren HTML.
        if (response.redirected) {
            return { status: 401 };
        }

        if (200 !== response.status) {
            return { status: response.status, retryAfter: parseInt(response.headers.get('Retry-After') || '', 10) };
        }

        const data = await response.json();

        return {
            status: 200,
            segments: (Array.isArray(data.segments) ? data.segments : []).map((segment) => {
                // Der Dienst ist nur fuer diesen Abschnitt ausgefallen — oder hat die Rechnung
                // nach seiner eigenen Frist abgebrochen.
                if (segment && true === segment.failed) {
                    return true === segment.timeout ? OUT_OF_TIME : UNANSWERED;
                }

                if (!segment || 'string' !== typeof segment.polyline) {
                    return null;
                }

                const coordinates = decode(segment.polyline);
                const heights = Array.isArray(segment.elevations) && segment.elevations.length === coordinates.length ? segment.elevations : null;

                return coordinates.map(([lat, lng], i) => [lat, lng, heights && Number.isFinite(heights[i]) ? heights[i] : null]);
            }),
        };
    };
}
