// Der Entwurf des Routeneditors: der ungespeicherte Stand im sessionStorage. Er
// uebersteht ein Neuladen, eine Fehlerseite und eine abgelaufene Anmeldung und
// endet mit dem Tab, statt auf einem geteilten Geraet liegen zu bleiben.
//
// Der Schluessel kommt vom Server (PlannedRouteController::draftKey) und beginnt
// mit dem Konto: „<Konto>-neu“ oder „<Konto>-<Route>-<Stand>“. Weggeraeumt wird ein
// Entwurf erst, wenn die Route gespeichert ist — das sagt die Routenansicht nach
// der Weiterleitung, nicht der Editor beim Abschicken.
//
// Wann geschrieben wird, entscheidet der DraftKeeper: kurz nach jeder Aenderung und
// sofort, wenn die Seite verdeckt oder verlassen wird — auf jedem Weg ausser einem.
// Nur wer ueber den Zurueck-Pfeil des Editors geht und die Rueckfrage des Browsers
// bestaetigt, verwirft: Dann wird der Entwurf beim Verlassen geloescht.
//
// Der Speicher kann fehlen, voll oder gesperrt sein: Dann gibt es keinen Entwurf,
// und nichts hier wirft.

const PREFIX = 'criticalmass.route.draft.';

// Nach removeAllDrafts() schreibt diese Seite keinen Entwurf mehr, auch nicht beim Verlassen.
let closed = false;

/** @returns {object|null} */
export function readDraft(key) {
    try {
        const draft = JSON.parse(window.sessionStorage.getItem(PREFIX + key) || 'null');

        return draft && 'object' === typeof draft ? draft : null;
    } catch (error) {
        return null;
    }
}

export function writeDraft(key, draft) {
    if (closed) {
        return;
    }

    try {
        window.sessionStorage.setItem(PREFIX + key, JSON.stringify(draft));
    } catch (error) {
        // Dann ohne Entwurf.
    }
}

export function removeDraft(key) {
    try {
        window.sessionStorage.removeItem(PREFIX + key);
    } catch (error) {
        // Nichts zu tun.
    }
}

/**
 * Entfernt die Entwuerfe anderer Konten: Wer sich im selben Tab nach jemand
 * anderem anmeldet, soll dessen Route weder sehen noch speichern koennen.
 */
export function removeForeignDrafts(key) {
    const owner = key.slice(0, key.indexOf('-') + 1);

    if (!owner) {
        return;
    }

    removeWhere((name) => !name.startsWith(PREFIX + owner));
}

/** Entfernt alle Entwuerfe: Mit dem Abmelden enden sie, anders als mit einer abgelaufenen Anmeldung. */
export function removeAllDrafts() {
    closed = true;
    removeWhere(() => true);
}

function removeWhere(matches) {
    try {
        const storage = window.sessionStorage;
        const names = Array.from({ length: storage.length }, (unused, index) => storage.key(index));

        for (const name of names) {
            if (name && name.startsWith(PREFIX) && matches(name)) {
                storage.removeItem(name);
            }
        }
    } catch (error) {
        // Nichts zu tun.
    }
}

const defaultTimer = {
    set: (callback, milliseconds) => setTimeout(callback, milliseconds),
    clear: (id) => clearTimeout(id),
};

/**
 * Schreibt den Entwurf: verzoegert nach einer Aenderung, sofort beim Verlassen —
 * und loescht ihn, wenn ueber den Zurueck-Pfeil verworfen wurde.
 *
 * Ob jemand die Rueckfrage des Browsers bestaetigt oder ablehnt, meldet kein
 * Ereignis. Deshalb: Verworfen ist erst, wenn nach dem Zurueck-Pfeil genau eine
 * Rueckfrage kam (asking) und danach die Seite geht (leave). Jede Bedienung der
 * Seite dazwischen (keep), eine weitere Aenderung (schedule) oder eine zweite
 * Rueckfrage heisst: geblieben. Ein Browser, der gar nicht nachfragt, verwirft nie —
 * ebenso wenig ein beforeunload ohne Rueckfrage (asking(false)).
 */
