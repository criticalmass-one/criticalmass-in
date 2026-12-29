/**
 * Haelt den Browser davon ab, eine neben dem Upload-Feld abgelegte Datei zu oeffnen: Er verliesse
 * dafuer die Seite, laufende Uploads braechen ab (#921). Drops, die schon jemand angenommen hat
 * (das Upload-Feld selbst), und gezogener Text bleiben unberuehrt.
 *
 * @param {EventTarget} target meist `window`, damit das Upload-Feld zuerst an der Reihe ist
 * @returns {() => void} nimmt die Sperre wieder weg
 */
export function guardFileDrops(target) {
    const guard = (event) => {
        if (event.defaultPrevented || !Array.from(event.dataTransfer?.types ?? []).includes('Files')) {
            return;
        }

        event.preventDefault();
        event.dataTransfer.dropEffect = 'none';
    };

    target.addEventListener('dragover', guard);
    target.addEventListener('drop', guard);

    return () => {
        target.removeEventListener('dragover', guard);
        target.removeEventListener('drop', guard);
    };
}
