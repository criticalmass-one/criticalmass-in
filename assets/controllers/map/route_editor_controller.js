import BaseMapController from './base_map_controller';
import L from 'leaflet';
import polylineEncoded from 'polyline-encoded';
import { ActivityHeatUnderlay } from '../../lib/activity_heat_underlay';
import { freePadding, iconControl } from '../../lib/map_helpers';
import { LocateControl } from '../../lib/map_locate_control';
import { DraftKeeper, readDraft, removeForeignDrafts } from '../../lib/route_draft';
import { MODE_ROUTED, MODE_STRAIGHT, PREFERENCE_HILLY, PREFERENCE_SHORTEST, RouteModel } from '../../lib/route_model';
import { segmentLook } from '../../lib/route_look';
import { routeProfile } from '../../lib/route_profile';
import { hitFrame, searchHit } from '../../lib/route_search_hit';
import { coveredByPanel } from '../../lib/route_panel';
import { ACTION_RELOAD, ACTION_RETRY, BUSY_TEXT, SAVE_HOLD, SAVE_STAY, routingNotice, saveButton, saveOutcome } from '../../lib/route_routing_notice';
import { PHASE_EXPIRED, SegmentQueue } from '../../lib/route_segment_queue';
import { segmentRequester } from '../../lib/route_segment_request';
import { ROUTE_CASING, ROUTE_COLOR, placeProfileMarker } from '../../lib/route_style';

// So lange wartet das Speichern hoechstens auf Abschnitte, die noch gerechnet werden:
// etwas laenger als die Frist eines Aufrufs (REQUEST_TIMEOUT_MILLISECONDS).
const SAVE_WAIT_MILLISECONDS = 20000;

const DRAFT_DELAY_MILLISECONDS = 400;

// Rand unten rechts beim Einpassen: Dort stehen die Knoepfe der Karte.
const FIT_PADDING_BOTTOM_RIGHT = [60, 40];

// Ein Doppelklick sind zwei Klicks an fast derselben Stelle; der zweite setzt keinen Punkt.
const DOUBLE_CLICK_MILLISECONDS = 400;
const DOUBLE_CLICK_PIXELS = 8;

// Nach dem Loslassen eines Markers kann noch ein Klick nachkommen.
const CLICK_PAUSE_AFTER_DRAG_MILLISECONDS = 350;

// Die Hoehe der Kurve in Pixeln; auf dem Telefon flacher, damit die Karte Flaeche behaelt.
const ELEVATION_CHART_HEIGHT = 96;
const ELEVATION_CHART_HEIGHT_NARROW = 72;
const WIDE_SCREEN = '(min-width: 576px)';
const PROFILE_STORAGE_KEY = 'criticalmass.route.profile';

// So weit zoomt das Einpassen hoechstens: auf die Route, und auf den Ausgangsausschnitt einer leeren.
const ROUTE_MAX_ZOOM = 16;
const HOME_MAX_ZOOM = 13;

const CANDIDATE_TITLE = 'Als Routenpunkt übernehmen';

