import { DEFAULT_PREFERENCE, DEFAULT_PROFILE, PREFERENCE_SHORTEST, meters } from './route_model.js';

// Holt fuer den Routeneditor die Abschnitte nach, die Wegen folgen sollen und
// noch nicht gerechnet sind. Kennt weder Karte noch Netz: Wie gefragt wird,
// gibt der Aufrufer als `request` mit. So laesst sich der Ablauf ohne Browser
// pruefen.
//
// Regeln:
// - Es laeuft immer nur ein Aufruf; er nimmt bis zu `batchSize` Abschnitte mit.
//   Wie viele das sind, kann von der Streckenfuehrung abhaengen: Bei „Viele
//   Hoehenmeter“ nimmt der Server nur einen Abschnitt je Aufruf an.
// - Jeder Aufruf hat eine Frist (`timeout`), knapp ueber der des Servers. Laeuft
//   sie ab, wird er abgebrochen und gilt als gescheitert: „haengt“ gibt es nicht.
// - 429 heisst warten und nachholen, nicht begradigen: Das Kontingent ist leer,
//   oder fuer das Konto rechnet noch ein anderer Aufruf (zweites Fenster, Neuladen).
//   Solange gewartet wird, gilt die Warteschlange als beschaeftigt.
// - Scheitert ein Aufruf (Netz, 503, 5xx), folgen hoechstens RETRY_DELAYS.length
//   Versuche mit Abstand. Danach — nach einer abgelaufenen Frist oder einer
//   Absage (400 und andere 4xx) sofort — steht die Warteschlange auf PHASE_FAILED
//   und fragt von selbst nicht weiter. Jede Aenderung an der Route (kick()) und
//   retry() loesen dann genau einen neuen Versuch aus, bis wieder einer gelingt.
// - 401/403 heisst: Sitzung oder Token sind abgelaufen (PHASE_EXPIRED). Auf dieser
//   Seite wird nicht mehr gefragt; es hilft nur neu laden.
// - Faellt der Dienst nur fuer einzelne Abschnitte eines Aufrufs aus (Antwort 200
//   mit UNANSWERED an ihrer Stelle), gilt fuer sie dasselbe wie fuer einen
//   gescheiterten Aufruf; die uebrigen sind gerechnet.
// - Ein Abschnitt, fuer den der Dienst keinen Weg findet (Antwort 200 mit null),
//   bleibt offen und wird erst mit retry() wieder versucht. Gemerkt wird das je
//   Strecke, Profil und Streckenfuehrung, nicht je Abschnitt: Nach einem
//   Profilwechsel wird neu gefragt, nach „Rueckgaengig“ nicht.
// - Bricht der Dienst die Rechnung eines Abschnitts nach seiner eigenen Frist ab
//   (Antwort 200 mit OUT_OF_TIME), wird der Abschnitt geparkt: gemerkt wie „kein
//   Weg“ je Strecke, Profil und Streckenfuehrung, gezeigt aber als Ausfall
//   (SEGMENT_FAILED, Phase PHASE_FAILED, sobald sonst nichts laeuft). Von selbst
//   wird er nicht wieder gefragt, auch nicht bei einer Aenderung an anderer Stelle —
//   die Rechnung dauerte wieder so lange. Erst retry() fragt ihn einmal neu.
//
// Was der Aufrufer zeigen soll, sagt status(); onChange meldet jede Aenderung.

/** Luftlinie, bis zu der der Server einen Abschnitt annimmt (SegmentRequestParser). */
export const MAX_SEGMENT_METERS = 50000;

/** Frist je Aufruf. Der Server gibt dem Dienst 12 s (BRouterClient::DEADLINE_SECONDS). */
export const REQUEST_TIMEOUT_MILLISECONDS = 15000;

/** Nichts zu tun. */
export const PHASE_IDLE = 'idle';
/** Ein Aufruf laeuft, oder es wird auf den naechsten gewartet. */
export const PHASE_WORKING = 'working';
/** Der Dienst antwortet nicht; weiter geht es mit retry() oder der naechsten Aenderung. */
export const PHASE_FAILED = 'failed';
/** Sitzung abgelaufen; auf dieser Seite geht es nicht weiter. */
export const PHASE_EXPIRED = 'expired';

