// Das Modell des Routeneditors: Stuetzpunkte, die Abschnitte dazwischen und der
// Verlauf der Aenderungen. Kennt weder Karte noch Dokument, damit es sich ohne
// Browser pruefen laesst — route_editor_controller.js zeichnet nur, was hier steht.
//
// Ein Stuetzpunkt ist [Breite, Laenge]. Ein Abschnitt verbindet zwei benachbarte
// Stuetzpunkte und haelt seine Punkte als [Breite, Laenge, Hoehe oder null]; der
// erste Punkt liegt auf dem einen, der letzte auf dem anderen Stuetzpunkt.
//
// Stuetzpunkte und Abschnitte werden nie veraendert, nur ersetzt. Eine
// Momentaufnahme fuer „Rueckgaengig“ ist deshalb nur ein Verweis auf zwei Listen
// und kostet auch bei 20.000 Punkten nichts.
//
// Zur Route gehoert das Profil, mit dem der Routing-Dienst ihre Abschnitte
// rechnet. Es ist Teil des Verlaufs: „Rueckgaengig“ nimmt auch einen
// Profilwechsel zurueck. Dasselbe gilt fuer die Streckenfuehrung (kuerzeste,
// angenehmste, wenig oder viele Hoehenmeter).

import polylineEncoded from 'polyline-encoded';

/**
 * Der Abschnitt folgt Wegen; `pending` heisst: fuer das Profil der Route noch nicht
 * gerechnet. Ein neuer Abschnitt liegt solange gerade, einer nach einem
 * Profilwechsel behaelt solange seinen alten Verlauf. Gespeichert wird das als
 * `pending: true` am Stuetzpunkt, an dem der Abschnitt ankommt — dem alten
 * Verlauf ist sonst nicht anzusehen, dass er noch zum vorigen Profil gehoert.
 */
export const MODE_ROUTED = 'routed';
/** Der Abschnitt ist eine gerade Linie. */
export const MODE_STRAIGHT = 'straight';
/** Der Abschnitt stammt aus einer Datei und bleibt, wie er ist. */
export const MODE_IMPORTED = 'imported';

const MODES = [MODE_ROUTED, MODE_STRAIGHT, MODE_IMPORTED];

/** Gilt, solange niemand ein Profil nennt — der Standard des Servers (RoutingProfile::DEFAULT). */
export const DEFAULT_PROFILE = 'trekking';

// Die Streckenfuehrung; die Werte sind die des Servers (RoutingPreference).
/** Gilt, solange niemand eine Streckenfuehrung nennt (RoutingPreference::DEFAULT). */
export const DEFAULT_PREFERENCE = 'balanced';
/** Der Dienst rechnet mit einem eigenen Profil; das Radprofil wirkt dabei nicht. */
export const PREFERENCE_SHORTEST = 'shortest';
/** Der Server rechnet je Abschnitt mehrere Alternativen und nimmt nur einen Abschnitt je Aufruf an. */
export const PREFERENCE_HILLY = 'hilly';

// Dieselben Grenzen prueft der Server (PlannedRoute::MAX_POINTS, RouteWaypointDeriver::MAX_WAYPOINTS).
export const MAX_WAYPOINTS = 250;
export const MAX_POINTS = 20000;

const HISTORY_STEPS = 50;
const EARTH_RADIUS = 6371000;

// Ueber alle Modelle hinweg eindeutig: Ein wiederhergestellter Entwurf bringt
// eigene Abschnitte mit, und die Antwort des Routing-Dienstes sucht ihren
// Abschnitt an der Nummer.
let nextSegmentId = 1;

// ---------- Rechnen ----------

/** Luftlinie in Metern zwischen zwei Punkten [Breite, Laenge, …]. */
export function meters(a, b) {
    const toRad = Math.PI / 180;
    const dLat = (b[0] - a[0]) * toRad;
    const dLng = (b[1] - a[1]) * toRad;
    const h = Math.sin(dLat / 2) ** 2 + Math.cos(a[0] * toRad) * Math.cos(b[0] * toRad) * Math.sin(dLng / 2) ** 2;

    return 2 * EARTH_RADIUS * Math.asin(Math.min(1, Math.sqrt(h)));
}

