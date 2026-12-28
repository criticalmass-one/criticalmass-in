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