/** Der Abschnitt wird gerade gerechnet oder steht dafuer an. */
export const SEGMENT_WORKING = 'working';
/** Fuer den Abschnitt kam keine Antwort. */
export const SEGMENT_FAILED = 'failed';
/** Fuer den Abschnitt gibt es keinen Weg (oder er ist zu lang, oder die Route ist voll). */
export const SEGMENT_NO_ROUTE = 'none';
/** Offen, ohne dass gefragt wird (Warteschlange angehalten). */
export const SEGMENT_OPEN = 'open';

/** Steht in der Antwort an der Stelle eines Abschnitts, fuer den der Dienst ausgefallen ist. */
export const UNANSWERED = false;
/** Steht dort, wo der Dienst die Rechnung nach seiner eigenen Frist abgebrochen hat. */
export const OUT_OF_TIME = 'out-of-time';

const MAX_WAIT_SECONDS = 120;
const RETRY_DELAYS = [1500, 4000];
const CACHE_ENTRIES = 500;

export class SegmentQueue {
    /**
     * @param {object} options
     * @param {() => Array<{id: number, from: number[], to: number[]}>} options.pending offene Abschnitte
     * @param {(id: number, points: Array<number[]>) => boolean} options.resolve traegt einen gerechneten Verlauf ein; false, wenn es den Abschnitt nicht mehr gibt
     * @param {(batch: {profile: string, preference: string, segments: Array<{from: number[], to: number[]}>}, signal?: AbortSignal) => Promise<{status: number, retryAfter?: number, segments?: Array<Array<number[]>|null|false|'out-of-time'>}>} options.request je Abschnitt der Verlauf, null (kein Weg), UNANSWERED oder OUT_OF_TIME
     * @param {(milliseconds: number) => Promise<void>} [options.wait]
     * @param {string|(() => string)} [options.profile] das Profil oder woher es kommt; gefragt wird vor jedem Aufruf
     * @param {string|(() => string)} [options.preference] die Streckenfuehrung oder woher sie kommt; gefragt wird vor jedem Aufruf
     * @param {number|((preference: string) => number)} [options.batchSize] Abschnitte je Aufruf, fest oder je Streckenfuehrung
     * @param {number} [options.timeout] Frist je Aufruf in Millisekunden
     * @param {() => void} [options.onChange] wird gerufen, wenn status() etwas anderes sagt als zuvor
     * @param {{set: (callback: () => void, milliseconds: number) => any, clear: (handle: any) => void}} [options.timer] die Uhr der Frist
     */
    constructor({ pending, resolve, request, wait = defaultWait, profile = DEFAULT_PROFILE, preference = DEFAULT_PREFERENCE, batchSize = 8, timeout = REQUEST_TIMEOUT_MILLISECONDS, onChange = null, timer = defaultTimer }) {
        this.pending = pending;
        this.resolve = resolve;
        this.request = request;
        this.wait = wait;
        this.profileOf = 'function' === typeof profile ? profile : () => profile;
        this.preferenceOf = 'function' === typeof preference ? preference : () => preference;
        this.batchSizeOf = 'function' === typeof batchSize ? batchSize : () => batchSize;
        this.timeout = timeout;
        this.onChange = onChange;
        this.timer = timer;

        this.phase = PHASE_IDLE;
        // Seit dem letzten Scheitern ist kein Aufruf gelungen: Dann gibt es je Anstoss nur einen Versuch.
        this.degraded = false;
        // Strecken (key()), fuer die der Dienst keinen Weg kennt.
        this.noRoute = new Set();
        // Strecken (key()), deren Rechnung der Dienst nach seiner Frist abgebrochen hat.
        this.outOfTime = new Set();
        // Abschnitte, deren Antwort die Route nicht mehr aufnimmt (Punktgrenze).
        this.refused = new Set();
        this.cache = new Map();
        this.running = null;
        this.inFlight = null;
        this.stopped = false;
    }

    /** Faengt an zu holen, falls nicht schon ein Lauf unterwegs ist. Das Versprechen endet mit dem Lauf. */
    kick() {
        if (!this.running) {
            this.running = this.run().finally(() => {
                this.running = null;
            });
        }

        return this.running;
    }

    /** Versucht auch die Abschnitte noch einmal, fuer die es bisher keinen Weg gab oder die Rechenzeit nicht reichte. */
    retry() {
        this.noRoute.clear();
        this.outOfTime.clear();
        this.refused.clear();

        return this.kick();
    }