function lengthOf(points) {
    let sum = 0;

    for (let i = 1; i < points.length; i++) {
        sum += meters(points[i - 1], points[i]);
    }

    return sum;
}

function samePlace(a, b) {
    return Math.abs(a[0] - b[0]) < 1e-6 && Math.abs(a[1] - b[1]) < 1e-6;
}

// ---------- Kodierte Polylinie (Google, fuenf Nachkommastellen) ----------

// polyline-encoded rundet beim Kodieren die Abstaende von Punkt zu Punkt, nicht
// die Punkte. Bei ungerundeten Koordinaten (jeder Klick auf die Karte) laeuft
// der Verlauf damit Punkt fuer Punkt weiter weg — nachgemessen 160 m nach 20.000
// Punkten. Deshalb hier zuerst auf fuenf Stellen runden.
function encodePolyline(points) {
    return polylineEncoded.encode(points.map((point) => [Math.round(point[0] * 1e5) / 1e5, Math.round(point[1] * 1e5) / 1e5]));
}

// Bricht die Zeichenkette mitten in einem Punkt ab, liefert polyline-encoded
// dort eine halbe Koordinate; die faellt hier weg.
function decodePolyline(encoded) {
    return polylineEncoded.decode(encoded).filter(([lat, lng]) => Number.isFinite(lat) && Number.isFinite(lng));
}

/**
 * Bringt eine Laenge nach -180 bis 180. Die Karte laesst sich seitlich beliebig
 * weit schieben, und auf einer Kopie der Welt liefert Leaflet Laengen jenseits
 * davon — der Server nimmt eine solche Route nicht an.
 */
export function wrapLongitude(longitude) {
    if (longitude >= -180 && longitude <= 180) {
        return longitude;
    }

    return ((longitude + 180) % 360 + 360) % 360 - 180;
}

function placed(place) {
    return [place[0], wrapLongitude(place[1])];
}

function countPoints(waypoints, segments) {
    return waypoints.length ? 1 + segments.reduce((sum, segment) => sum + segment.points.length - 1, 0) : 0;
}

// ---------- Modell ----------

export class RouteModel {
    constructor() {
        this.waypoints = [];
        this.segments = [];
        this.profile = DEFAULT_PROFILE;
        this.preference = DEFAULT_PREFERENCE;
        this.undoStack = [];
        this.redoStack = [];
    }

    /**
     * Liest, was der Server liefert: die kodierte Polylinie, die Hoehen (ein Wert
     * je Punkt oder null), die Stuetzpunkte [{i, mode, pending}] mit ihrem Index in
     * der Polylinie, das Profil und die Streckenfuehrung. `mode` und `pending`
     * gehoeren zu dem Abschnitt, der am Stuetzpunkt ankommt. Ohne Streckenfuehrung
     * (aelterer Entwurf) gilt der Standard.
     *
     * Passen die Stuetzpunkte nicht zur Polylinie, bleibt der Verlauf als ein
     * einziger Abschnitt erhalten.
     */
    static fromSaved({ polyline, elevations, waypoints, profile, preference } = {}) {
        const model = new RouteModel();

        if ('string' === typeof profile && '' !== profile) {
            model.profile = profile;
        }

        if ('string' === typeof preference && '' !== preference) {
            model.preference = preference;
        }

        const coordinates = decodePolyline('string' === typeof polyline ? polyline : '');

        if (!coordinates.length) {
            return model;
        }

        const heights = Array.isArray(elevations) && elevations.length === coordinates.length ? elevations : null;
        const points = coordinates.map(([lat, lng], i) => [lat, lng, heights && Number.isFinite(heights[i]) ? heights[i] : null]);
        const last = points.length - 1;
        const marks = validMarks(waypoints, last)
            || (last > 0 ? [{ i: 0, mode: MODE_IMPORTED }, { i: last, mode: MODE_IMPORTED }] : [{ i: 0, mode: MODE_STRAIGHT }]);

        model.waypoints = marks.map(({ i }) => [points[i][0], points[i][1]]);
        model.segments = marks.slice(1).map(({ i, mode, pending }, k) => {
            const from = marks[k].i;

            // Noch nicht gerechnet ist ein Abschnitt, der Wegen folgen soll und nur aus Anfang
            // und Ende besteht — oder der es von sich sagt (alter Verlauf nach einem Profilwechsel).
            return makeSegment(mode, points.slice(from, i + 1), MODE_ROUTED === mode && (1 === i - from || true === pending));
        });

        return model;
    }

