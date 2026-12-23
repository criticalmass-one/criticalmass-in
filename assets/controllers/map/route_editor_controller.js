import BaseMapController from './base_map_controller';
import L from 'leaflet';
import { ActivityHeatUnderlay } from '../../lib/activity_heat_underlay';
import { decodePolyline, MODE_ROUTED, MODE_STRAIGHT, RouteModel } from '../../lib/route_model';
import { SegmentQueue } from '../../lib/route_segment_queue';
import { ROUTE_CASING, ROUTE_COLOR } from '../../lib/route_style';

// So lange wartet das Speichern hoechstens auf Abschnitte, die noch gerechnet werden.
const SAVE_WAIT_MILLISECONDS = 4000;

const DRAFT_PREFIX = 'criticalmass.route.draft.';
const DRAFT_DELAY_MILLISECONDS = 400;

// Ein Doppelklick sind zwei Klicks an fast derselben Stelle; der zweite setzt keinen Punkt.
const DOUBLE_CLICK_MILLISECONDS = 400;
const DOUBLE_CLICK_PIXELS = 8;

// Nach dem Loslassen eines Markers kann noch ein Klick nachkommen.
const CLICK_PAUSE_AFTER_DRAG_MILLISECONDS = 350;

// Der Routeneditor: Stuetzpunkte setzen, ziehen, einfuegen und loeschen, je
// Abschnitt „gerade“ oder „Wege folgen“. Was die Route ist, steht in
// lib/route_model.js; hier wird nur gezeichnet und bedient. Gespeichert wird
// ueber das Formular: Bei jeder Aenderung schreibt der Editor den Stand in
// dessen versteckte Felder.
//
// Abschnitte, die Wegen folgen sollen, holt lib/route_segment_queue.js vom
// Server. Solange einer nicht gerechnet ist, liegt er gerade und gestrichelt.
//
// Unter der Route liegt die eigene Heatmap (lib/activity_heat_underlay.js).
//
// Die Schreibweise der naechsten Zeile ist vorgegeben: Der
// lazy-controller-loader erkennt genau diesen einzeiligen Kommentar.
/* stimulusFetch: 'lazy' */
export default class extends BaseMapController {
    static targets = ['map', 'panel', 'polyline', 'waypoints', 'elevations', 'distance', 'undo', 'redo', 'reverse', 'home', 'clear', 'save', 'mode'];
    static values = {
        ...BaseMapController.values,
        segmentUrl: String,
        csrf: String,
        routing: Boolean,
        heatUrls: Array,
        draftKey: String,
    };

    get mapElement() {
        return this.mapTarget;
    }

    connect() {
        super.connect();

        this.map.zoomControl.setPosition('bottomright');
        // Der Doppelklick wuerde zoomen und nebenbei zwei Punkte setzen.
        this.map.doubleClickZoom.disable();

        this.defaultMode = this.routingValue ? MODE_ROUTED : MODE_STRAIGHT;
        this.dirty = false;
        this.dragging = false;
        this.submitting = false;
        this.touched = false;
        this.abort = new AbortController();

        this.lines = L.layerGroup().addTo(this.map);
        this.hits = L.layerGroup().addTo(this.map);
        this.markers = L.layerGroup().addTo(this.map);
        this.preview = L.polyline([], { color: ROUTE_COLOR, weight: 2, dashArray: '4 6', interactive: false }).addTo(this.map);

        this.model = RouteModel.fromSaved(this.readFields());
        this.restoreDraft();

        this.queue = new SegmentQueue({
            pending: () => this.model.pending(),
            resolve: (id, points) => this.resolveSegment(id, points),
            request: (batch) => this.requestSegments(batch),
        });

        this.onMapClick = this.onMapClick.bind(this);
        this.onPreClick = this.onPreClick.bind(this);
        this.onGeocodingResult = this.onGeocodingResult.bind(this);
        this.onKeyDown = this.onKeyDown.bind(this);
        this.onBeforeUnload = this.onBeforeUnload.bind(this);
        this.onTouch = () => {
            this.touched = true;
        };

        this.map.on('preclick', this.onPreClick);
        this.map.on('click', this.onMapClick);
        this.map.on('popupopen', () => {
            this.popupOpen = true;
        });
        this.map.on('popupclose', () => {
            this.popupOpen = false;
        });
        this.mapTarget.addEventListener('pointerdown', this.onTouch, { passive: true });
        this.mapTarget.addEventListener('wheel', this.onTouch, { passive: true });
        document.addEventListener('geocoding-result', this.onGeocodingResult);
        document.addEventListener('keydown', this.onKeyDown);
        window.addEventListener('beforeunload', this.onBeforeUnload);

        this.updateModeButtons();
        this.render();
        this.fitToRoute();

        // Beim Oeffnen: Was noch nicht gerechnet ist, wird noch einmal versucht.
        if (this.routingValue) {
            this.queue.kick();
        }

        this.heat = new ActivityHeatUnderlay(this.map, this.heatUrlsValue, {
            // Eine neue Route beginnt dort, wo man sonst faehrt — solange niemand die Karte angefasst hat.
            onFirstLines: (bounds) => {
                if (this.map && !this.touched && !this.model.waypoints.length && bounds.isValid()) {
                    this.map.fitBounds(bounds, { ...this.padding(), maxZoom: 13 });
                }
            },
        }).addTo();
    }

