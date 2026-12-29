// Ein Ladevorgang der Heatmap im Hintergrund einer Karte
// (lib/activity_heat_underlay.js), ohne Dokument und ohne Leaflet: Das Holen
// selbst bekommt die Klasse als Funktion.
//
// Gezeichnet wird zweimal statt nach jedem Jahr: sobald die ersten Linien da
// sind (das juengste Jahr mit Linien) und einmal am Ende — auch wenn das Laden
// mittendrin scheitert, dann mit dem, was bis dahin da ist. Jede Zeichnung
// zeichnet den ganzen Bestand neu; bei vielen Jahren haelt das sonst die Seite an.
//
// Jeder Lauf hat sein eigenes Abbruchsignal und sammelt seine Linien fuer sich.
// Nach stop() kann eine spaete Antwort des alten Laufs deshalb nichts mehr
// anrichten, und start() beginnt von vorn.

export class HeatLoad {
    /**
     * @param {object} options
     * @param {(onLines: (lines: object[]) => void, options: {alive: () => boolean, signal: AbortSignal}) => Promise<boolean>} options.load
     *     holt alle Jahre nacheinander; true, wenn alles da ist
     * @param {(lines: object[]) => void} options.show zeichnet den Bestand (jedes Mal eine neue Liste)
     * @param {(lines: object[]) => void} [options.onFirst] die ersten Linien eines Laufs
     */
    constructor({ load, show, onFirst = null }) {
        this.load = load;
        this.show = show;
        this.onFirst = onFirst;

        this.run = null;
        this.complete = false;
    }

    /** Alles geholt; start() tut dann nichts mehr. */
    get loaded() {
        return this.complete;
    }

    get running() {
        return null !== this.run;
    }

    /**
     * Beginnt einen Lauf, wenn keiner laeuft und nicht schon alles da ist.
     *
     * @returns {Promise<void>} erfuellt, wenn der Lauf zu Ende ist (auch nach Abbruch oder Fehler)
     */
    start() {
        if (this.run || this.complete) {
            return Promise.resolve();
        }

        const run = { abort: new AbortController(), lines: [], shown: 0 };
        this.run = run;

        return this.work(run);
    }

    /** Bricht den Lauf ab; danach beginnt start() von vorn. */
    stop() {
        if (this.run) {
            this.run.abort.abort();
            this.run = null;
        }
    }

    async work(run) {
        let complete = false;

        try {
            complete = true === await this.load((lines) => this.take(run, lines), {
                alive: () => this.run === run,
                signal: run.abort.signal,
            });
        } catch (error) {
            // Bewusst still: Die Karte funktioniert auch ohne Hintergrund.
        } finally {
            // Ein abgebrochener Lauf fasst nichts mehr an.
            if (this.run === run) {
                this.run = null;
                this.complete = complete;

                if (run.lines.length > run.shown) {
                    run.shown = run.lines.length;
                    this.show(run.lines.slice());
                }
            }
        }
    }

    take(run, lines) {
        if (this.run !== run) {
            return;
        }

        for (const line of lines) {
            run.lines.push(line);
        }

        if (run.shown || !lines.length) {
            return;
        }

        run.shown = run.lines.length;
        this.show(run.lines.slice());

        if (this.onFirst) {
            this.onFirst(lines);
        }
    }
}