// Der Routeneditor: Stuetzpunkte setzen, ziehen, einfuegen und loeschen. Was
// die Route ist, steht in lib/route_model.js; hier wird nur gezeichnet und
// bedient. Gespeichert wird ueber das Formular: Bei jeder Aenderung schreibt der
// Editor den Stand in dessen versteckte Felder.
//
// Neue Abschnitte folgen Wegen, sobald es den Routing-Dienst gibt; ohne ihn
// entstehen Geraden. Zu waehlen ist das nicht. Geraden aus aelteren Routen
// bleiben, bis ein Stuetzpunkt daneben versetzt oder geloescht wird.
//
// Abschnitte, die Wegen folgen sollen, holt lib/route_segment_queue.js vom
// Server. Solange einer nicht gerechnet ist, liegt er gerade und gestrichelt —
// bewegt, solange gerechnet wird, in Warnfarbe, wenn der Dienst nicht antwortet
// oder keinen Weg kennt (lib/route_look.js). Das Bedienfeld zeigt dazu ein Laufzeichen bzw. eine
// kurze Meldung (lib/route_routing_notice.js), bei einem Ausfall mit „Erneut
// versuchen“. Speichern wartet auf laufende Rechnungen; bleibt danach etwas
// offen, haelt es einmal an (der Stand ist dann zu sehen) und speichert erst
// beim zweiten Druck, die offenen Abschnitte als solche markiert. Wird inzwischen
// doch alles gerechnet, ist der Knopf wieder der gewoehnliche.
// Gerechnet wird mit dem Profil und der Streckenfuehrung aus den beiden
// Auswahlen; ein Wechsel holt alle Abschnitte neu, die Wegen folgen. Bei der
// kuerzesten Strecke wirkt das Profil nicht, seine Auswahl ist dann gesperrt.
//
// Kommen mit den Abschnitten Hoehen, zeigt das Bedienfeld Anstieg und Abstieg
// und das Hoehenprofil (lib/route_profile.js, lib/series_chart.js); die Karte
// zeigt die Stelle unter dem Zeiger. Die Kurve laesst sich mit einem Knopf aus-
// und einblenden, der Browser merkt sich das; auf dem Telefon ist sie zunaechst
// aus. Chart.js wird erst geladen, wenn sie zu sehen ist.
//
// Ein Treffer der Ortssuche steht als vorlaeufiger Punkt mit Plus auf der Karte
// (lib/route_search_hit.js): Ein Klick darauf haengt ihn an die Route, die
// naechste Aenderung an der Route nimmt ihn weg. Ein Rechtsklick mit der Maus
// loescht einen Stuetzpunkt ohne den Umweg ueber sein Popup.
//
// Unter der Route liegt die eigene Heatmap (lib/activity_heat_underlay.js).
// Ein Knopf stellt die Karte auf den eigenen Standort (lib/map_locate_control.js),
// einer passt sie auf die Route ein — ohne Route auf den Ausgangsausschnitt: den
// Kern der Heatmap, sonst die Gegend der zuletzt geaenderten Route (fallbackBounds).
//
// Die Schreibweise der naechsten Zeile ist vorgegeben: Der
// lazy-controller-loader erkennt genau diesen einzeiligen Kommentar.
/* stimulusFetch: 'lazy' */
export default class extends BaseMapController {
    static targets = ['map', 'panel', 'polyline', 'waypoints', 'elevations', 'profile', 'preference', 'distance', 'ascent', 'descent', 'chart', 'profileToggle', 'undo', 'redo', 'reverse', 'home', 'clear', 'save', 'busy', 'busyText', 'status', 'statusText', 'retry', 'reload'];
    static values = {
        ...BaseMapController.values,
        segmentUrl: String,
        csrf: String,
        routing: Boolean,
        heatUrls: Array,
        draftKey: String,
        fallbackBounds: Array,
        unsaved: Boolean,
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
        // Das Speichern hat wegen offener Abschnitte angehalten; der naechste Druck speichert.
        this.saveHeld = false;
        this.leaving = false;

        this.lines = L.layerGroup().addTo(this.map);
        this.hits = L.layerGroup().addTo(this.map);
        this.markers = L.layerGroup().addTo(this.map);
        this.preview = L.polyline([], { color: ROUTE_COLOR, weight: 2, dashArray: '4 6', interactive: false }).addTo(this.map);
        // Die Stelle der Route, auf die der Zeiger im Hoehenprofil zeigt; entsteht mit dem ersten Zeigen.
        this.profileMarker = null;
        this.profileShown = readProfileSwitch();

        this.model = RouteModel.fromSaved(this.readFields());
        removeForeignDrafts(this.draftKeyValue);
        this.drafts = new DraftKeeper({ key: this.draftKeyValue, state: () => this.model.toSaved(), delay: DRAFT_DELAY_MILLISECONDS });
        // Das Formular kam abgelehnt zurueck (Drossel, Fehler): Die Felder tragen den abgeschickten
        // Stand, gespeichert ist er nicht. Der Entwurf gleicht ihm dann, restoreDraft() saehe nichts.
        this.dirty = this.unsavedValue && this.model.waypoints.length > 0;
        this.restoreDraft();

        // Nur ein ungespeicherter Stand wird von selbst weitergeschrieben (DraftKeeper.record()).
        if (this.dirty) {
            this.drafts.touch();
        }

        this.queue = new SegmentQueue({
            pending: () => this.model.pending(),
            resolve: (id, points) => this.resolveSegment(id, points),
            request: segmentRequester({
                fetch: (url, options) => fetch(url, options),
                url: this.segmentUrlValue,
                csrf: this.csrfValue,
                decode: (polyline) => polylineEncoded.decode(polyline),
            }),
            profile: () => this.model.profile,
            preference: () => this.model.preference,
            // „Viele Hoehenmeter“: Der Server nimmt dann nur einen Abschnitt je Aufruf an.
            batchSize: (preference) => (PREFERENCE_HILLY === preference ? 1 : 8),
            onChange: () => this.onQueueChange(),
        });

        this.onMapClick = this.onMapClick.bind(this);
        this.onPreClick = this.onPreClick.bind(this);
        this.onGeocodingResult = this.onGeocodingResult.bind(this);
        this.onPlaceSuggestContext = this.onPlaceSuggestContext.bind(this);
        this.onKeyDown = this.onKeyDown.bind(this);
        this.onBeforeUnload = this.onBeforeUnload.bind(this);
        this.onPageHide = () => this.drafts.leave();
        this.onPageShow = this.onPageShow.bind(this);
        this.onVisibilityChange = () => {
            if ('hidden' === document.visibilityState) {
                this.drafts.hide();
            }
        };
        // Wer die Seite nach dem Zurueck-Pfeil noch bedient, ist geblieben.
        this.onStay = () => this.drafts.keep();
        this.onTouch = () => {
            this.touched = true;
        };
        // Womit zuletzt gezeigt wurde: Nur die Maus loescht per Rechtsklick.
        this.onPointerType = (event) => {
            this.pointerType = event.pointerType;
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
        // In der Fangphase: Leaflet haelt das Ereignis an manchen Elementen auf.
        this.mapTarget.addEventListener('pointerdown', this.onPointerType, { capture: true, passive: true });
        this.mapTarget.addEventListener('wheel', this.onTouch, { passive: true });
        document.addEventListener('geocoding-result', this.onGeocodingResult);
        document.addEventListener('place-suggest-context', this.onPlaceSuggestContext);
        document.addEventListener('keydown', this.onKeyDown);
        // In der Fangphase: vor dem Klick auf den Zurueck-Pfeil, der danach verwirft.
        document.addEventListener('pointerdown', this.onStay, { capture: true, passive: true });
        document.addEventListener('keydown', this.onStay, { capture: true, passive: true });
        document.addEventListener('visibilitychange', this.onVisibilityChange);
        window.addEventListener('beforeunload', this.onBeforeUnload);
        window.addEventListener('pagehide', this.onPageHide);
        window.addEventListener('pageshow', this.onPageShow);

        // Vor dem ersten Zeichnen, weil render() den Knopf schaltet; und vor Heatmap und
        // Standort angelegt, steht er in der Ecke direkt ueber den Zoom-Knoepfen.
        this.fitButton = iconControl({
            position: 'bottomright',
            className: 'map-fit',
            title: 'Route einpassen',
            icon: 'route',
            onClick: () => this.fit(),
        }).addTo(this.map);

        this.fitToRoute();

        // Beim Oeffnen: Was noch nicht gerechnet ist, wird noch einmal versucht.
        this.kick();
        this.render();

        // Waechst das Bedienfeld nach dem Einpassen (Meldung, Hoehenprofil), verdeckt es auf
        // schmalen Schirmen die Route: Dann wird noch einmal eingepasst.
        this.free = this.freeArea();
        this.map.on('resize', () => {
            this.free = this.freeArea();
        });

        if ('undefined' !== typeof ResizeObserver) {
            this.panelObserver = new ResizeObserver(() => this.onPanelResize());
            this.panelObserver.observe(this.panelTarget);
        }

        this.heat = new ActivityHeatUnderlay(this.map, this.heatUrlsValue, {
            // Unten rechts wie die Zoom-Knoepfe: Oben liegt auf dem Telefon das Bedienfeld darueber.
            position: 'bottomright',
            // Eine neue Route beginnt dort, wo man sonst faehrt — solange niemand die Karte angefasst hat.
            onFirstLines: (bounds) => {
                if (!this.map || !bounds.isValid()) {
                    return;
                }

                // Gemerkt in jedem Fall: Dorthin fuehrt der Knopf, solange es keine Route gibt.
                this.homeBounds = bounds;

                if (!this.touched && !this.model.waypoints.length) {
                    this.map.fitBounds(bounds, { ...this.padding(), maxZoom: HOME_MAX_ZOOM });
                }

                this.updateFitButton();
            },
        }).addTo();

        // Eine leere Route ohne Heatmap begaenne sonst auf der Uebersicht des Landes.
        if (!this.model.waypoints.length && !(this.heatUrlsValue.length && this.heat.enabled)) {
            const fallback = this.fallbackBounds();

            if (fallback) {
                this.map.fitBounds(fallback, { ...this.padding(), maxZoom: HOME_MAX_ZOOM });
            }
        }

        // Nach der Heatmap angelegt, steht der Knopf in der Ecke darueber.
        this.locator = new LocateControl(this.map, {
            position: 'bottomright',
            fitOptions: () => this.padding(),
            onLocate: () => {
                this.touched = true;
            },
        }).addTo();
    }

    disconnect() {
        if (this.panelObserver) {
            this.panelObserver.disconnect();
            this.panelObserver = null;
        }

        if (this.drafts) {
            this.drafts.stop();
        }

        if (this.queue) {
            this.queue.stop();
        }

        if (this.locator) {
            this.locator.remove();
            this.locator = null;
        }

        if (this.heat) {
            this.heat.remove();
            this.heat = null;
        }

        this.clearCandidate();

        if (this.fitButton) {
            this.fitButton.remove();
            this.fitButton = null;
        }

        if (this.chart) {
            this.chart.destroy();
            this.chart = null;
        }

        this.mapTarget.removeEventListener('pointerdown', this.onTouch);
        this.mapTarget.removeEventListener('pointerdown', this.onPointerType, { capture: true });
        this.mapTarget.removeEventListener('wheel', this.onTouch);
        document.removeEventListener('geocoding-result', this.onGeocodingResult);
        document.removeEventListener('place-suggest-context', this.onPlaceSuggestContext);
        document.removeEventListener('keydown', this.onKeyDown);
        document.removeEventListener('pointerdown', this.onStay, { capture: true });
        document.removeEventListener('keydown', this.onStay, { capture: true });
        document.removeEventListener('visibilitychange', this.onVisibilityChange);
        window.removeEventListener('beforeunload', this.onBeforeUnload);
        window.removeEventListener('pagehide', this.onPageHide);
        window.removeEventListener('pageshow', this.onPageShow);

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
        this.saveHeld = false;
        // Waehrend das Speichern auf offene Abschnitte wartet: Dieser Stand wird nicht abgeschickt.
        this.changedWhileSaving = true;
        this.map.closePopup();
        // Wer die Route aendert, hat sich fuer oder gegen den Suchtreffer entschieden.
        this.clearCandidate();
        this.kick();
        this.render();
        this.drafts.schedule();
    }

    // Stoesst die Warteschlange an. Was sie dabei sofort meldet, zeichnet der Aufrufer selbst.
    kick(again = false) {
        if (!this.routingValue) {
            return Promise.resolve();
        }

        this.quiet = true;

        try {
            return again ? this.queue.retry() : this.queue.kick();
        } finally {
            this.quiet = false;
        }
    }

    // Die Warteschlange meldet: Abschnitte gerechnet, oder ihr Zustand ist ein anderer.
    onQueueChange() {
        if (this.quiet || !this.map) {
            return;
        }

        this.render();

        if (this.resolved) {
            this.resolved = false;
            // Kein schedule(): Ein Abschnitt, der von selbst ankommt, hebt kein Verwerfen auf —
            // und geschrieben wird er nur, wenn der Stand ohnehin ungespeichert ist.
            this.drafts.record();
        }
    }

    // „Erneut versuchen“: fragt alle offenen Abschnitte noch einmal an.
    retry() {
        this.saveHeld = false;
        this.kick(true);
        this.render();
    }

    // Nach abgelaufener Sitzung. Der Stand liegt als Entwurf im Browser und ist nach dem Anmelden wieder da.
    reload() {
        this.drafts.keep();
        this.drafts.flush();
        this.leaving = true;
        window.location.reload();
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

    // Die Streckenfuehrung; gerechnet wird damit wie nach einem Profilwechsel neu.
    changePreference() {
        this.change(() => this.model.setPreference(this.preferenceTarget.value));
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
        const hit = searchHit(event.detail);

        if (!this.map || !hit) {
            return;
        }

        this.touched = true;

        // Auch ein Ort ohne Grenzen wird eingepasst, nicht zentriert: Die Kartenmitte kann
        // unter dem Bedienfeld liegen, und der Treffer soll sich anklicken lassen.
        const frame = hitFrame(hit, this.map.getZoom());

        this.map.fitBounds(frame.bounds, { ...this.padding(), maxZoom: frame.maxZoom });

        this.showCandidate(hit.place);
    }

    // Der Treffer der Ortssuche als vorlaeufiger Punkt: Ein Klick darauf haengt genau diesen
    // Ort an die Route. Er gehoert weder zum Modell noch zum Entwurf noch zu „Rueckgaengig“.
    showCandidate(place) {
        this.clearCandidate();

        const marker = L.marker(place, {
            icon: L.divIcon({
                className: 'route-editor__waypoint route-editor__waypoint--candidate',
                html: '<span><i class="far fa-plus" aria-hidden="true"></i></span>',
                iconSize: [32, 32],
                iconAnchor: [16, 16],
            }),
            title: CANDIDATE_TITLE,
            alt: CANDIDATE_TITLE,
            keyboard: true,
            zIndexOffset: 1000,
            // Der Klick endet hier: Die Karte setzte sonst einen zweiten Punkt unter dem Zeiger.
            bubblingMouseEvents: false,
        });

        const take = () => {
            // Ein Doppelklick traefe mit dem zweiten Klick den neuen Stuetzpunkt (oeffnete dessen
            // Popup) oder die Karte (setzte einen weiteren Punkt).
            this.clicksPausedUntil = performance.now() + DOUBLE_CLICK_MILLISECONDS;
            this.lastClick = { time: performance.now(), point: this.map.latLngToContainerPoint(place) };
            this.change(() => this.model.append([place[0], place[1]], this.defaultMode));
        };

        marker.on('click', () => {
            // „preclick“ erreicht die Karte auch von hier, „click“ nicht: Zurueckgesetzt wird deshalb selbst.
            const closingPopup = this.closingPopup;

            this.closingPopup = false;

            if (!closingPopup) {
                take();
            }
        });
        // Leaflet macht den Marker erreichbar, wertet die Eingabetaste aber nur fuer Popups aus.
        marker.on('keypress', (event) => {
            if ('Enter' === event.originalEvent.key) {
                take();
            }
        });

        marker.addTo(this.map);
        // Bei einem divIcon wirkt `alt` nicht; den Namen fuer Vorleseprogramme traegt das Element.
        marker.getElement()?.setAttribute('aria-label', CANDIDATE_TITLE);
        this.candidate = marker;
    }

    clearCandidate() {
        if (this.candidate) {
            this.candidate.remove();
            this.candidate = null;
        }
    }

    // Die Ortsvorschlaege (place_suggest_controller.js) fragen vor jeder Anfrage, wohin die
    // Karte gerade sieht: Treffer in der Naehe stehen dann vorn.
    onPlaceSuggestContext(event) {
        if (!this.map || !event.detail) {
            return;
        }

        const center = this.map.getCenter();
        event.detail.lat = center.lat;
        event.detail.lon = center.lng;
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

        const routing = this.queue.status();

        this.model.segments.forEach((segment, index) => {
            const look = segmentLook(segment.pending ? (routing.states.get(segment.id) || '') : null);
            const style = { interactive: false, lineJoin: 'round' };

            L.polyline(segment.points, { ...style, color: ROUTE_CASING, weight: 9, opacity: look.casing }).addTo(this.lines);
            L.polyline(segment.points, { ...style, color: look.color, weight: 5, opacity: 1, dashArray: look.dashArray, lineCap: look.lineCap, className: look.className }).addTo(this.lines);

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
        this.updateRouting(routing);
        this.updateProfile();
    }

    // Laufzeichen und Meldung im Bedienfeld.
    updateRouting(status) {
        const notice = routingNotice(status);

        this.busyTarget.hidden = !notice.busy;
        // Nur bei Wechsel schreiben: Vorleseprogramme sagen jede Aenderung der Zeile an.
        setText(this.busyTextTarget, notice.busy ? BUSY_TEXT : '');
        setText(this.statusTextTarget, notice.text);
        this.statusTarget.hidden = '' === notice.text;
        this.retryTarget.hidden = ACTION_RETRY !== notice.action;
        this.reloadTarget.hidden = ACTION_RELOAD !== notice.action;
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

        marker.on('click', () => {
            // Nicht gleich nach dem Loslassen und nicht als zweiter Klick auf den uebernommenen Suchtreffer.
            if (performance.now() >= (this.clicksPausedUntil || 0)) {
                this.openPopup(index);
            }
        });

        // Rechtsklick loescht ohne Umweg ueber das Popup. Nur mit der Maus: Langes Druecken auf dem
        // Telefon ist der Anfang des Ziehens.
        marker.on('contextmenu', (event) => {
            if ('mouse' !== this.pointerType || this.dragging || event.originalEvent?._simulated) {
                return;
            }

            this.change(() => this.model.remove(index, this.defaultMode));
        });

        return marker;
    }

    // Am Stuetzpunkt gibt es nur das Loeschen.
    openPopup(index) {
        const content = document.createElement('div');
        content.className = 'route-editor__popup';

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

        // Rechnet die Warteschlange nach dem Anhalten doch noch alles fertig, ist nichts mehr „trotzdem“.
        const save = saveButton({ held: this.saveHeld, open: this.model.pending().length });

        this.saveHeld = save.held;
        setText(this.saveTarget, save.label);

        const kilometers = this.model.distance() / 1000;
        this.distanceTarget.textContent = `${kilometers.toLocaleString('de-DE', { minimumFractionDigits: 1, maximumFractionDigits: 1 })}\u00a0km`;

        this.updateFitButton();
    }

    // ---------- Hoehenprofil ----------

    // Anstieg und Kurve gibt es erst, wenn Abschnitte Hoehen mitbringen —
    // gerade gezeichnete haben keine.
    updateProfile() {
        const profile = routeProfile(this.model);
        const shown = Boolean(profile.series) && this.profileShown;

        // Die Zahlen haengen nicht am Schalter.
        this.ascentTarget.textContent = profile.series ? climbText('↑', profile.ascent) : '';
        this.descentTarget.textContent = profile.series ? climbText('↓', profile.descent) : '';

        this.profileSeries = profile.series;
        this.profileToggleTarget.disabled = !profile.series;
        this.profileToggleTarget.setAttribute('aria-pressed', shown ? 'true' : 'false');
        this.profileToggleTarget.classList.toggle('active', shown);
        this.chartTarget.hidden = !shown;
        this.hideProfileMarker();

        // Ausgeblendet wird Chart.js gar nicht erst geholt.
        if (shown) {
            this.drawProfile();
        }
    }

    toggleProfile() {
        this.profileShown = !this.profileShown;
        writeProfileSwitch(this.profileShown);
        this.updateProfile();

        // Die Kurve war ohne Flaeche, solange das Feld ausgeblendet war.
        if (this.profileShown) {
            this.chart?.resize();
        }
    }

    async drawProfile() {
        const pending = this.chartModule = this.chartModule || import('../../lib/series_chart');

        let charts;

        try {
            charts = await pending;
        } catch (error) {
            // Ohne Kurve laesst sich weiter zeichnen. Der naechste Anlass versucht es noch einmal;
            // der Schalter und was dazu gemerkt ist, bleiben, wie sie sind. Der Vergleich, weil
            // mehrere Aufrufe auf dasselbe Nachladen warten: Nur dieses wird vergessen.
            if (this.chartModule === pending) {
                this.chartModule = null;
            }

            return;
        }

        // Inzwischen kann die Seite verlassen, die Route ohne Hoehen oder die Kurve ausgeblendet sein.
        if (!this.map || !this.profileSeries || !this.profileShown) {
            return;
        }

        const { distance, elevation } = this.profileSeries;

        if (this.chart) {
            charts.updateSeriesChart(this.chart, distance, elevation);

            return;
        }

        this.chart = charts.createSeriesChart(this.chartTarget, charts.ELEVATION_ROW, distance, elevation, {
            height: wideScreen() ? ELEVATION_CHART_HEIGHT : ELEVATION_CHART_HEIGHT_NARROW,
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

        this.profileMarker = placeProfileMarker(this.map, this.profileMarker, place);
    }

    hideProfileMarker() {
        this.profileMarker?.remove();
    }

    fitToRoute() {
        const bounds = this.routeBounds();

        if (bounds) {
            this.map.fitBounds(bounds, { ...this.padding(), maxZoom: ROUTE_MAX_ZOOM });
        }
    }

    // Die Grenzen der Route; null, solange sie keinen Punkt hat.
    routeBounds() {
        if (!this.model.waypoints.length) {
            return null;
        }

        const bounds = L.latLngBounds([]);

        this.model.segments.forEach((segment) => segment.points.forEach((point) => bounds.extend([point[0], point[1]])));
        this.model.waypoints.forEach((waypoint) => bounds.extend(waypoint));

        return bounds;
    }

    // Die Gegend der zuletzt geaenderten Route, wie der Server sie mitgibt; null ohne brauchbare Angabe.
    fallbackBounds() {
        const corners = this.fallbackBoundsValue;

        if (2 !== corners.length || !corners.every((corner) => Array.isArray(corner) && 2 === corner.length && corner.every(Number.isFinite))) {
            return null;
        }

        const bounds = L.latLngBounds(corners);

        return bounds.isValid() ? bounds : null;
    }

    // Worauf der Knopf einpasst: die Route, sonst der Ausgangsausschnitt; null, wenn es keinen gibt.
    fitTarget() {
        const route = this.routeBounds();

        if (route) {
            return { bounds: route, maxZoom: ROUTE_MAX_ZOOM };
        }

        const home = this.homeBounds || this.fallbackBounds();

        return home ? { bounds: home, maxZoom: HOME_MAX_ZOOM } : null;
    }

    // Der Knopf „Route einpassen“.
    fit() {
        const target = this.fitTarget();

        if (!target) {
            return;
        }

        // Danach springt die Karte nicht mehr von selbst auf die Heatmap.
        this.touched = true;
        this.map.fitBounds(target.bounds, { ...this.padding(), maxZoom: target.maxZoom });
    }

    // Ohne Ziel ist der Knopf grau und tut nichts.
    updateFitButton() {
        const button = this.fitButton?.button;

        if (!button) {
            return;
        }

        const off = null === this.fitTarget();

        button.classList.toggle('map-fit--off', off);

        if (off) {
            button.setAttribute('aria-disabled', 'true');
        } else {
            button.removeAttribute('aria-disabled');
        }
    }

    // Das Bedienfeld schwebt ueber der Karte; eingepasst wird in den freien Teil daneben oder darunter.
    padding() {
        return {
            paddingTopLeft: freePadding(this.panelTarget, this.element, 30),
            paddingBottomRight: FIT_PADDING_BOTTOM_RIGHT,
        };
    }

    // Der freie Teil der Karte in Pixeln, wie padding() ihn laesst. Die Liste der Ortsvorschlaege
    // zaehlt nicht mit: Sie klappt nur kurz auf, und danach passte der Ausschnitt nicht mehr.
    freeArea() {
        const panel = this.panelTarget;
        const list = panel.querySelector('.place-suggest');
        const [left, top] = freePadding({
            offsetLeft: panel.offsetLeft,
            offsetTop: panel.offsetTop,
            offsetWidth: panel.offsetWidth,
            offsetHeight: panel.offsetHeight - (list ? list.offsetHeight : 0),
        }, this.element, 30);

        return {
            left,
            top,
            right: this.element.clientWidth - FIT_PADDING_BOTTOM_RIGHT[0],
            bottom: this.element.clientHeight - FIT_PADDING_BOTTOM_RIGHT[1],
        };
    }

    // Das Bedienfeld hat seine Groesse geaendert. Lag die Route ganz im freien Teil und jetzt
    // nicht mehr, wird neu eingepasst — nie naeher heran als bisher. Wer selbst herangezoomt
    // hat, behaelt seinen Ausschnitt.
    onPanelResize() {
        if (!this.map) {
            return;
        }

        const before = this.free;
        const after = this.freeArea();
        this.free = after;

        const bounds = this.routeBounds();

        if (!bounds || !before || this.dragging) {
            return;
        }

        const northWest = this.map.latLngToContainerPoint(bounds.getNorthWest());
        const southEast = this.map.latLngToContainerPoint(bounds.getSouthEast());
        const box = { left: northWest.x, top: northWest.y, right: southEast.x, bottom: southEast.y };

        if (coveredByPanel(box, before, after)) {
            this.map.fitBounds(bounds, { ...this.padding(), maxZoom: Math.min(ROUTE_MAX_ZOOM, this.map.getZoom()) });
        }
    }

    // ---------- Formular ----------

    readFields() {
        return {
            polyline: this.polylineTarget.value,
            elevations: parseJson(this.elevationsTarget.value),
            waypoints: parseJson(this.waypointsTarget.value),
            profile: this.profileTarget.value,
            preference: this.preferenceTarget.value,
        };
    }

    writeFields() {
        const saved = this.model.toSaved();

        // Ein einzelner Punkt ist noch keine Route.
        this.polylineTarget.value = this.model.waypoints.length > 1 ? saved.polyline : '';
        this.waypointsTarget.value = JSON.stringify(saved.waypoints);
        this.elevationsTarget.value = saved.elevations ? JSON.stringify(saved.elevations) : '';

        // Auch nach „Rueckgaengig“ zeigen die Auswahlen Profil und Streckenfuehrung der Route.
        this.profileTarget.value = saved.profile;
        this.preferenceTarget.value = saved.preference;
        // Bei der kuerzesten Strecke wirkt das Profil nicht. Zum Absenden ist die Auswahl wieder
        // frei: Ein gesperrtes Feld reist nicht mit, und der Server setzte dann sein Standardprofil.
        this.profileTarget.disabled = PREFERENCE_SHORTEST === saved.preference && !this.submitting;
    }

    async submit(event) {
        if (this.submitting || this.model.waypoints.length < 2) {
            event.preventDefault();

            return;
        }

        // Nichts offen, kein Dienst, die Sitzung ist abgelaufen (dann fragt niemand mehr),
        // oder das Speichern hat schon einmal angehalten und der Stand war zu sehen.
        if (!this.model.pending().length || !this.routingValue || this.saveHeld || PHASE_EXPIRED === this.queue.status().phase) {
            this.finishSubmit();

            return;
        }

        // Vor dem Speichern noch einmal versuchen, was nicht gerechnet ist, und auf
        // laufende Rechnungen warten. Das Laufzeichen zeigt es.
        event.preventDefault();
        this.submitting = true;
        this.changedWhileSaving = false;
        this.kick(true);
        this.render();

        await Promise.race([
            this.queue.kick(),
            new Promise((resolve) => {
                setTimeout(resolve, SAVE_WAIT_MILLISECONDS);
            }),
        ]);

        if (!this.map) {
            return;
        }

        // Bleibt etwas offen, wird nicht still gespeichert: Meldung und Linien zeigen
        // es, und erst der naechste Druck auf den Knopf speichert. Wer waehrend des
        // Wartens weitergezeichnet (oder geleert) hat, speichert mit dem naechsten Druck.
        const outcome = saveOutcome({
            points: this.model.waypoints.length,
            open: this.model.pending().length,
            changed: this.changedWhileSaving,
        });

        if (SAVE_HOLD === outcome || SAVE_STAY === outcome) {
            this.submitting = false;
            this.saveHeld = SAVE_HOLD === outcome;
            this.render();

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
        this.drafts.keep();
        this.drafts.flush();
    }

    onBeforeUnload(event) {
        const prompts = this.dirty && !this.submitting && !this.leaving;

        // Nur dieses Ereignis sagt, dass der Browser nachfragt — und nur mit ungespeichertem Stand tut er es.
        this.drafts.asking(prompts);

        if (prompts) {
            event.preventDefault();
            event.returnValue = '';
        }
    }

    // ---------- Entwurf ----------
    // Der ungespeicherte Stand im Browser, siehe lib/route_draft.js.

    // Geschrieben und verworfen wird ueber den DraftKeeper (this.drafts).

    // Der Zurueck-Pfeil. Der Link fuehrt wie jeder andere hinaus, die Rueckfrage stellt der
    // Browser (onBeforeUnload); hier wird nur gemerkt, dass danach nichts bleiben soll.
    discard(event) {
        // Ein Klick, der einen neuen Tab oeffnet, verlaesst den Editor nicht; und waehrend des
        // Speicherns fragt der Browser nicht nach, dann wird auch nichts verworfen.
        if (this.submitting || 0 !== event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }

        this.drafts.discard();
    }

    // Die Seite kommt aus dem Verlaufsspeicher des Browsers zurueck.
    onPageShow(event) {
        if (!event.persisted) {
            return;
        }

        // Nach dem Speichern: Die Ansicht hat den Entwurf geloescht, und was hier steht, ist
        // abgeschickt. Neu geladen zeigt die Seite den gespeicherten Stand.
        if (this.submitting) {
            this.leaving = true;
            window.location.reload();

            return;
        }

        // Was zu sehen ist, steht wieder im Entwurf — auch nach einem bestaetigten Verwerfen.
        this.drafts.keep();
        this.leaving = false;

        if (this.dirty) {
            this.drafts.flush();
        }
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
        // Ebenso die Streckenfuehrung: Aeltere Entwuerfe nennen keine.
        const preference = Array.from(this.preferenceTarget.options).some((option) => option.value === draft.preference) ? draft.preference : current.preference;

        if (draft.polyline === current.polyline && JSON.stringify(draft.waypoints) === JSON.stringify(current.waypoints)
            && profile === current.profile && preference === current.preference) {
            return;
        }

        this.model.adopt(RouteModel.fromSaved({ ...draft, profile, preference }));
        this.dirty = true;
    }

    // ---------- Routing ----------

    resolveSegment(id, points) {
        const found = this.model.resolve(id, points);

        // Gezeichnet wird, wenn die Warteschlange den Stapel meldet (onQueueChange).
        if (found) {
            this.resolved = true;
        }

        return found;
    }
}

function setText(element, text) {
    if (element.textContent !== text) {
        element.textContent = text;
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

function climbText(arrow, meters) {
    return null === meters ? '' : `${arrow}\u00a0${Math.round(meters).toLocaleString('de-DE')}\u00a0m`;
}

function wideScreen() {
    return window.matchMedia(WIDE_SCREEN).matches;
}

// Der Speicher kann fehlen oder gesperrt sein (privates Fenster): dann gilt die Vorgabe —
// an, wo neben dem Bedienfeld Platz fuer die Karte bleibt, auf dem Telefon aus.
function readProfileSwitch() {
    let stored = null;

    try {
        stored = window.localStorage.getItem(PROFILE_STORAGE_KEY);
    } catch (error) {
        // Dann gilt die Vorgabe.
    }

    return null === stored ? wideScreen() : '0' !== stored;
}

function writeProfileSwitch(shown) {
    try {
        window.localStorage.setItem(PROFILE_STORAGE_KEY, shown ? '1' : '0');
    } catch (error) {
        // Dann eben nur fuer diese Seite.
    }
}
