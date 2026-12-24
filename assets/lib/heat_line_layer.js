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

// Beim Zaehlen (Option counting) traegt jede Linie so viele Deckkraftstufen auf.
// Drei lassen den geglaetteten Raendern Abstufungen und reichen bis 85 Fahrten.
const COUNT_STEP = 3;
const MAX_COUNT = 255 / COUNT_STEP;

// Ueber den sichtbaren Ausschnitt hinaus gezeichneter Rand, damit beim
// Schieben nicht sofort eine leere Kante erscheint.
const PADDING = 0.15;

// Laenger am Stueck wird nicht gezeichnet, damit die Karte bedienbar bleibt.
const SLICE_MILLISECONDS = 12;

/**
 * Zeichnet Linienzuege als Heatmap: Jeder Track wird einmal halbtransparent
 * aufgetragen, danach wird die aufgelaufene Deckkraft in Farbe uebersetzt.
 *
 * Bei Tausenden Linien waere so jede Alltagsstrecke gleich hell. Mit der Option
 * counting werden die Fahrten deshalb gezaehlt und logarithmisch eingefaerbt.
 *
 * Gezeichnet wird in kurzen Portionen auf eine zweite Flaeche; bis sie fertig
 * ist, bleibt das bisherige Bild stehen. Wenige Linien sind sofort da.
 *
 * Erwartet Linien als { points: Float64Array [x0, y0, x1, y1, …], bounds },
 * projiziert auf Zoomstufe 0 (siehe projectLine). So kostet ein anderer
 * Ausschnitt nur eine Multiplikation je Punkt.
 */
export const HeatLineLayer = L.Layer.extend({
    options: { counting: false },

    initialize(options) {
        L.setOptions(this, options);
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
        this._context = this._canvas.getContext('2d');
        this._buffer = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
        this.getPane().appendChild(this._canvas);
        this._draw();
    },

    onRemove() {
        cancelAnimationFrame(this._frame);
        this._canvas.remove();
        this._canvas = null;
        this._context = null;
        this._buffer = null;
    },

    getEvents() {
        return { moveend: this._draw, resize: this._draw, zoomanim: this._animateZoom };
    },

    _animateZoom({ zoom, center }) {
        if (!this._topLeft) {
            return;
        }

        L.DomUtil.setTransform(
            this._canvas,
            this._map._latLngToNewLayerPoint(this._topLeft, zoom, center),
            this._map.getZoomScale(zoom, this._zoom),
        );
    },

    _draw() {
        cancelAnimationFrame(this._frame);

        const map = this._map;
        const size = map.getSize();
        const pad = size.multiplyBy(PADDING).round();
        const zoom = map.getZoom();
        const topLeft = map.layerPointToLatLng(map.containerPointToLayerPoint(pad.multiplyBy(-1)));
        const ratio = Math.min(window.devicePixelRatio || 1, 2);
        const view = {
            zoom,
            topLeft,
            ratio,
            width: size.x + 2 * pad.x,
            height: size.y + 2 * pad.y,
            scale: map.getZoomScale(zoom, 0),
            origin: map.project(topLeft, zoom),
        };

        // Das bisherige Bild an den neuen Ausschnitt anpassen, bis das neue fertig ist.
        this._animateZoom({ zoom, center: map.getCenter() });

        const context = this._buffer;
        context.canvas.width = view.width * ratio;
        context.canvas.height = view.height * ratio;

        if (!context.canvas.width || !context.canvas.height) {
            return;
        }

        context.setTransform(ratio, 0, 0, ratio, 0, 0);
        context.globalAlpha = this.options.counting ? COUNT_STEP / 255 : TRACK_ALPHA;
        context.globalCompositeOperation = this.options.counting ? 'lighter' : 'source-over';
        context.lineWidth = Math.max(2.5, Math.min(6, zoom / 3.2));
        context.lineJoin = 'round';
        context.lineCap = 'round';

        this._drawFrom(0, view);
    },

    _drawFrom(index, view) {
        const pause = performance.now() + SLICE_MILLISECONDS;

        while (index < this._lines.length) {
            this._drawLine(this._lines[index++], view);

            if (performance.now() > pause) {
                this._frame = requestAnimationFrame(() => this._drawFrom(index, view));

                return;
            }
        }

        this._show(view);
    },

    _drawLine({ points, bounds }, { scale, origin, width, height }) {
        if (bounds.max.x * scale < origin.x || bounds.min.x * scale > origin.x + width
            || bounds.max.y * scale < origin.y || bounds.min.y * scale > origin.y + height) {
            return;
        }

        const context = this._buffer;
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
    },

    // Deckkraft in Farbe uebersetzen und das fertige Bild an seine Stelle setzen.
    _show({ zoom, topLeft, ratio, width, height }) {
        const image = this._buffer.getImageData(0, 0, width * ratio, height * ratio);
        const pixels = new Uint32Array(image.data.buffer);
        const ramp = this.options.counting ? countingRamp(this._lines.length) : colorRamp();

        for (let i = 0; i < pixels.length; i++) {
            if (pixels[i]) {
                pixels[i] = ramp[image.data[i * 4 + 3]];
            }
        }

        const canvas = this._canvas;
        canvas.width = image.width;
        canvas.height = image.height;
        canvas.style.width = `${width}px`;
        canvas.style.height = `${height}px`;
        this._context.putImageData(image, 0, 0);

        this._zoom = zoom;
        this._topLeft = topLeft;
        L.DomUtil.setTransform(canvas, this._map.latLngToLayerPoint(topLeft), 1);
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
    if (!cachedRamp) {
        cachedRamp = buildRamp((alpha) => alpha / 255, 255 * TRACK_ALPHA);
    }

    return cachedRamp;
}

// Je mehr Linien, desto mehr Fahrten braucht es bis zur hellsten Farbe.
function countingRamp(lines) {
    const top = Math.log(Math.max(5, Math.min(MAX_COUNT, Math.sqrt(lines))));

    return buildRamp((alpha) => Math.log(Math.max(1, alpha / COUNT_STEP)) / top, COUNT_STEP);
}

/**
 * @param {(alpha: number) => number} position Stelle im Farbverlauf (0 bis 1)
 * @param {number} single Deckkraft einer einzelnen Linie; darunter liegen nur geglaettete Raender
 */
function buildRamp(position, single) {
    const canvas = document.createElement('canvas');
    canvas.width = 256;
    canvas.height = 1;

    const context = canvas.getContext('2d');
    const gradient = context.createLinearGradient(0, 0, 256, 0);
    RAMP.forEach(([stop, color]) => gradient.addColorStop(stop, color));
    context.fillStyle = gradient;
    context.fillRect(0, 0, 256, 1);

    const image = context.getImageData(0, 0, 256, 1);

    const colors = new Uint32Array(image.data.buffer);
    const ramp = new Uint32Array(256);
    const bytes = new Uint8ClampedArray(ramp.buffer);

    for (let i = 0; i < 256; i++) {
        ramp[i] = colors[Math.round(255 * Math.min(1, position(i)))];
        bytes[i * 4 + 3] = Math.round(225 * Math.min(1, i / single));
    }

    return ramp;
}