    /** Haelt an und bricht einen laufenden Aufruf ab. */
    stop() {
        this.stopped = true;

        if (this.inFlight) {
            this.inFlight.abort();
        }
    }

    /**
     * Was zu zeigen ist: die Phase, der Zustand je offenem Abschnitt und wie viele
     * ohne Weg sind.
     *
     * @returns {{phase: string, none: number, states: Map<number, string>}}
     */
    status() {
        const profile = this.profileOf();
        const preference = this.preferenceOf();
        const states = new Map();
        let none = 0;
        let waiting = 0;
        let stuck = 0;

        for (const segment of this.pending()) {
            if (this.settled(segment, profile, preference)) {
                states.set(segment.id, SEGMENT_NO_ROUTE);
                none++;
            } else if (this.outOfTime.has(this.key(segment, profile, preference))) {
                states.set(segment.id, SEGMENT_FAILED);
                stuck++;
            } else {
                waiting++;
                // Nach abgelaufener Sitzung fragt niemand mehr: Der Abschnitt ist offen, nicht ausgefallen.
                states.set(segment.id, PHASE_WORKING === this.phase ? SEGMENT_WORKING : (PHASE_FAILED === this.phase ? SEGMENT_FAILED : SEGMENT_OPEN));
            }
        }

        // Ein Fehler ohne Abschnitt, den er betrifft, ist keiner mehr.
        let phase = waiting || PHASE_EXPIRED === this.phase ? this.phase : PHASE_IDLE;

        if (this.stopped && PHASE_WORKING === phase) {
            phase = PHASE_IDLE;
        }

        // Geparkte Abschnitte: Nichts laeuft, aber es fehlt etwas, das ein neuer Versuch holen kann.
        if (stuck && PHASE_IDLE === phase) {
            phase = PHASE_FAILED;
        }

        return { phase, none, states };
    }

    // Nicht (mehr) zu fragen: kein Weg, zu lang, oder die Route nimmt die Antwort nicht auf.
    settled(segment, profile, preference) {
        return this.refused.has(segment.id)
            || this.noRoute.has(this.key(segment, profile, preference))
            || meters(segment.from, segment.to) > MAX_SEGMENT_METERS;
    }

    setPhase(phase) {
        if (phase !== this.phase) {
            this.phase = phase;
            this.notify();
        }
    }

    notify() {
        if (this.onChange && !this.stopped) {
            this.onChange();
        }
    }