    /**
     * Der Stand, wie ihn das Formular abschickt. Die Abschnitte haengen aneinander;
     * der Punkt, an dem zwei sich treffen, steht nur einmal in der Polylinie.
     */
    toSaved() {
        const points = [];
        const marks = [];

        this.waypoints.forEach((waypoint, k) => {
            if (0 === k) {
                points.push(this.segments.length ? this.segments[0].points[0] : [waypoint[0], waypoint[1], null]);
                marks.push({ lat: waypoint[0], lon: waypoint[1], i: 0, mode: this.segments.length ? this.segments[0].mode : MODE_STRAIGHT });

                return;
            }

            const segment = this.segments[k - 1];
            const joint = points[points.length - 1];

            // Kennt nur einer der beiden Abschnitte die Hoehe am gemeinsamen Punkt, gilt die.
            if (null === joint[2] && null !== segment.points[0][2]) {
                points[points.length - 1] = [joint[0], joint[1], segment.points[0][2]];
            }

            for (let j = 1; j < segment.points.length; j++) {
                points.push(segment.points[j]);
            }

            const mark = { lat: waypoint[0], lon: waypoint[1], i: points.length - 1, mode: segment.mode };

            // Sonst gaelte ein Abschnitt, der nach einem Profilwechsel noch seinen alten Verlauf
            // hat, nach dem Neuladen oder Speichern als gerechnet und wuerde nie mehr gefragt.
            if (segment.pending) {
                mark.pending = true;
            }

            marks.push(mark);
        });

        const heights = points.map((point) => (null === point[2] ? null : Math.round(point[2] * 10) / 10));

        return {
            polyline: encodePolyline(points),
            elevations: heights.some((height) => null !== height) ? heights : null,
            waypoints: marks,
            profile: this.profile,
            preference: this.preference,
        };
    }

    // ---------- Lesen ----------

    /** Laenge der Route in Metern. */
    distance() {
        return this.segments.reduce((sum, segment) => sum + segment.meters, 0);
    }

    /** So viele Punkte haette die gespeicherte Polylinie. */
    pointCount() {
        return countPoints(this.waypoints, this.segments);
    }

    /** Ob die Route noch einen Stuetzpunkt am Ende annimmt. */
    canAppend() {
        return this.waypoints.length < MAX_WAYPOINTS && this.pointCount() < MAX_POINTS;
    }

    /** Abschnitte, die Wegen folgen sollen und noch nicht gerechnet sind. */
    pending() {
        const open = [];

        this.segments.forEach((segment, k) => {
            if (segment.pending) {
                open.push({ id: segment.id, from: this.waypoints[k], to: this.waypoints[k + 1] });
            }
        });

        return open;
    }

    isClosed() {
        return this.waypoints.length > 1 && samePlace(this.waypoints[0], this.waypoints[this.waypoints.length - 1]);
    }

    canUndo() {
        return this.undoStack.length > 0;
    }

    canRedo() {
        return this.redoStack.length > 0;
    }

    // ---------- Aendern ----------
    // Jede Aenderung gibt true zurueck, wenn sich etwas getan hat, und ist dann
    // ein Schritt im Verlauf.

    /** Haengt einen Stuetzpunkt an; `mode` gilt fuer den Abschnitt dorthin. */
    append(place, mode) {
        if (!this.canAppend()) {
            return false;
        }

        const waypoint = placed(place);

        this.record();

        if (this.waypoints.length) {
            this.segments = [...this.segments, straight(this.waypoints[this.waypoints.length - 1], waypoint, mode)];
        }

        this.waypoints = [...this.waypoints, waypoint];

        return true;
    }

