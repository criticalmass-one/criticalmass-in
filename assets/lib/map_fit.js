const PADDING_TOP = 44;
const PADDING = 20;
const MAX_ZOOM = 18;

/**
 * Optionen fuer fitBounds(). Oben mehr Rand, weil die Marker ueber ihrem Punkt
 * stehen. Ist der Kasten kaum groesser als der Rand oder noch verborgen (0 x 0),
 * entfaellt er: Leaflet rechnet sonst mit einer negativen Flaeche und landet bei
 * einer unendlichen Zoomstufe, die Karte bleibt leer.
 *
 * @param {{x: number, y: number}} size Groesse der Karte in Pixeln
 */
export function fitOptions(size) {
    const hasRoom = size.x > 4 * PADDING && size.y > 2 * (PADDING_TOP + PADDING);

    return {
        maxZoom: MAX_ZOOM,
        paddingTopLeft: hasRoom ? [PADDING, PADDING_TOP] : [0, 0],
        paddingBottomRight: hasRoom ? [PADDING, PADDING] : [0, 0],
    };
}
