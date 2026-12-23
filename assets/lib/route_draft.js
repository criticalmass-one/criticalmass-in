// Der Entwurf des Routeneditors: der ungespeicherte Stand im sessionStorage. Er
// uebersteht ein Neuladen, eine Fehlerseite und eine abgelaufene Anmeldung und
// endet mit dem Tab, statt auf einem geteilten Geraet liegen zu bleiben.
//
// Der Schluessel kommt vom Server (PlannedRouteController::draftKey) und beginnt
// mit dem Konto: „<Konto>-neu“ oder „<Konto>-<Route>-<Stand>“. Weggeraeumt wird ein
// Entwurf erst, wenn die Route gespeichert ist — das sagt die Routenansicht nach
// der Weiterleitung, nicht der Editor beim Abschicken.
//
// Der Speicher kann fehlen, voll oder gesperrt sein: Dann gibt es keinen Entwurf,
// und nichts hier wirft.

const PREFIX = 'criticalmass.route.draft.';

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

    try {
        const storage = window.sessionStorage;
        const names = Array.from({ length: storage.length }, (unused, index) => storage.key(index));

        for (const name of names) {
            if (name && name.startsWith(PREFIX) && !name.startsWith(PREFIX + owner)) {
                storage.removeItem(name);
            }
        }
    } catch (error) {
        // Nichts zu tun.
    }
}
