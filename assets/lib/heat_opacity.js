// Die Deckkraft der eigenen Heatmap, wenn sie nur der Hintergrund einer Karte ist
// (lib/activity_heat_underlay.js). Bis FADE_FROM_ZOOM zeigt sie, wo man faehrt;
// naeher dran liest man Strassen und Namen, dort soll sie nur noch toenen.

export const HEAT_OPACITY = 0.55;
export const HEAT_OPACITY_MIN = 0.25;
export const FADE_FROM_ZOOM = 13;
export const FADE_PER_ZOOM = 0.08;

/**
 * Deckkraft der Heatmap unter einer Route: Je naeher, desto blasser, damit die
 * Karte lesbar bleibt. Rechnet stetig, auch fuer Zwischenstufen einer Geste.
 *
 * @param {number} zoom
 * @returns {number} auf zwei Stellen gerundet; ohne endliche Zahl HEAT_OPACITY
 */
export function heatOpacity(zoom) {
    if ('number' !== typeof zoom || !Number.isFinite(zoom) || zoom <= FADE_FROM_ZOOM) {
        return HEAT_OPACITY;
    }

    const opacity = HEAT_OPACITY - (zoom - FADE_FROM_ZOOM) * FADE_PER_ZOOM;

    return Math.max(HEAT_OPACITY_MIN, Math.round(opacity * 100) / 100);
}