    /**
     * Versetzt einen Stuetzpunkt. Die beiden Abschnitte daneben werden neu
     * gebildet: Was Wegen folgt, folgt weiter Wegen. Gerade und importierte
     * Abschnitte entstehen in `mode` — der Art, in der der Editor neue Abschnitte
     * anlegt. Mit Routing-Dienst wird so aus einer angefassten Geraden ein
     * Abschnitt auf Wegen, ohne ihn bleibt sie gerade.
     */
    move(index, place, mode) {
        const waypoint = placed(place);

        if (!this.waypoints[index] || samePlace(this.waypoints[index], waypoint)) {
            return false;
        }

        this.record();

        const waypoints = this.waypoints.slice();
        const segments = this.segments.slice();
        waypoints[index] = waypoint;

        for (const k of [index - 1, index]) {
            if (k >= 0 && k < segments.length) {
                segments[k] = straight(waypoints[k], waypoints[k + 1], MODE_ROUTED === segments[k].mode ? MODE_ROUTED : mode);
            }
        }

        this.waypoints = waypoints;
        this.segments = segments;

        return true;
    }

    /**
     * Setzt einen Stuetzpunkt auf den Abschnitt, dort, wo die Linie `place` am
     * naechsten kommt. Der Verlauf bleibt, er ist danach nur geteilt.
     */
    insert(segmentIndex, place) {
        const segment = this.segments[segmentIndex];

        if (!segment || this.waypoints.length >= MAX_WAYPOINTS) {
            return false;
        }

        const cut = closestOnLine(segment.points, placed(place));
        const end = segment.points.length - 1;

        // Auf einem der beiden Enden liegt schon ein Stuetzpunkt.
        if (!cut || samePlace(cut.point, segment.points[0]) || samePlace(cut.point, segment.points[end])) {
            return false;
        }

        const before = segment.points.slice(0, cut.index + 1);
        const after = segment.points.slice(cut.index + 1);

        if (!samePlace(before[before.length - 1], cut.point)) {
            before.push(cut.point);
        }

        if (samePlace(after[0], cut.point)) {
            after[0] = cut.point;
        } else {
            after.unshift(cut.point);
        }

        // Ein Stuetzpunkt auf einem vorhandenen Punkt des Verlaufs kostet keinen Punkt.
        const grown = before.length + after.length - 1 - segment.points.length;

        if (grown > 0 && this.pointCount() + grown > MAX_POINTS) {
            return false;
        }

        this.record();

        const segments = this.segments.slice();
        const waypoints = this.waypoints.slice();
        segments.splice(segmentIndex, 1, makeSegment(segment.mode, before, segment.pending), makeSegment(segment.mode, after, segment.pending));
        waypoints.splice(segmentIndex + 1, 0, [cut.point[0], cut.point[1]]);

        this.segments = segments;
        this.waypoints = waypoints;

        return true;
    }

    /**
     * Entfernt einen Stuetzpunkt. Aus den zwei Abschnitten daneben wird einer:
     * Folgen beide Wegen, tut er es auch; sonst entsteht er in `mode`.
     */
    remove(index, mode) {
        if (!this.waypoints[index]) {
            return false;
        }

        this.record();

        const waypoints = this.waypoints.slice();
        const segments = this.segments.slice();
        const last = waypoints.length - 1;

        if (0 === index) {
            segments.shift();
        } else if (index === last) {
            segments.pop();
        } else {
            const [before, after] = [segments[index - 1], segments[index]];
            const merged = before.mode === after.mode && MODE_ROUTED === before.mode ? MODE_ROUTED : mode;

            segments.splice(index - 1, 2, straight(waypoints[index - 1], waypoints[index + 1], merged));
        }

        waypoints.splice(index, 1);

        this.waypoints = waypoints;
        this.segments = segments;

        return true;
    }

