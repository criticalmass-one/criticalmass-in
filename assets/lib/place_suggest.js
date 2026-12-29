// Ortsvorschlaege beim Tippen: alles, was sich ohne Seite pruefen laesst. Der
// Controller (controllers/place_suggest_controller.js) haengt es an ein Feld.
//
// Die Vorschlaege kommen vom eigenen Server; der fragt Photon. Nominatim
// erlaubt kein Autovervollstaendigen (siehe map_sources.js) und bleibt die
// Suche auf Enter und Knopf.

export const MIN_QUERY_LENGTH = 3;
export const MAX_QUERY_LENGTH = 100;
export const MAX_PLACES = 5;
export const DEBOUNCE_MS = 250;

// Nach so vielen Ausfaellen in Folge ruht das Fragen fuer diese Zeit.
export const MAX_FAILURES = 3;
export const OUTAGE_PAUSE_MS = 60_000;

const MAX_TEXT_LENGTH = 200;

// Breitere Ausdehnungen (in Laengengraden) sind Flaechen ueber die Datumsgrenze,
// die der Dienst als ganze Erdbreite meldet. Die Karte kann sie so nicht zeigen.
const MAX_BOUNDS_WIDTH = 180;

// Der Suchtext, wie er gefragt wird; null, solange er zu kurz oder zu lang ist.
export function normalizeQuery(value) {
    if ('string' !== typeof value) {
        return null;
    }

    const text = value.replace(/\s+/g, ' ').trim();
    const length = Array.from(text).length;

    return length >= MIN_QUERY_LENGTH && length <= MAX_QUERY_LENGTH ? text : null;
}

function isPlace(lat, lon) {
    return Number.isFinite(lat) && Number.isFinite(lon)
        && Math.abs(lat) <= 90 && Math.abs(lon) <= 180
        && !(Math.abs(lat) < 1e-6 && Math.abs(lon) < 1e-6);
}

// Der Koerper der Anfrage. Die Kartenmitte geht nur auf zwei Nachkommastellen
// mit (rund ein Kilometer); ohne brauchbare Mitte faellt sie weg.
export function buildRequest(query, center) {
    const body = { q: query };
    const lat = Number(center?.lat);
    const lon = Number(center?.lon);

    if (null != center?.lat && null != center?.lon && isPlace(lat, lon)) {
        body.lat = Math.round(lat * 100) / 100;
        body.lon = Math.round(lon * 100) / 100;
    }

    return body;
}

function text(value) {
    return 'string' === typeof value ? value.slice(0, MAX_TEXT_LENGTH) : null;
}

// Liest die Antwort des Servers. Was nicht passt, faellt weg; mehr als
// MAX_PLACES werden es nie.
export function parsePlaces(payload) {
    const rows = Array.isArray(payload?.places) ? payload.places : [];
    const places = [];

    for (const row of rows) {
        const label = text(row?.label);
        const lat = row?.lat;
        const lon = row?.lon;

        if (!label || 'number' !== typeof lat || 'number' !== typeof lon || !isPlace(lat, lon)) {
            continue;
        }

        const place = { label, detail: text(row.detail) || '', lat, lon };
        const bounds = row.bounds;

        // [Sued, Nord, West, Ost]
        if (Array.isArray(bounds) && 4 === bounds.length && bounds.every(Number.isFinite)
            && bounds[0] <= bounds[1] && bounds[2] <= bounds[3]
            && bounds[3] - bounds[2] <= MAX_BOUNDS_WIDTH
            && Math.abs(bounds[0]) <= 90 && Math.abs(bounds[1]) <= 90
            && Math.abs(bounds[2]) <= 180 && Math.abs(bounds[3]) <= 180) {
            place.bounds = bounds.slice();
        }

        places.push(place);

        if (places.length >= MAX_PLACES) {
            break;
        }
    }

    return places;
}

// Das `detail` des Ereignisses „geocoding-result“, wie es die Karten von
// Nominatim kennen: lat und lon als Text, boundingbox als [Sued, Nord, West, Ost].
// Ohne Ausdehnung fehlt boundingbox; die Karte waehlt dann selbst einen Zoom.
export function toGeocodingResult(place) {
    const detail = {
        lat: String(place.lat),
        lon: String(place.lon),
        display_name: place.detail ? `${place.label}, ${place.detail}` : place.label,
    };

    if (place.bounds) {
        detail.boundingbox = place.bounds.map(String);
    }

    return detail;
}

// Der naechste markierte Eintrag bei Pfeil runter (+1) oder hoch (-1). -1 heisst:
// keiner markiert, die Eingabe gilt. Von dort geht es rundherum.
export function moveActive(current, count, step) {
    if (count <= 0) {
        return -1;
    }

    const next = current + step;

    if (next >= count) {
        return -1;
    }

    if (next < -1) {
        return count - 1;
    }

    return next;
}

// Es zaehlt nur die juengste Anfrage: Eine neue bricht die laufende ab, und eine
// Antwort, die trotzdem noch eintrifft, gilt nicht mehr.
export class LatestRequest {
    constructor() {
        this.serial = 0;
        this.controller = null;
    }

    begin() {
        this.cancel();
        this.controller = new AbortController();

        return { serial: this.serial, signal: this.controller.signal };
    }

    isCurrent(ticket) {
        return ticket.serial === this.serial;
    }

    cancel() {
        ++this.serial;

        if (this.controller) {
            this.controller.abort();
            this.controller = null;
        }
    }
}

// Ob Enter den markierten Eintrag uebernimmt. Nur, wenn er mit den Pfeiltasten
// markiert wurde: Ein Eintrag, den bloss die Maus gestreift hat, ist keine Wahl —
// Enter sucht dann den getippten Text.
export function enterPicks(open, active, byKeys) {
    return Boolean(open) && active >= 0 && true === byKeys;
}

// Wann nicht gefragt wird: nach 429 bis zum genannten Zeitpunkt, nach mehreren
// Ausfaellen in Folge eine Weile nicht (die Seite soll nicht bei jedem
// Tastendruck anklopfen). Danach gibt es einen Versuch; scheitert auch der,
// ruht das Fragen gleich wieder. So kommt ein Editor, der lange offen bleibt,
// nach einem kurzen Ausfall des Dienstes von selbst zurueck.
export class SuggestGate {
    constructor(maxFailures = MAX_FAILURES, outagePauseMs = OUTAGE_PAUSE_MS) {
        this.maxFailures = maxFailures;
        this.outagePauseMs = outagePauseMs;
        this.failures = 0;
        this.pausedUntil = 0;
    }

    allows(now) {
        return now >= this.pausedUntil;
    }

    succeeded() {
        this.failures = 0;
    }

    // status 0 steht fuer einen Netzfehler. Ein Abbruch durch die naechste
    // Eingabe ist kein Ausfall und gehoert nicht hierher.
    failed(status, retryAfterSeconds, now) {
        if (429 === status) {
            const seconds = Number.isFinite(retryAfterSeconds) && retryAfterSeconds > 0 ? Math.min(retryAfterSeconds, 300) : 5;
            this.pausedUntil = Math.max(this.pausedUntil, now + seconds * 1000);

            return;
        }

        // 400 heisst nur: Diese Eingabe taugt nicht.
        if (400 === status) {
            return;
        }

        if (++this.failures >= this.maxFailures) {
            // Der naechste Ausfall nach der Pause zaehlt als der letzte von mehreren.
            this.failures = this.maxFailures - 1;
            this.pausedUntil = Math.max(this.pausedUntil, now + this.outagePauseMs);
        }
    }
}
