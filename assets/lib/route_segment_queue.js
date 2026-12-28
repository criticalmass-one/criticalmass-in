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
// - 429 heisst warten und nachholen, nicht begradigen: Das Kontingent ist leer,
//   oder fuer das Konto rechnet noch ein anderer Aufruf (zweites Fenster, Neuladen).
// - 503 heisst: Der Dienst hat diesmal nicht geantwortet. Die Abschnitte bleiben
//   offen wie bei „kein Weg“. Erst nach MAX_OUTAGES Ausfaellen in Folge wird auf
//   dieser Seite nicht mehr gefragt — ein einzelner Aussetzer (Neustart des
//   Dienstes, ein Abschnitt, an dem er scheitert) schaltet das Routing nicht ab.
// - Ein Abschnitt, fuer den der Dienst keinen Weg findet, bleibt offen und wird
//   erst mit retry() wieder versucht (beim Speichern, beim naechsten Oeffnen).

/** Luftlinie, bis zu der der Server einen Abschnitt annimmt (SegmentRequestParser). */
export const MAX_SEGMENT_METERS = 50000;

const MAX_WAIT_SECONDS = 120;
const MAX_OUTAGES = 3;
const CACHE_ENTRIES = 500;

export class SegmentQueue {
    /**
     * @param {object} options
     * @param {() => Array<{id: number, from: number[], to: number[]}>} options.pending offene Abschnitte
     * @param {(id: number, points: Array<number[]>) => boolean} options.resolve traegt einen gerechneten Verlauf ein; false, wenn es den Abschnitt nicht mehr gibt
     * @param {(batch: {profile: string, preference: string, segments: Array<{from: number[], to: number[]}>}) => Promise<{status: number, retryAfter?: number, segments?: Array<Array<number[]>|null>}>} options.request
     * @param {(milliseconds: number) => Promise<void>} [options.wait]
     * @param {string|(() => string)} [options.profile] das Profil oder woher es kommt; gefragt wird vor jedem Aufruf
     * @param {string|(() => string)} [options.preference] die Streckenfuehrung oder woher sie kommt; gefragt wird vor jedem Aufruf
     * @param {number|((preference: string) => number)} [options.batchSize] Abschnitte je Aufruf, fest oder je Streckenfuehrung
     */
    constructor({ pending, resolve, request, wait = defaultWait, profile = DEFAULT_PROFILE, preference = DEFAULT_PREFERENCE, batchSize = 8 }) {
        this.pending = pending;
        this.resolve = resolve;
        this.request = request;
        this.wait = wait;
        this.profileOf = 'function' === typeof profile ? profile : () => profile;
        this.preferenceOf = 'function' === typeof preference ? preference : () => preference;
        this.batchSizeOf = 'function' === typeof batchSize ? batchSize : () => batchSize;

        this.unavailable = false;
        this.outages = 0;
        this.failed = new Set();
        this.cache = new Map();
        this.running = null;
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

    /** Versucht auch die Abschnitte noch einmal, fuer die es bisher keinen Weg gab. */
    retry() {
        this.failed.clear();

        return this.kick();
    }

    stop() {
        this.stopped = true;
    }

    open() {
        return this.pending().filter(({ id }) => !this.failed.has(id));
    }

    async run() {
        while (!this.stopped && !this.unavailable) {
            const batch = [];
            // Einmal je Aufruf: Wechseln Profil oder Streckenfuehrung, waehrend die Antwort unterwegs ist, gehoert sie zum alten Stand.
            const profile = this.profileOf();
            const preference = this.preferenceOf();
            const batchSize = Math.max(1, Math.floor(Number(this.batchSizeOf(preference))) || 1);

            for (const segment of this.open()) {
                const known = this.cache.get(this.key(segment, profile, preference));

                if (known) {
                    if (!this.resolve(segment.id, known)) {
                        this.failed.add(segment.id);
                    }
                } else if (meters(segment.from, segment.to) > MAX_SEGMENT_METERS) {
                    this.failed.add(segment.id);
                } else if (batch.length < batchSize) {
                    batch.push(segment);
                }
            }

            if (!batch.length) {
                return;
            }

            let answer;

            try {
                answer = await this.request({
                    profile,
                    preference,
                    segments: batch.map(({ from, to }) => ({ from: [from[0], from[1]], to: [to[0], to[1]] })),
                });
            } catch (error) {
                answer = { status: 0 };
            }

            if (this.stopped) {
                return;
            }

            if (429 === answer.status) {
                const seconds = Number.isFinite(answer.retryAfter) ? answer.retryAfter : 5;

                await this.wait(Math.max(1, Math.min(MAX_WAIT_SECONDS, seconds)) * 1000);

                continue;
            }

            if (503 === answer.status) {
                batch.forEach((segment) => this.failed.add(segment.id));

                if (++this.outages >= MAX_OUTAGES) {
                    this.unavailable = true;

                    return;
                }

                continue;
            }

            this.outages = 0;

            const segments = 200 === answer.status && Array.isArray(answer.segments) ? answer.segments : [];

            batch.forEach((segment, index) => {
                const points = segments[index];

                if (Array.isArray(points) && points.length > 1 && this.resolve(segment.id, points)) {
                    this.remember(this.key(segment, profile, preference), points);
                } else {
                    // Auch wenn es den Abschnitt inzwischen nicht mehr gibt: nicht noch einmal fragen.
                    this.failed.add(segment.id);
                }
            });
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

function defaultWait(milliseconds) {
    return new Promise((resolve) => {
        setTimeout(resolve, milliseconds);
    });
}