    /**
     * Wechselt das Profil. Alle Abschnitte, die Wegen folgen, gelten danach als
     * nicht gerechnet und werden neu geholt — sie behalten aber ihren Verlauf, bis
     * der neue da ist. Bleibt der Dienst aus, liegt die Route so weiter auf Wegen
     * statt auf Luftlinien.
     */
    setProfile(profile) {
        if ('string' !== typeof profile || '' === profile || profile === this.profile) {
            return false;
        }

        this.record();
        this.profile = profile;
        // Neue Nummern: Eine Antwort, die noch fuer das alte Profil unterwegs ist, passt nicht mehr.
        this.segments = this.segments.map((segment) => (MODE_ROUTED === segment.mode ? makeSegment(MODE_ROUTED, segment.points, true) : segment));

        return true;
    }

    /**
     * Wechselt die Streckenfuehrung — wie ein Profilwechsel: ein Schritt im
     * Verlauf, und alle Abschnitte, die Wegen folgen, werden neu geholt und
     * behalten bis dahin ihren Verlauf.
     */
    setPreference(preference) {
        if ('string' !== typeof preference || '' === preference || preference === this.preference) {
            return false;
        }

        this.record();
        this.preference = preference;
        // Neue Nummern: Eine Antwort, die noch fuer die alte Streckenfuehrung unterwegs ist, passt nicht mehr.
        this.segments = this.segments.map((segment) => (MODE_ROUTED === segment.mode ? makeSegment(MODE_ROUTED, segment.points, true) : segment));

        return true;
    }

    /**
     * Dreht die Richtung um. Der Verlauf bleibt Punkt fuer Punkt derselbe; neu
     * gerechnet wird nichts.
     */
    reverse() {
        if (this.waypoints.length < 2) {
            return false;
        }

        this.record();

        this.waypoints = this.waypoints.slice().reverse();
        // Neue Nummern: Eine Antwort des Routing-Dienstes fuer die alte Richtung passt nicht mehr.
        this.segments = this.segments.slice().reverse().map((segment) => makeSegment(segment.mode, segment.points.slice().reverse(), segment.pending));

        return true;
    }

    /** Fuehrt die Route zum ersten Stuetzpunkt zurueck. */
    backToStart(mode) {
        if (this.waypoints.length < 2 || this.isClosed()) {
            return false;
        }

        return this.append(this.waypoints[0], mode);
    }

    clear() {
        if (!this.waypoints.length) {
            return false;
        }

        this.record();
        this.waypoints = [];
        this.segments = [];

        return true;
    }

    /** Uebernimmt den Stand eines anderen Modells als einen Schritt (wiederhergestellter Entwurf). */
    adopt(other) {
        this.record();
        this.waypoints = other.waypoints;
        this.segments = other.segments;
        this.profile = other.profile;
        this.preference = other.preference;

        return true;
    }

    // ---------- Verlauf ----------

    undo() {
        if (!this.undoStack.length) {
            return false;
        }

        this.redoStack.push(this.snapshot());
        this.restore(this.undoStack.pop());

        return true;
    }

    redo() {
        if (!this.redoStack.length) {
            return false;
        }

        this.undoStack.push(this.snapshot());
        this.restore(this.redoStack.pop());

        return true;
    }

    record() {
        this.undoStack.push(this.snapshot());
        this.redoStack = [];

        if (this.undoStack.length > HISTORY_STEPS) {
            this.undoStack.shift();
        }
    }

    snapshot() {
        return { waypoints: this.waypoints, segments: this.segments, profile: this.profile, preference: this.preference };
    }

    restore({ waypoints, segments, profile, preference }) {
        this.waypoints = waypoints;
        this.segments = segments;
        this.profile = profile;
        this.preference = preference;
    }

    // ---------- Routing ----------

