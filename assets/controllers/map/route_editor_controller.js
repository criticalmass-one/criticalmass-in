import BaseMapController from './base_map_controller';
import L from 'leaflet';
import polylineEncoded from 'polyline-encoded';
import { ActivityHeatUnderlay } from '../../lib/activity_heat_underlay';
import { freePadding } from '../../lib/map_helpers';
import { readDraft, removeForeignDrafts, writeDraft } from '../../lib/route_draft';
import { MODE_ROUTED, MODE_STRAIGHT, RouteModel } from '../../lib/route_model';
import { routeProfile } from '../../lib/route_profile';
import { SegmentQueue } from '../../lib/route_segment_queue';
import { ROUTE_CASING, ROUTE_COLOR } from '../../lib/route_style';

// So lange wartet das Speichern hoechstens auf Abschnitte, die noch gerechnet werden.
const SAVE_WAIT_MILLISECONDS = 4000;

const DRAFT_DELAY_MILLISECONDS = 400;

// Ein Doppelklick sind zwei Klicks an fast derselben Stelle; der zweite setzt keinen Punkt.
const DOUBLE_CLICK_MILLISECONDS = 400;
const DOUBLE_CLICK_PIXELS = 8;

// Nach dem Loslassen eines Markers kann noch ein Klick nachkommen.
const CLICK_PAUSE_AFTER_DRAG_MILLISECONDS = 350;

const ELEVATION_ROW = { label: 'Höhe', unit: 'm', color: '#6c757d', fill: true };
const ELEVATION_CHART_HEIGHT = 96;

// Der Routeneditor: Stuetzpunkte setzen, ziehen, einfuegen und loeschen, je
// Abschnitt „gerade“ oder „Wege folgen“. Was die Route ist, steht in
// lib/route_model.js; hier wird nur gezeichnet und bedient. Gespeichert wird
// ueber das Formular: Bei jeder Aenderung schreibt der Editor den Stand in
// dessen versteckte Felder.
//
// Abschnitte, die Wegen folgen sollen, holt lib/route_segment_queue.js vom
// Server. Solange einer nicht gerechnet ist, liegt er gerade und gestrichelt.
// Gerechnet wird mit dem Profil aus der Auswahl; ein Wechsel holt alle
// Abschnitte neu, die Wegen folgen.
//
// Kommen mit den Abschnitten Hoehen, zeigt das Bedienfeld den Anstieg und das
// Hoehenprofil (lib/route_profile.js, lib/series_chart.js); die Karte zeigt die
// Stelle unter dem Zeiger. Chart.js wird erst dann nachgeladen.
//
// Unter der Route liegt die eigene Heatmap (lib/activity_heat_underlay.js).
//
// Die Schreibweise der naechsten Zeile ist vorgegeben: Der
// lazy-controller-loader erkennt genau diesen einzeiligen Kommentar.
/* stimulusFetch: 'lazy' */
export default class extends BaseMapController {
    static targets = ['map', 'panel', 'polyline', 'waypoints', 'elevations', 'profile', 'distance', 'ascent', 'chart', 'undo', 'redo', 'reverse', 'home', 'clear', 'save', 'mode'];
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
        // Die Stelle der Route, auf die der Zeiger im Hoehenprofil zeigt.
        this.profileMarker = L.circleMarker([0, 0], { radius: 7, color: '#fff', weight: 2, fillColor: '#0d6efd', fillOpacity: 1, interactive: false });

        this.model = RouteModel.fromSaved(this.readFields());
        removeForeignDrafts(this.draftKeyValue);
        this.restoreDraft();

