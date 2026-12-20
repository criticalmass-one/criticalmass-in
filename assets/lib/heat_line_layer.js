import L from 'leaflet';

// Deckkraft eines einzelnen Tracks beim Aufsummieren. Uebereinanderliegende
// Tracks naehern sich 1: zwei ergeben 0,36, fuenf 0,67, zwanzig 0,99.
const TRACK_ALPHA = 0.2;

// Vom einmal gefahrenen Weg bis zur Stammstrecke.
const RAMP = [
    [0, '#2b59ff'],
    [TRACK_ALPHA, '#2b59ff'],
    [0.4, '#a020c8'],
    [0.65, '#f0283c'],
    [0.88, '#ff9a00'],
    [1, '#ffe94a'],
];

// Ueber den sichtbaren Ausschnitt hinaus gezeichneter Rand, damit beim
// Schieben nicht sofort eine leere Kante erscheint.
const PADDING = 0.15;

/**
 * Zeichnet Linienzuege als Heatmap: Jeder Track wird einmal halbtransparent
 * aufgetragen, danach wird die aufgelaufene Deckkraft in Farbe uebersetzt.
 *
 * Erwartet Linien als { points: Float64Array [x0, y0, x1, y1, …], bounds },
 * projiziert auf Zoomstufe 0 (siehe projectLine). So kostet ein anderer
 * Ausschnitt nur eine Multiplikation je Punkt.
 */
export const HeatLineLayer = L.Layer.extend({
    initialize() {
        this._lines = [];
    },

    setLines(lines) {
        this._lines = lines;

        if (this._map) {
            this._draw();
        }

        return this;
    },

    onAdd() {
        this._canvas = L.DomUtil.create('canvas', 'leaflet-zoom-animated');
        this._canvas.style.pointerEvents = 'none';
        this._context = this._canvas.getContext('2d', { willReadFrequently: true });
        this.getPane().appendChild(this._canvas);
        this._draw();
    },

    onRemove() {
        this._canvas.remove();
        this._canvas = null;
        this._context = null;
    },

    getEvents() {
        return { moveend: this._draw, resize: this._draw, zoomanim: this._animateZoom };
    },

    _animateZoom(event) {
        L.DomUtil.setTransform(
            this._canvas,
            this._map._latLngToNewLayerPoint(this._topLeft, event.zoom, event.center),
            this._map.getZoomScale(event.zoom, this._zoom),
        );
    },

    _draw() {
        const map = this._map;
        const size = map.getSize();
        const pad = size.multiplyBy(PADDING).round();
        const width = size.x + 2 * pad.x;
        const height = size.y + 2 * pad.y;
        const ratio = Math.min(window.devicePixelRatio || 1, 2);
        const layerPoint = map.containerPointToLayerPoint(pad.multiplyBy(-1));

        this._zoom = map.getZoom();
        this._topLeft = map.layerPointToLatLng(layerPoint);

        const canvas = this._canvas;
        canvas.width = width * ratio;
        canvas.height = height * ratio;
        canvas.style.width = `${width}px`;
        canvas.style.height = `${height}px`;
        L.DomUtil.setTransform(canvas, layerPoint, 1);

        if (!canvas.width || !canvas.height) {
            return;
        }

        const scale = map.getZoomScale(this._zoom, 0);
        const origin = map.project(this._topLeft, this._zoom);
        const context = this._context;

        context.setTransform(ratio, 0, 0, ratio, 0, 0);
        context.globalAlpha = TRACK_ALPHA;
        context.lineWidth = Math.max(2.5, Math.min(6, this._zoom / 3.2));
        context.lineJoin = 'round';
        context.lineCap = 'round';

        for (const { points, bounds } of this._lines) {
            if (bounds.max.x * scale < origin.x || bounds.min.x * scale > origin.x + width
                || bounds.max.y * scale < origin.y || bounds.min.y * scale > origin.y + height) {
                continue;
            }

            let lastX = points[0] * scale - origin.x;
            let lastY = points[1] * scale - origin.y;

            context.beginPath();
            context.moveTo(lastX, lastY);
            // Auch ein Track, der auf einen Punkt zusammenfaellt, bleibt sichtbar.
            context.lineTo(lastX, lastY);

            for (let i = 2; i < points.length; i += 2) {
                const x = points[i] * scale - origin.x;
                const y = points[i + 1] * scale - origin.y;

                // Weit herausgezoomt liegen hunderte Punkte auf demselben Pixel.
                if (Math.abs(x - lastX) + Math.abs(y - lastY) < 1) {
                    continue;
                }

                context.lineTo(x, y);
                lastX = x;
                lastY = y;
            }

            context.stroke();
        }

        this._colorize();
    },

    _colorize() {
        const image = this._context.getImageData(0, 0, this._canvas.width, this._canvas.height);
        const pixels = new Uint32Array(image.data.buffer);
        const ramp = colorRamp();

        for (let i = 0; i < pixels.length; i++) {
            if (pixels[i]) {
                pixels[i] = ramp[image.data[i * 4 + 3]];
            }
        }

        this._context.putImageData(image, 0, 0);
    },
});

/** @param {Array<[number, number]>} latLngs */
export function projectLine(latLngs) {
    const points = new Float64Array(latLngs.length * 2);
    const bounds = L.bounds([]);

    latLngs.forEach((latLng, i) => {
        const point = L.CRS.EPSG3857.latLngToPoint(L.latLng(latLng), 0);
        points[2 * i] = point.x;
        points[2 * i + 1] = point.y;
        bounds.extend(point);
    });

    return { points, bounds };
}

let cachedRamp = null;

// Ein fertiger Bildpunkt je Deckkraftstufe 0 bis 255.
function colorRamp() {
    if (cachedRamp) {
        return cachedRamp;
    }

    const canvas = document.createElement('canvas');
    canvas.width = 256;
    canvas.height = 1;

    const context = canvas.getContext('2d');
    const gradient = context.createLinearGradient(0, 0, 256, 0);
    RAMP.forEach(([stop, color]) => gradient.addColorStop(stop, color));
    context.fillStyle = gradient;
    context.fillRect(0, 0, 256, 1);

    const image = context.getImageData(0, 0, 256, 1);

    // Unterhalb eines ganzen Tracks liegen nur die geglaetteten Raender.
    for (let i = 0; i < 256; i++) {
        image.data[i * 4 + 3] = Math.round(225 * Math.min(1, i / (255 * TRACK_ALPHA)));
    }

    cachedRamp = new Uint32Array(image.data.buffer);

    return cachedRamp;
}