    async run() {
        let attempts = 0;

        while (!this.stopped && PHASE_EXPIRED !== this.phase) {
            const batch = [];
            // Einmal je Aufruf: Wechseln Profil oder Streckenfuehrung, waehrend die Antwort unterwegs ist, gehoert sie zum alten Stand.
            const profile = this.profileOf();
            const preference = this.preferenceOf();
            const batchSize = Math.max(1, Math.floor(Number(this.batchSizeOf(preference))) || 1);
            let changed = false;

            for (const segment of this.pending()) {
                // Geparkt ist nicht „kein Weg“ (settled()), wird aber ebenso wenig von selbst gefragt.
                if (this.settled(segment, profile, preference) || this.outOfTime.has(this.key(segment, profile, preference))) {
                    continue;
                }

                const known = this.cache.get(this.key(segment, profile, preference));

                if (known) {
                    if (!this.resolve(segment.id, known)) {
                        this.refused.add(segment.id);
                    }

                    changed = true;
                } else if (batch.length < batchSize) {
                    batch.push(segment);
                }
            }

            if (!batch.length) {
                if (PHASE_IDLE === this.phase && changed) {
                    this.notify();
                }

                this.setPhase(PHASE_IDLE);

                return;
            }

            if (PHASE_WORKING === this.phase && changed) {
                this.notify();
            }

            this.setPhase(PHASE_WORKING);

            const answer = await this.ask({
                profile,
                preference,
                segments: batch.map(({ from, to }) => ({ from: [from[0], from[1]], to: [to[0], to[1]] })),
            });

            if (this.stopped) {
                return;
            }

            if (429 === answer.status) {
                const seconds = Number.isFinite(answer.retryAfter) ? answer.retryAfter : 5;

                await this.wait(Math.max(1, Math.min(MAX_WAIT_SECONDS, seconds)) * 1000);

                continue;
            }

            if (401 === answer.status || 403 === answer.status) {
                this.setPhase(PHASE_EXPIRED);

                return;
            }

            if (200 !== answer.status || !Array.isArray(answer.segments)) {
                // Nach einer abgelaufenen Frist nicht noch einmal so lange warten lassen; eine Absage wird nicht besser.
                const worthAnotherTry = !answer.timedOut && (0 === answer.status || answer.status >= 500);

                if (worthAnotherTry && !this.degraded && attempts < RETRY_DELAYS.length) {
                    await this.wait(RETRY_DELAYS[attempts++]);

                    continue;
                }

                this.degraded = true;
                this.setPhase(PHASE_FAILED);

                return;
            }

            let unanswered = 0;

            batch.forEach((segment, index) => {
                const points = answer.segments[index];
                const key = this.key(segment, profile, preference);

                // Ausgefallen, nicht „kein Weg“: bleibt offen und wird wieder gefragt.
                if (UNANSWERED === points) {
                    unanswered++;

                    return;
                }

                // Vor der Array-Pruefung: Ein Text ist kein Array und gaelte sonst als „kein Weg“.
                if (OUT_OF_TIME === points) {
                    this.outOfTime.add(key);

                    return;
                }

                if (!Array.isArray(points) || points.length < 2) {
                    this.noRoute.add(key);

                    return;
                }

                this.remember(key, points);

                // Gibt es den Abschnitt nicht mehr, ist nichts zu tun. Gibt es ihn noch, nimmt
                // die Route die Antwort nicht auf — dann nicht noch einmal fragen.
                if (!this.resolve(segment.id, points) && this.pending().some(({ id }) => id === segment.id)) {
                    this.refused.add(segment.id);
                }
            });

            this.notify();

            // Ein Teilausfall zaehlt wie ein gescheiterter Aufruf: zwei Versuche mit Abstand, dann Schluss.
            if (unanswered) {
                if (!this.degraded && attempts < RETRY_DELAYS.length) {
                    await this.wait(RETRY_DELAYS[attempts++]);

                    continue;
                }

                this.degraded = true;
                this.setPhase(PHASE_FAILED);

                return;
            }

            attempts = 0;
            this.degraded = false;
        }
    }

    // Ein Aufruf mit Frist. Antwortet nie mit einer Ausnahme: Netzfehler und Abbruch sind Status 0.
    async ask(batch) {
        const abort = 'function' === typeof AbortController ? new AbortController() : null;
        let handle = null;

        const late = new Promise((resolve) => {
            handle = this.timer.set(() => {
                if (abort) {
                    abort.abort();
                }

                resolve({ status: 0, timedOut: true });
            }, this.timeout);
        });

        this.inFlight = abort;

        try {
            return await Promise.race([
                Promise.resolve()
                    .then(() => this.request(batch, abort ? abort.signal : undefined))
                    .then((answer) => (answer && 'object' === typeof answer ? answer : { status: 0 }), () => ({ status: 0 })),
                late,
            ]);
        } finally {
            this.timer.clear(handle);
            this.inFlight = null;
        }
    }

    // Die Streckenfuehrung steht vorn: Ohne sie gaelte nach einem Wechsel der alte Verlauf als
    // gerechnet. Bei der kuerzesten Strecke wirkt das Radprofil nicht und bleibt deshalb leer.
    key({ from, to }, profile, preference = DEFAULT_PREFERENCE) {
        return [preference, PREFERENCE_SHORTEST === preference ? '' : profile, from[0].toFixed(5), from[1].toFixed(5), to[0].toFixed(5), to[1].toFixed(5)].join('|');
    }

    // Nur im Speicher dieser Seite: Wer einen Punkt hin- und zurueckschiebt, fragt nicht zweimal.
    remember(key, points) {
        if (this.cache.size >= CACHE_ENTRIES) {
            this.cache.delete(this.cache.keys().next().value);
        }

        this.cache.set(key, points);
    }
}

const defaultTimer = {
    set: (callback, milliseconds) => setTimeout(callback, milliseconds),
    clear: (handle) => clearTimeout(handle),
};

function defaultWait(milliseconds) {
    return new Promise((resolve) => {
        setTimeout(resolve, milliseconds);
    });
}
