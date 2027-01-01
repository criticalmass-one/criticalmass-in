// Geometrie der Flaechen, die auf einem Foto unkenntlich gemacht werden.
//
// Reine Rechenlogik ohne DOM, damit sie sich in Node pruefen laesst. Eine Flaeche
// ist {x, y, width, height} in Bruchteilen des angezeigten Bildes (0…1, x und
// width bezogen auf die Breite, y und height auf die Hoehe). So bleibt sie an
// Ort und Stelle, wenn das Bild seine Groesse aendert, und die Uebertragung
// haengt weder von der Pixeldichte noch vom Zoom des Browsers ab.

/** Der Server nimmt hoechstens so viele Flaechen an (CensorAreaList::MAX_AREAS). */
export const MAX_AREAS = 50;

export const HANDLES = ['nw', 'ne', 'sw', 'se'];

// Rechenrauschen (0.1 + 0.2) soll beim Runden nach aussen keinen Bildpunkt kosten.
const EPSILON = 1e-9;

function clamp(value, min, max) {
    return Math.min(Math.max(value, min), max);
}

function finite(value) {
    return Number.isFinite(value) ? value : 0;
}

/**
 * Ein Punkt in Bildpunkten der Anzeige als Bruchteil, auf das Bild begrenzt.
 */
export function toFraction(point, displayed) {
    const width = finite(displayed?.width);
    const height = finite(displayed?.height);

    return {
        x: width > 0 ? clamp(finite(point?.x) / width, 0, 1) : 0,
        y: height > 0 ? clamp(finite(point?.y) / height, 0, 1) : 0,
    };
}

/**
 * Die Flaeche zwischen zwei Punkten — gleich, in welche Richtung gezogen wurde.
 */
export function normalizeRect(a, b) {
    const left = Math.min(a.x, b.x);
    const top = Math.min(a.y, b.y);

    return {
        x: left,
        y: top,
        width: Math.max(a.x, b.x) - left,
        height: Math.max(a.y, b.y) - top,
    };
}

/**
 * Schneidet die Flaeche auf das Bild zu.
 */
export function clampRect(rect) {
    const left = clamp(finite(rect.x), 0, 1);
    const top = clamp(finite(rect.y), 0, 1);
    const right = clamp(finite(rect.x) + finite(rect.width), 0, 1);
    const bottom = clamp(finite(rect.y) + finite(rect.height), 0, 1);

    return {
        x: left,
        y: top,
        width: Math.max(0, right - left),
        height: Math.max(0, bottom - top),
    };
}

/**
 * Verschiebt die Flaeche; sie behaelt ihre Groesse und bleibt im Bild.
 */
export function moveRect(rect, dx, dy) {
    const width = clamp(rect.width, 0, 1);
    const height = clamp(rect.height, 0, 1);

    return {
        x: clamp(rect.x + finite(dx), 0, 1 - width),
        y: clamp(rect.y + finite(dy), 0, 1 - height),
        width,
        height,
    };
}

/**
 * Zieht eine Ecke; die gegenueberliegende bleibt stehen. Wird ueber sie hinaus
 * gezogen, klappt die Flaeche um, statt negativ zu werden.
 */
export function resizeRect(rect, handle, dx, dy) {
    const west = handle === 'nw' || handle === 'sw';
    const north = handle === 'nw' || handle === 'ne';

    const fixed = {
        x: west ? rect.x + rect.width : rect.x,
        y: north ? rect.y + rect.height : rect.y,
    };
    const moved = {
        x: clamp((west ? rect.x : rect.x + rect.width) + finite(dx), 0, 1),
        y: clamp((north ? rect.y : rect.y + rect.height) + finite(dy), 0, 1),
    };

    return normalizeRect(fixed, moved);
}

/**
 * Ist die Flaeche in der Anzeige kleiner als minSize Bildpunkte? Solche
 * Flaechen entstehen durch ein Antippen ohne Ziehen und werden verworfen.
 */
export function isTooSmall(rect, displayed, minSize) {
    return rect.width * displayed.width < minSize || rect.height * displayed.height < minSize;
}

/**
 * War das ein Antippen (und kein Ziehen)? Beide Punkte in Bildpunkten des
 * Bildschirms; ein Finger verrutscht beim Tippen um ein paar Bildpunkte.
 */
export function isTap(start, end, tolerance) {
    return Math.hypot(finite(end?.x) - finite(start?.x), finite(end?.y) - finite(start?.y)) <= tolerance;
}

/**
 * Wo der Knopf zum Entfernen sitzt: ausserhalb der Flaeche, damit er beim
 * Greifen kleiner Flaechen nicht im Weg ist — ueber ihr, wenn dort Platz ist,
 * sonst darunter. Reicht die Flaeche oben und unten bis an den Bildrand,
 * bleibt nur ihr Inneres.
 *
 * @param {number} displayedHeight Hoehe des Bildes auf dem Bildschirm
 * @param {number} room            Platz, den der Knopf braucht, in Bildpunkten
 * @returns {'above'|'below'|'inside'}
 */
export function deletePlacement(rect, displayedHeight, room) {
    const height = finite(displayedHeight);

    if (rect.y * height >= room) {
        return 'above';
    }

    if ((1 - rect.y - rect.height) * height >= room) {
        return 'below';
    }

    return 'inside';
}

/**
 * Darf noch eine Flaeche dazukommen?
 */
export function canAdd(rects) {
    return rects.length < MAX_AREAS;
}

/**
 * Rechnet die Flaechen in ganze Bildpunkte des angezeigten Bildes um
 * (natural = seine natuerliche Groesse, nicht die Groesse auf dem Bildschirm).
 *
 * Gerundet wird nach aussen: links und oben ab, rechts und unten auf. Ein
 * angeschnittener Bildpunkt gehoert damit ganz zur Flaeche. Nichts ragt ueber
 * den Bildrand, und jede Flaeche ist mindestens einen Bildpunkt gross.
 *
 * @returns {{width: number, height: number, areas: Array<{x: number, y: number, width: number, height: number}>}}
 *          width und height sind die Masse, auf die sich die Flaechen beziehen
 */
export function toImageSpace(rects, natural) {
    const naturalWidth = Math.floor(finite(natural?.width));
    const naturalHeight = Math.floor(finite(natural?.height));

    if (naturalWidth <= 0 || naturalHeight <= 0) {
        return { width: 0, height: 0, areas: [] };
    }

    const areas = [];

    for (const candidate of rects) {
        const rect = clampRect(candidate);

        if (rect.width <= 0 || rect.height <= 0) {
            continue;
        }

        const left = clamp(Math.floor(rect.x * naturalWidth + EPSILON), 0, naturalWidth - 1);
        const top = clamp(Math.floor(rect.y * naturalHeight + EPSILON), 0, naturalHeight - 1);
        const right = clamp(Math.ceil((rect.x + rect.width) * naturalWidth - EPSILON), left + 1, naturalWidth);
        const bottom = clamp(Math.ceil((rect.y + rect.height) * naturalHeight - EPSILON), top + 1, naturalHeight);

        areas.push({ x: left, y: top, width: right - left, height: bottom - top });
    }

    return { width: naturalWidth, height: naturalHeight, areas };
}