    disconnect() {
        clearTimeout(this.draftTimer);

        if (this.queue) {
            this.queue.stop();
        }

        if (this.abort) {
            this.abort.abort();
        }

        if (this.heat) {
            this.heat.remove();
            this.heat = null;
        }

        this.mapTarget.removeEventListener('pointerdown', this.onTouch);
        this.mapTarget.removeEventListener('wheel', this.onTouch);
        document.removeEventListener('geocoding-result', this.onGeocodingResult);
        document.removeEventListener('keydown', this.onKeyDown);
        window.removeEventListener('beforeunload', this.onBeforeUnload);

        super.disconnect();
    }

    // ---------- Aendern ----------

    // Jede Aenderung laeuft hier durch: zeichnen, Felder schreiben, Entwurf
    // merken, offene Abschnitte holen.
    change(action) {
        if (!action()) {
            return;
        }

        this.dirty = true;
        this.map.closePopup();
        this.render();
        this.saveDraft();
        this.queue.kick();
    }

    // Der Klick, der ein offenes Popup schliesst, setzt keinen Punkt. Leaflet
    // schliesst das Popup noch vor dem Klick-Ereignis — deshalb hier merken. Das
    // Ereignis kommt vor jedem Klick, auch vor dem auf eine Linie.
    onPreClick() {
        this.closingPopup = !!this.popupOpen;
    }

    onMapClick(event) {
        const now = performance.now();
        const previous = this.lastClick;

        const closingPopup = this.closingPopup;

        this.lastClick = { time: now, point: event.containerPoint };
        // Gilt nur fuer diesen einen Klick: Der naechste auf eine Linie meldet sich hier nicht an.
        this.closingPopup = false;

        if (closingPopup || now < (this.clicksPausedUntil || 0)
            || (previous && now - previous.time < DOUBLE_CLICK_MILLISECONDS && previous.point.distanceTo(event.containerPoint) < DOUBLE_CLICK_PIXELS)) {
            return;
        }

        this.change(() => this.model.append([event.latlng.lat, event.latlng.lng], this.defaultMode));
    }

    undo() {
        this.change(() => this.model.undo());
    }

    redo() {
        this.change(() => this.model.redo());
    }

    reverse() {
        this.change(() => this.model.reverse());
    }

    backToStart() {
        this.change(() => this.model.backToStart(this.defaultMode));
    }

    clear() {
        this.change(() => this.model.clear());
    }

    // Die Art, in der neue Abschnitte entstehen.
    setMode(event) {
        this.defaultMode = MODE_ROUTED === event.params.mode ? MODE_ROUTED : MODE_STRAIGHT;
        this.updateModeButtons();
    }

    onKeyDown(event) {
        const target = event.target;

        if (!(event.metaKey || event.ctrlKey) || event.altKey
            || (target instanceof HTMLElement && (target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName)))) {
            return;
        }

        const key = event.key.toLowerCase();