    /**
     * Traegt den gerechneten Verlauf eines Abschnitts ein. Kein eigener Schritt
     * im Verlauf: Er vollendet die Aenderung, die den Abschnitt angelegt hat —
     * auch in den Momentaufnahmen, damit „Rueckgaengig“ nichts neu rechnen muss.
     *
     * Gibt es den Abschnitt nicht mehr (versetzt, geloescht, umgedreht), verfaellt
     * die Antwort. Sie verfaellt auch, wenn die Route mit ihr mehr Punkte haette, als
     * der Server annimmt: Der Abschnitt bleibt dann offen und gerade.
     *
     * @param {number} id
     * @param {Array<Array<number>>} points [Breite, Laenge, Hoehe oder null]
     */
    resolve(id, points) {
        if (!Array.isArray(points) || points.length < 2) {
            return false;
        }

        let found = false;

        const patch = (state) => {
            const k = state.segments.findIndex((segment) => segment.id === id && segment.pending);

            if (-1 === k) {
                return state;
            }

            const course = anchored(points, state.waypoints[k], state.waypoints[k + 1]);

            if (countPoints(state.waypoints, state.segments) - state.segments[k].points.length + course.length > MAX_POINTS) {
                return state;
            }

            found = true;

            const segments = state.segments.slice();
            segments[k] = Object.freeze({ id, mode: MODE_ROUTED, pending: false, ...measured(course) });

            return { ...state, segments };
        };

        this.restore(patch(this.snapshot()));
        this.undoStack = this.undoStack.map(patch);
        this.redoStack = this.redoStack.map(patch);

        return found;
    }
}

// ---------- Helfer ----------

function makeSegment(mode, points, pending = false) {
    return Object.freeze({ id: nextSegmentId++, mode, pending: MODE_ROUTED === mode && pending, ...measured(points) });
}

function measured(points) {
    return { points, meters: lengthOf(points) };
}

function straight(from, to, mode) {
    return makeSegment(mode, [[from[0], from[1], null], [to[0], to[1], null]], true);
}

// Der Routing-Dienst beginnt auf dem naechsten Weg, nicht am Stuetzpunkt. Damit
// die Abschnitte aneinanderhaengen, fuehrt der Verlauf vom Stuetzpunkt dorthin.
function anchored(points, from, to) {
    const result = points.map((point) => [point[0], point[1], Number.isFinite(point[2]) ? point[2] : null]);

    if (samePlace(result[0], from)) {
        result[0] = [from[0], from[1], result[0][2]];
    } else {
        result.unshift([from[0], from[1], null]);
    }

    if (samePlace(result[result.length - 1], to)) {
        result[result.length - 1] = [to[0], to[1], result[result.length - 1][2]];
    } else {
        result.push([to[0], to[1], null]);
    }

    return result;
}

function validMarks(waypoints, last) {
    if (!Array.isArray(waypoints) || waypoints.length < 2 || waypoints.length > MAX_WAYPOINTS) {
        return null;
    }

    let previous = -1;

    for (const mark of waypoints) {
        if (!mark || !Number.isInteger(mark.i) || mark.i <= previous || mark.i > last || !MODES.includes(mark.mode)) {
            return null;
        }

        previous = mark.i;
    }

    return 0 === waypoints[0].i && previous === last ? waypoints.map(({ i, mode, pending }) => ({ i, mode, pending: true === pending })) : null;
}

/**
 * Der Punkt auf einem Linienzug, der `place` am naechsten liegt: `index` ist der
 * Punkt davor. Gerechnet wird flach um die Breite von `place`; fuer „welches
 * Stueck der Linie wurde getroffen“ genuegt das.
 */
function closestOnLine(points, place) {
    if (points.length < 2) {
        return null;
    }

    const shrink = Math.cos(place[0] * Math.PI / 180);
    const px = place[1] * shrink;
    const py = place[0];
    let best = null;

    for (let i = 0; i < points.length - 1; i++) {
        const a = points[i];
        const b = points[i + 1];
        const ax = a[1] * shrink;
        const bx = b[1] * shrink;
        const dx = bx - ax;
        const dy = b[0] - a[0];
        const length = dx * dx + dy * dy;
        const t = length > 0 ? Math.max(0, Math.min(1, ((px - ax) * dx + (py - a[0]) * dy) / length)) : 0;
        const distance = (ax + t * dx - px) ** 2 + (a[0] + t * dy - py) ** 2;

        if (!best || distance < best.distance) {
            best = { distance, index: i, t, a, b };
        }
    }

    const { index, t, a, b } = best;

    return {
        index,
        point: [
            a[0] + t * (b[0] - a[0]),
            a[1] + t * (b[1] - a[1]),
            null !== a[2] && null !== b[2] ? a[2] + t * (b[2] - a[2]) : null,
        ],
    };
}