        this.queue = new SegmentQueue({
            pending: () => this.model.pending(),
            resolve: (id, points) => this.resolveSegment(id, points),
            request: (batch) => this.requestSegments(batch),
            profile: () => this.model.profile,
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
            // Unten rechts wie die Zoom-Knoepfe: Oben liegt auf dem Telefon das Bedienfeld darueber.
            position: 'bottomright',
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

        if (this.chart) {
            this.chart.destroy();
            this.chart = null;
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

    // Das Profil, mit dem der Routing-Dienst rechnet. Abschnitte, die Wegen
    // folgen, werden damit neu geholt; bis dahin behalten sie ihren Verlauf.
    changeProfile() {
        this.change(() => this.model.setProfile(this.profileTarget.value));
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
        this.updateProfile();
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
        this.homeTarget.disabled = count < 2 || this.model.isClosed() || !this.model.canAppend();
        this.clearTarget.disabled = 0 === count;
        this.saveTarget.disabled = count < 2 || this.submitting;

        const kilometers = this.model.distance() / 1000;
        this.distanceTarget.textContent = `${kilometers.toLocaleString('de-DE', { minimumFractionDigits: 1, maximumFractionDigits: 1 })}\u00a0km`;
    }

    // ---------- Hoehenprofil ----------

    // Anstieg und Kurve gibt es erst, wenn Abschnitte Hoehen mitbringen —
    // gerade gezeichnete haben keine.
    updateProfile() {
        const profile = routeProfile(this.model);

        this.ascentTarget.textContent = null !== profile.ascent && profile.series
            ? `↑\u00a0${Math.round(profile.ascent).toLocaleString('de-DE')}\u00a0m`
            : '';

        this.profileSeries = profile.series;
        this.chartTarget.hidden = !profile.series;
        this.hideProfileMarker();

        // Auf dem Telefon blendet das Stylesheet die Kurve aus; dann wird Chart.js gar nicht erst geholt.
        if (profile.series && 'none' !== getComputedStyle(this.chartTarget).display) {
            this.drawProfile();
        }
    }

    async drawProfile() {
        this.chartModule = this.chartModule || import('../../lib/series_chart');

        let charts;

        try {
            charts = await this.chartModule;
        } catch (error) {
            // Ohne Kurve laesst sich weiter zeichnen.
            return;
        }

        // Inzwischen kann die Seite verlassen oder die Route ohne Hoehen sein.
        if (!this.map || !this.profileSeries) {
            return;
        }

        const { distance, elevation } = this.profileSeries;

        if (this.chart) {
            charts.updateSeriesChart(this.chart, distance, elevation);

            return;
        }

        this.chart = charts.createSeriesChart(this.chartTarget, ELEVATION_ROW, distance, elevation, {
            height: ELEVATION_CHART_HEIGHT,
            title: false,
            onHover: (kilometers, index) => this.showProfileMarker(index),
            onLeave: () => this.hideProfileMarker(),
        });
    }

    showProfileMarker(index) {
        const place = this.profileSeries?.places[index];

        if (!place || !this.map) {
            return;
        }

        this.profileMarker.setLatLng(place);

        if (!this.map.hasLayer(this.profileMarker)) {
            this.profileMarker.addTo(this.map);
        }
    }

    hideProfileMarker() {
        if (this.map && this.profileMarker && this.map.hasLayer(this.profileMarker)) {
            this.profileMarker.remove();
        }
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

    // Das Bedienfeld schwebt ueber der Karte; eingepasst wird in den freien Teil daneben oder darunter.
    padding() {
        return {
            paddingTopLeft: freePadding(this.panelTarget, this.element, 30),
            paddingBottomRight: [60, 40],
        };
    }

    // ---------- Formular ----------

    readFields() {
        return {
            polyline: this.polylineTarget.value,
            elevations: parseJson(this.elevationsTarget.value),
            waypoints: parseJson(this.waypointsTarget.value),
            profile: this.profileTarget.value,
        };
    }

    writeFields() {
        const saved = this.model.toSaved();

        // Ein einzelner Punkt ist noch keine Route.
        this.polylineTarget.value = this.model.waypoints.length > 1 ? saved.polyline : '';
        this.waypointsTarget.value = JSON.stringify(saved.waypoints);
        this.elevationsTarget.value = saved.elevations ? JSON.stringify(saved.elevations) : '';

        // Auch nach „Rueckgaengig“ zeigt die Auswahl das Profil der Route.
        this.profileTarget.value = saved.profile;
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

    // Der Entwurf bleibt stehen: Ob das Speichern klappt, steht erst mit der Antwort
    // fest. Endet es an der Drossel, der Anmeldung oder einer Fehlerseite, ist der
    // Stand beim naechsten Oeffnen wieder da; nach dem Erfolg raeumt ihn die
    // Routenansicht weg (planned_route_map_controller.js).
    finishSubmit() {
        this.submitting = true;
        this.queue.stop();
        this.writeFields();
        this.flushDraft();
    }

    onBeforeUnload(event) {
        if (this.dirty && !this.submitting) {
            event.preventDefault();
            event.returnValue = '';
        }
    }

    // ---------- Entwurf ----------
    // Der ungespeicherte Stand im Browser, siehe lib/route_draft.js.

    saveDraft() {
        clearTimeout(this.draftTimer);
        this.draftTimer = setTimeout(() => this.flushDraft(), DRAFT_DELAY_MILLISECONDS);
    }

    flushDraft() {
        clearTimeout(this.draftTimer);
        writeDraft(this.draftKeyValue, this.model.toSaved());
    }

    // Als ein Schritt ueber dem gespeicherten Stand: „Rueckgaengig“ fuehrt dorthin zurueck.
    restoreDraft() {
        const draft = readDraft(this.draftKeyValue);

        if (!draft || 'string' !== typeof draft.polyline) {
            return;
        }

        const current = this.model.toSaved();
        // Ein Entwurf ohne Profil oder mit einem, das die Auswahl nicht mehr kennt, behaelt das der Route.
        const profile = Array.from(this.profileTarget.options).some((option) => option.value === draft.profile) ? draft.profile : current.profile;

        if (draft.polyline === current.polyline && JSON.stringify(draft.waypoints) === JSON.stringify(current.waypoints) && profile === current.profile) {
            return;
        }

        this.model.adopt(RouteModel.fromSaved({ ...draft, profile }));
        this.dirty = true;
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

                const coordinates = polylineEncoded.decode(segment.polyline);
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