        if ('z' === key) {
            event.preventDefault();
            event.shiftKey ? this.redo() : this.undo();
        } else if ('y' === key) {
            event.preventDefault();
            this.redo();
        }
    }

    onGeocodingResult(event) {
        const lat = parseFloat(event.detail?.lat);
        const lng = parseFloat(event.detail?.lon);

        if (!this.map || Number.isNaN(lat) || Number.isNaN(lng)) {
            return;
        }

        this.touched = true;

        // Nominatim liefert boundingbox als [Sued, Nord, West, Ost]
        const box = (event.detail.boundingbox || []).map(parseFloat);

        if (4 === box.length && !box.some(Number.isNaN)) {
            this.map.fitBounds([[box[0], box[2]], [box[1], box[3]]], { ...this.padding(), maxZoom: 16 });
        } else {
            this.map.setView([lat, lng], Math.max(this.map.getZoom(), 15));
        }
    }

    // ---------- Zeichnen ----------

    render() {
        // Waehrend ein Marker gezogen wird, bleibt alles stehen: Neu zeichnen naehme ihn dem Finger weg.
        if (this.dragging) {
            this.renderLater = true;

            return;
        }

        this.renderLater = false;
        this.lines.clearLayers();
        this.hits.clearLayers();
        this.markers.clearLayers();

        this.model.segments.forEach((segment, index) => {
            const style = { interactive: false, lineJoin: 'round', dashArray: segment.pending ? '1 11' : null };

            L.polyline(segment.points, { ...style, color: ROUTE_CASING, weight: 9, opacity: segment.pending ? 0 : 0.9 }).addTo(this.lines);
            L.polyline(segment.points, { ...style, color: ROUTE_COLOR, weight: 5, opacity: 1 }).addTo(this.lines);

            // Unsichtbar und breit: Auf dem Telefon trifft kein Finger eine fuenf Pixel breite Linie.
            L.polyline(segment.points, { color: '#000', weight: 28, opacity: 0, bubblingMouseEvents: false })
                .on('click', (event) => {
                    if (!this.closingPopup) {
                        this.change(() => this.model.insert(index, [event.latlng.lat, event.latlng.lng]));
                    }
                })
                .addTo(this.hits);
        });

        const last = this.model.waypoints.length - 1;

        this.model.waypoints.forEach((waypoint, index) => {
            const kind = 0 === index ? 'start' : (index === last ? 'end' : 'via');

            this.createWaypointMarker(waypoint, index, kind).addTo(this.markers);
        });

        this.writeFields();
        this.updateToolbar();
    }

    createWaypointMarker(waypoint, index, kind) {
        const marker = L.marker(waypoint, {
            draggable: true,
            autoPan: true,
            keyboard: false,
            zIndexOffset: 'via' === kind ? 0 : 1000,
            // 32 Pixel Trefferflaeche, der sichtbare Punkt darin ist kleiner.
            icon: L.divIcon({
                className: `route-editor__waypoint route-editor__waypoint--${kind}`,
                iconSize: [32, 32],
                iconAnchor: [16, 16],
                html: '<span></span>',
            }),
        });

        marker.on('dragstart', () => {
            this.dragging = true;
            this.map.closePopup();
        });

        marker.on('drag', () => {
            const place = marker.getLatLng();
            const neighbours = [this.model.waypoints[index - 1], [place.lat, place.lng], this.model.waypoints[index + 1]];

            this.preview.setLatLngs(neighbours.filter(Boolean));
        });

        marker.on('dragend', () => {
            const place = marker.getLatLng();

            this.clicksPausedUntil = performance.now() + CLICK_PAUSE_AFTER_DRAG_MILLISECONDS;

            // Erst nach diesem Ereignis: Der Marker muss noch da sein, wenn der Klick
            // nachkommt, der zum Loslassen gehoert — Leaflet verwirft ihn dann selbst.
            setTimeout(() => {
                this.dragging = false;

                if (!this.map) {
                    return;
                }

                this.preview.setLatLngs([]);
                this.change(() => this.model.move(index, [place.lat, place.lng], this.defaultMode));

                // Hat sich nichts geaendert, steht noch aus, was waehrend des Ziehens ankam.
                if (this.renderLater) {
                    this.render();
                }
            }, 0);
        });

        marker.on('click', () => this.openPopup(index));

        return marker;
    }

    // Loeschen und die Art des Abschnitts, der an diesem Punkt ankommt.
    openPopup(index) {
        const content = document.createElement('div');
        content.className = 'route-editor__popup';

        const segment = this.model.segments[index - 1];

        if (segment) {
            const group = document.createElement('div');
            group.className = 'btn-group btn-group-sm';
            group.setAttribute('role', 'group');

            for (const [mode, label] of [[MODE_STRAIGHT, 'Gerade'], [MODE_ROUTED, 'Wege folgen']]) {
                const button = this.popupButton(label, segment.mode === mode ? 'btn-primary' : 'btn-outline-primary');
                button.setAttribute('aria-pressed', segment.mode === mode ? 'true' : 'false');
                button.addEventListener('click', () => this.change(() => this.model.setMode(index - 1, mode)));
                group.appendChild(button);
            }

            content.appendChild(group);
        }

        const remove = this.popupButton('Löschen', 'btn-outline-danger btn-sm');
        remove.addEventListener('click', () => this.change(() => this.model.remove(index, this.defaultMode)));
        content.appendChild(remove);

        L.popup({ closeButton: false, offset: [0, -10], className: 'route-editor__popup-frame', minWidth: 0 })
            .setLatLng(this.model.waypoints[index])
            .setContent(content)
            .openOn(this.map);
    }

    popupButton(label, classes) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = `btn ${classes}`;
        button.textContent = label;

        return button;
    }

    updateToolbar() {
        const count = this.model.waypoints.length;

        this.undoTarget.disabled = !this.model.canUndo();
        this.redoTarget.disabled = !this.model.canRedo();
        this.reverseTarget.disabled = count < 2;
        this.homeTarget.disabled = count < 2 || this.model.isClosed();
        this.clearTarget.disabled = 0 === count;
        this.saveTarget.disabled = count < 2 || this.submitting;

        const kilometers = this.model.distance() / 1000;
        this.distanceTarget.textContent = `${kilometers.toLocaleString('de-DE', { minimumFractionDigits: 1, maximumFractionDigits: 1 })}\u00a0km`;
    }

    updateModeButtons() {
        this.modeTargets.forEach((button) => {
            const active = button.getAttribute('data-map--route-editor-mode-param') === this.defaultMode;

            button.classList.toggle('btn-primary', active);
            button.classList.toggle('btn-outline-primary', !active);
            button.setAttribute('aria-pressed', active ? 'true' : 'false');
        });
    }

    fitToRoute() {
        if (!this.model.waypoints.length) {
            return;
        }

        const bounds = L.latLngBounds([]);

        this.model.segments.forEach((segment) => segment.points.forEach((point) => bounds.extend([point[0], point[1]])));
        this.model.waypoints.forEach((waypoint) => bounds.extend(waypoint));

        this.map.fitBounds(bounds, { ...this.padding(), maxZoom: 16 });
    }

    // Das Bedienfeld schwebt ueber der Karte; eingepasst wird in den freien Teil:
    // rechts daneben oder, wo es die ganze Breite einnimmt, darunter.
    padding() {
        const { offsetLeft, offsetTop, offsetWidth, offsetHeight } = this.panelTarget;

        return {
            paddingTopLeft: offsetWidth < this.element.clientWidth / 2
                ? [offsetLeft + offsetWidth + 30, 40]
                : [30, offsetTop + offsetHeight + 30],
            paddingBottomRight: [60, 40],
        };
    }

    // ---------- Formular ----------

    readFields() {
        return {
            polyline: this.polylineTarget.value,
            elevations: parseJson(this.elevationsTarget.value),
            waypoints: parseJson(this.waypointsTarget.value),
        };
    }

    writeFields() {
        const saved = this.model.toSaved();

        // Ein einzelner Punkt ist noch keine Route.
        this.polylineTarget.value = this.model.waypoints.length > 1 ? saved.polyline : '';
        this.waypointsTarget.value = JSON.stringify(saved.waypoints);
        this.elevationsTarget.value = saved.elevations ? JSON.stringify(saved.elevations) : '';

        return saved;
    }

    async submit(event) {
        if (this.submitting || this.model.waypoints.length < 2) {
            event.preventDefault();

            return;
        }

        // Vor dem Speichern noch einmal versuchen, was nicht gerechnet ist — aber
        // nicht lange: Gespeichert wird auch mit offenen Abschnitten.
        if (this.queue.unavailable || !this.model.pending().length) {
            this.finishSubmit();

            return;
        }

        event.preventDefault();
        this.submitting = true;
        this.updateToolbar();

        await Promise.race([
            this.queue.retry(),
            new Promise((resolve) => {
                setTimeout(resolve, SAVE_WAIT_MILLISECONDS);
            }),
        ]);

        if (!this.map) {
            return;
        }

        this.render();
        this.finishSubmit();
        event.target.submit();
    }

    finishSubmit() {
        this.submitting = true;
        this.queue.stop();
        this.writeFields();
        this.clearDraft();
    }

    onBeforeUnload(event) {
        if (this.dirty && !this.submitting) {
            event.preventDefault();
            event.returnValue = '';
        }
    }

    // ---------- Entwurf ----------
    // Im sessionStorage: Der Stand uebersteht ein Neuladen und endet mit dem Tab,
    // statt auf einem geteilten Geraet liegen zu bleiben.

    get draftStorageKey() {
        return DRAFT_PREFIX + this.draftKeyValue;
    }

    saveDraft() {
        clearTimeout(this.draftTimer);

        this.draftTimer = setTimeout(() => {
            try {
                window.sessionStorage.setItem(this.draftStorageKey, JSON.stringify(this.model.toSaved()));
            } catch (error) {
                // Speicher voll oder gesperrt: dann ohne Entwurf.
            }
        }, DRAFT_DELAY_MILLISECONDS);
    }

    // Als ein Schritt ueber dem gespeicherten Stand: „Rueckgaengig“ fuehrt dorthin zurueck.
    restoreDraft() {
        let draft = null;

        try {
            draft = parseJson(window.sessionStorage.getItem(this.draftStorageKey) || '');
        } catch (error) {
            return;
        }

        if (!draft || 'string' !== typeof draft.polyline) {
            return;
        }

        const current = this.model.toSaved();

        if (draft.polyline === current.polyline && JSON.stringify(draft.waypoints) === JSON.stringify(current.waypoints)) {
            return;
        }

        this.model.adopt(RouteModel.fromSaved(draft));
        this.dirty = true;
    }

    clearDraft() {
        clearTimeout(this.draftTimer);

        try {
            window.sessionStorage.removeItem(this.draftStorageKey);
        } catch (error) {
            // Nichts zu tun.
        }
    }

    // ---------- Routing ----------

    resolveSegment(id, points) {
        const found = this.model.resolve(id, points);

        if (found && this.map) {
            this.render();
            this.saveDraft();
        }

        return found;
    }

    async requestSegments(batch) {
        const response = await fetch(this.segmentUrlValue, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-Token': this.csrfValue,
            },
            credentials: 'same-origin',
            body: JSON.stringify(batch),
            signal: this.abort.signal,
        });

        if (200 !== response.status) {
            return { status: response.status, retryAfter: parseInt(response.headers.get('Retry-After') || '', 10) };
        }

        const data = await response.json();

        return {
            status: 200,
            segments: (Array.isArray(data.segments) ? data.segments : []).map((segment) => {
                if (!segment || 'string' !== typeof segment.polyline) {
                    return null;
                }

                const coordinates = decodePolyline(segment.polyline);
                const heights = Array.isArray(segment.elevations) && segment.elevations.length === coordinates.length ? segment.elevations : null;

                return coordinates.map(([lat, lng], i) => [lat, lng, heights && Number.isFinite(heights[i]) ? heights[i] : null]);
            }),
        };
    }
}

function parseJson(text) {
    if (!text) {
        return null;
    }

    try {
        return JSON.parse(text);
    } catch (error) {
        return null;
    }
}