export class DraftKeeper {
    /**
     * @param {object} options
     * @param {string} options.key
     * @param {() => object} options.state der Stand, der geschrieben wird (RouteModel.toSaved())
     * @param {number} [options.delay] Millisekunden bis zum Schreiben nach einer Aenderung
     * @param {{set: Function, clear: Function}} [options.timer]
     */
    constructor({ key, state, delay = 400, timer = defaultTimer }) {
        this.key = key;
        // Die Person hat etwas geaendert (oder der Stand war schon beim Oeffnen ungespeichert).
        this.touched = false;
        this.state = state;
        this.delay = delay;
        this.timer = timer;
        this.timerId = null;
        // Ein Schreiben steht aus.
        this.pending = false;
        // Der Zurueck-Pfeil wurde gedrueckt …
        this.discarding = false;
        // … und der Browser hat seither einmal nachgefragt.
        this.asked = false;
    }

    /** Nach einer Aenderung durch die Person: schreibt nach `delay`; wer weiterzeichnet, verwirft nicht. */
    schedule() {
        // Wer nach „Abmelden“ doch auf der Seite geblieben ist und weiterzeichnet, hat wieder einen Entwurf.
        closed = false;
        this.touched = true;
        this.keep();
        this.record();
    }

    /** Der Stand ist schon ungespeichert, ohne dass hier etwas geaendert wurde (uebernommener Entwurf, abgelehntes Formular). */
    touch() {
        this.touched = true;
    }

    /**
     * Wie schedule(), aber ohne Aussage ueber das Verwerfen: fuer Aenderungen, die von selbst
     * ankommen. Solange niemand etwas geaendert hat, wird dabei nichts geschrieben — sonst
     * gaelte eine nur geoeffnete Route, deren offene Abschnitte nachgerechnet wurden, beim
     * naechsten Laden als ungespeichert.
     */
    record() {
        if (!this.touched) {
            return;
        }

        this.cancel();
        this.pending = true;
        this.timerId = this.timer.set(() => this.flush(), this.delay);
    }

    /** Schreibt sofort; ein ausstehendes Schreiben ist damit erledigt. */
    flush() {
        this.cancel();
        writeDraft(this.key, this.state());
    }

    /** Schreibt sofort, aber nur, wenn ein Schreiben aussteht. */
    settle() {
        if (this.pending) {
            this.flush();
        }
    }

    /** Der Zurueck-Pfeil: Beim Verlassen wird geloescht statt geschrieben. */
    discard() {
        this.discarding = true;
        this.asked = false;
    }

    /** Doch geblieben. */
    keep() {
        this.discarding = false;
        this.asked = false;
    }

    /**
     * beforeunload. `prompts` sagt, ob der Browser dabei wirklich nachfragt: Ohne
     * ungespeicherte Aenderung laesst er gleich gehen, und ohne Rueckfrage wird nie verworfen.
     *
     * @param {boolean} [prompts]
     */
    asking(prompts = true) {
        if (prompts && this.discarding && !this.asked) {
            this.asked = true;

            return;
        }

        // Keine Rueckfrage, oder eine zweite: Die erste wurde abgelehnt, jetzt geht es auf anderem Weg hinaus.
        this.keep();
        this.settle();
    }

    /** Die Seite wird verdeckt (anderer Tab, anderes Fenster). */
    hide() {
        if (!this.discarding) {
            this.settle();
        }
    }

    /** pagehide: Die Seite geht. */
    leave() {
        if (this.discarding && this.asked) {
            this.cancel();
            removeDraft(this.key);

            return;
        }

        this.settle();
    }

    /** Der Controller endet: nichts mehr schreiben. */
    stop() {
        this.cancel();
    }

    cancel() {
        if (null !== this.timerId) {
            this.timer.clear(this.timerId);
            this.timerId = null;
        }

        this.pending = false;
    }
}
