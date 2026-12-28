import { PHASE_EXPIRED, PHASE_FAILED, PHASE_WORKING } from './route_segment_queue.js';

// Was das Bedienfeld des Routeneditors zum Stand des Routings sagt. Ohne
// Dokument, damit es sich ohne Browser pruefen laesst; route_editor_controller.js
// traegt es nur ein.

export const BUSY_TEXT = 'Route wird berechnet';

export const ACTION_RETRY = 'retry';
export const ACTION_RELOAD = 'reload';

/**
 * @param {{phase: string, none: number}} status SegmentQueue.status()
 * @returns {{busy: boolean, text: string, action: string|null}} `text` leer: keine Meldung
 */
export function routingNotice({ phase, none }) {
    if (PHASE_EXPIRED === phase) {
        return { busy: false, text: 'Sitzung abgelaufen', action: ACTION_RELOAD };
    }

    if (PHASE_FAILED === phase) {
        return { busy: false, text: 'Routing antwortet nicht', action: ACTION_RETRY };
    }

    return { busy: PHASE_WORKING === phase, text: none > 0 ? 'Kein Weg gefunden' : '', action: null };
}

export const SAVE_SEND = 'send';
export const SAVE_HOLD = 'hold';
export const SAVE_STAY = 'stay';

/**
 * Was nach dem Warten auf offene Abschnitte mit dem Speichern geschieht. Waehrend des
 * Wartens laesst sich die Route weiter bearbeiten; was dann dasteht, ist nicht der Stand,
 * den jemand speichern wollte.
 *
 * @param {{points: number, open: number, changed: boolean}} state `points`: Stuetzpunkte jetzt;
 *        `open`: offene Abschnitte jetzt; `changed`: die Route wurde seit dem Druck auf den Knopf geaendert
 * @returns {string} SAVE_SEND: abschicken; SAVE_HOLD: anhalten, der naechste Druck speichert;
 *                   SAVE_STAY: nichts tun, der Knopf ist wieder frei
 */
export function saveOutcome({ points, open, changed }) {
    if (changed || points < 2) {
        return SAVE_STAY;
    }

    return open > 0 ? SAVE_HOLD : SAVE_SEND;
}

export const SAVE_LABEL = 'Speichern';
// Steht am Knopf, wenn das Speichern wegen offener Abschnitte angehalten hat.
export const SAVE_ANYWAY_LABEL = 'Trotzdem speichern';

/**
 * Der Knopf zum Speichern. „Angehalten“ gilt nur, solange noch Abschnitte offen sind:
 * Rechnet die Warteschlange danach fertig, speichert der naechste Druck ganz gewoehnlich.
 *
 * @param {{held: boolean, open: number}} state `held`: das Speichern hat angehalten; `open`: offene Abschnitte
 * @returns {{held: boolean, label: string}}
 */
export function saveButton({ held, open }) {
    const still = Boolean(held) && open > 0;

    return { held: still, label: still ? SAVE_ANYWAY_LABEL : SAVE_LABEL };
}
