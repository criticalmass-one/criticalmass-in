import BaseMapController from './base_map_controller';
import L from 'leaflet';
import 'leaflet-extra-markers';
import 'leaflet-extra-markers/dist/css/leaflet.extra-markers.min.css';
import polylineEncoded from 'polyline-encoded';
import { fromFields, nudge, positionAt, samePosition, toFields } from '../../lib/photo_positions';

const ARROWS = {
    ArrowUp: [0, 1],
    ArrowDown: [0, -1],
    ArrowLeft: [-1, 0],
    ArrowRight: [1, 0],
};

// Ein Tastenschritt in Bildpunkten.
const KEY_STEP = 10;

/**
 * Ein Foto auf der Karte verorten: Klick oder Tippen setzt den Marker, Ziehen
 * und die Pfeiltasten verschieben ihn. Die Tracks und der Routenverlauf der
 * Tour liegen zur Orientierung darunter. Ohne Position gibt es keinen Marker
 * und leere Felder — nie einen Platzhalter.
 */
/* stimulusFetch: 'lazy' */
export default class extends BaseMapController {
    static targets = ['map', 'latitude', 'longitude', 'remove', 'save'];

    static values = {
        ...BaseMapController.values,
        // [{polyline, color}], die sichtbaren Tracks der Tour
        lines: Array,
        // Der Routenverlauf der Tour als kodierte Polylinie; leer, wenn es keinen gibt.
        route: String,
    };

    get mapElement() {
        return this.mapTarget;
    }

    connect() {
        super.connect();

        this.initial = fromFields(this.latitudeTarget.value, this.longitudeTarget.value);
        this.position = this.initial;
        this.marker = null;

        const orientation = this.addOrientation();

        if (this.position) {
            this.showMarker();
        }

        this.fitView(orientation);

        this.map.on('click', (event) => this.moveTo(positionAt(event.latlng.lat, event.latlng.lng)));

        this.refresh();
    }

    disconnect() {
        this.marker = null;
        super.disconnect();
    }

    remove() {
        this.moveTo(null);
    }

    moveTo(position) {
        this.position = position;

        if (position) {
            this.showMarker();
        } else if (this.marker) {
            this.marker.remove();
            this.marker = null;
        }

        this.refresh();
    }

    showMarker() {
        const place = [this.position.latitude, this.position.longitude];

        if (this.marker) {
            this.marker.setLatLng(place);

            return;
        }

        this.marker = L.marker(place, {
            draggable: true,
            autoPan: true,
            title: 'Foto',
            zIndexOffset: 1000,
            icon: L.ExtraMarkers.icon({
                icon: 'fa-camera',
                markerColor: 'yellow',
                shape: 'square',
                prefix: 'fas',
            }),
        }).addTo(this.map);

        this.marker.on('dragend', () => {
            const { lat, lng } = this.marker.getLatLng();

            this.moveTo(positionAt(lat, lng));
        });

        const element = this.marker.getElement();

        if (element) {
            element.setAttribute('aria-label', 'Position des Fotos');
            element.addEventListener('keydown', (event) => this.onMarkerKey(event));
        }
    }

    onMarkerKey(event) {
        const direction = ARROWS[event.key];

        if (!direction || !this.position) {
            return;
        }

        // Sonst verschiebt dieselbe Taste auch den Kartenausschnitt.
        event.preventDefault();
        event.stopPropagation();

        const moved = nudge(this.position, direction[0], direction[1], this.keyStep());

        if (moved) {
            this.moveTo(moved);
            this.map.panInside([moved.latitude, moved.longitude], { padding: [40, 40] });
        }
    }

    // So viele Breitengrade, wie ein Tastenschritt auf dem Bildschirm misst.
    keyStep() {
        const point = this.map.latLngToContainerPoint([this.position.latitude, this.position.longitude]);
        const above = this.map.containerPointToLatLng([point.x, point.y - KEY_STEP]);

        return Math.abs(above.lat - this.position.latitude);
    }

    addOrientation() {
        const group = L.featureGroup();

        if (this.routeValue) {
            this.addLine(group, this.routeValue, { color: '#0d6efd', weight: 6, opacity: 0.55 });
        }

        for (const line of this.linesValue) {
            if (line && typeof line.polyline === 'string') {
                this.addLine(group, line.polyline, { color: this.normalizeColor(line.color) || '#337ab7', weight: 3 });
            }
        }

        return group.addTo(this.map);
    }

    addLine(group, polyline, style) {
        let latLngs;

        try {
            latLngs = polylineEncoded.decode(polyline);
        } catch (error) {
            return;
        }

        if (latLngs.length >= 2) {
            // Nicht anklickbar: Ein Klick auf eine Linie soll den Marker setzen.
            L.polyline(latLngs, { ...style, interactive: false }).addTo(group);
        }
    }

    fitView(orientation) {
        const bounds = orientation.getBounds();

        if (this.position) {
            bounds.extend([this.position.latitude, this.position.longitude]);
        }

        if (!bounds.isValid()) {
            return;
        }

        if (orientation.getLayers().length === 0) {
            this.map.setView(bounds.getCenter(), 16);

            return;
        }

        this.map.fitBounds(bounds, { padding: [30, 30], maxZoom: 17 });
    }

    refresh() {
        const fields = toFields(this.position);

        this.latitudeTarget.value = fields.latitude;
        this.longitudeTarget.value = fields.longitude;

        if (this.hasRemoveTarget) {
            this.removeTarget.disabled = !this.position;
        }

        if (this.hasSaveTarget) {
            this.saveTarget.disabled = samePosition(this.initial, this.position);
        }
    }
}
