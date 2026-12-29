import BaseMapController from './base_map_controller';
import L from 'leaflet';
import { changedPositions, fromFields, insertIndex, nudge, positionAt, samePosition } from '../../lib/photo_positions';
import { addOrientation, degreesPerPixels } from '../../lib/placement_layers';

const ARROWS = {
    ArrowUp: [0, 1],
    ArrowDown: [0, -1],
    ArrowLeft: [-1, 0],
    ArrowRight: [1, 0],
};

// Ein Tastenschritt in Bildpunkten.
const KEY_STEP = 10;

// Vorschaubild mit Spitze; die Spitze unten in der Mitte zeigt auf den Ort.
const ICON_SIZE = [44, 52];
const ICON_ANCHOR = [22, 52];

/**
 * Die Fotos einer Tour auf der Karte verorten. Jedes Foto mit Position hat
 * einen Marker, der sich ziehen laesst; ein Foto ohne Position wird in der
 * Liste gewaehlt und mit einem Klick oder Tippen auf die Karte gesetzt.
 * Gespeichert werden nur die Fotos, deren Position sich geaendert hat.
 */
/* stimulusFetch: 'lazy' */
export default class extends BaseMapController {
    static targets = ['map', 'item', 'unplaced', 'placed', 'unplacedCount', 'placedCount', 'positions', 'remove', 'reset', 'save', 'changedCount'];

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
        this.photos = new Map();
        this.selected = null;
        this.submitting = false;

        // Ohne eigene Fotos gibt es weder Karte noch Formular.
        if (!this.hasMapTarget) {
            return;
        }

        super.connect();

        for (const item of this.itemTargets) {
            const id = Number(item.dataset.photoId);

            if (!Number.isSafeInteger(id) || id <= 0 || this.photos.has(id)) {
                continue;
            }

            const initial = fromFields(item.dataset.latitude || '', item.dataset.longitude || '');

            this.photos.set(id, { id, item, order: Number(item.dataset.order) || 0, initial, position: initial, marker: null });
        }

        const orientation = addOrientation(this.map, this.linesValue, this.routeValue, (color) => this.normalizeColor(color));

        for (const photo of this.photos.values()) {
            if (photo.position) {
                this.showMarker(photo);
            }
        }

        this.fitView(orientation);

        this.map.on('click', (event) => this.onMapClick(event));

        this.onBeforeUnload = (event) => {
            if (!this.submitting && this.changes().length > 0) {
                event.preventDefault();
                event.returnValue = '';
            }
        };
        window.addEventListener('beforeunload', this.onBeforeUnload);

        this.refresh();
    }

    disconnect() {
        if (this.onBeforeUnload) {
            window.removeEventListener('beforeunload', this.onBeforeUnload);
            this.onBeforeUnload = null;
        }

        if (this.map) {
            super.disconnect();
        }

        this.photos = new Map();
        this.selected = null;
    }

    // --- Bedienung ---

    select(event) {
        const photo = this.photos.get(Number(event.currentTarget.dataset.photoId));

        if (photo) {
            this.selectPhoto(photo, { reveal: true });
        }
    }

    selectPhoto(photo, { reveal = false } = {}) {
        this.selected = photo;

        if (reveal && photo.position) {
            const place = [photo.position.latitude, photo.position.longitude];

            if (this.map.getBounds().contains(place)) {
                this.map.panInside(place, { padding: [60, 60] });
            } else {
                this.map.setView(place, Math.max(this.map.getZoom(), 15));
            }
        }

        this.refresh();
    }

    onMapClick(event) {
        const photo = this.selected;

        // Nur ein Foto ohne Position wird per Klick gesetzt; ein Foto, das
        // schon auf der Karte liegt, verschiebt man an seinem Marker.
        if (!photo || photo.position) {
            return;
        }

        this.moveTo(photo, positionAt(event.latlng.lat, event.latlng.lng));
    }

    remove() {
        if (this.selected) {
            this.moveTo(this.selected, null);
        }
    }

    reset() {
        if (this.selected) {
            this.moveTo(this.selected, this.selected.initial);
        }
    }

    submit(event) {
        const changes = this.changes();

        if (changes.length === 0) {
            event.preventDefault();

            return;
        }

        this.positionsTarget.value = JSON.stringify(changes);
        this.submitting = true;
    }

    // --- Zustand ---

    moveTo(photo, position) {
        photo.position = position;

        if (position) {
            this.showMarker(photo);
        } else if (photo.marker) {
            photo.marker.remove();
            photo.marker = null;
        }

        this.sortIntoList(photo);
        this.refresh();
    }

    changes() {
        const all = [...this.photos.values()];
        const flat = (key) => all.map((photo) => ({
            id: photo.id,
            latitude: photo[key] ? photo[key].latitude : null,
            longitude: photo[key] ? photo[key].longitude : null,
        }));

        return changedPositions(flat('initial'), flat('position'));
    }

    // Haengt den Eintrag in die Liste, in die er jetzt gehoert, an seinen Platz in der Reihenfolge.
    sortIntoList(photo) {
        const list = photo.position ? this.placedTarget : this.unplacedTarget;
        const others = [...list.children].filter((child) => child !== photo.item);
        const index = insertIndex(others.map((child) => Number(child.dataset.order) || 0), photo.order);

        list.insertBefore(photo.item, others[index] || null);
    }

    refresh() {
        const changed = new Set(this.changes().map((change) => change.id));

        for (const photo of this.photos.values()) {
            const isSelected = photo === this.selected;
            const isChanged = changed.has(photo.id);

            photo.item.setAttribute('aria-pressed', isSelected ? 'true' : 'false');
            photo.item.classList.toggle('photo-relocate__item--selected', isSelected);
            photo.item.classList.toggle('photo-relocate__item--changed', isChanged);

            const element = photo.marker ? photo.marker.getElement() : null;

            if (element) {
                element.classList.toggle('photo-relocate__marker--selected', isSelected);
                element.classList.toggle('photo-relocate__marker--changed', isChanged);
                photo.marker.setZIndexOffset(isSelected ? 1000 : 0);
            }
        }

        const placed = [...this.photos.values()].filter((photo) => photo.position).length;

        this.placedCountTarget.textContent = String(placed);
        this.unplacedCountTarget.textContent = String(this.photos.size - placed);

        const selected = this.selected;

        this.removeTarget.disabled = !selected || !selected.position;
        this.resetTarget.disabled = !selected || samePosition(selected.initial, selected.position);
        this.saveTarget.disabled = changed.size === 0;
        this.changedCountTarget.textContent = String(changed.size);
        this.changedCountTarget.hidden = changed.size === 0;

        // Das Fadenkreuz zeigt, dass ein Klick jetzt ein Foto setzt.
        this.mapTarget.classList.toggle('photo-relocate__map--placing', !!selected && !selected.position);
    }

    // --- Karte ---

    showMarker(photo) {
        const place = [photo.position.latitude, photo.position.longitude];

        if (photo.marker) {
            photo.marker.setLatLng(place);

            return;
        }

        const label = photo.item.getAttribute('aria-label') || 'Foto';

        photo.marker = L.marker(place, {
            draggable: true,
            autoPan: true,
            title: label,
            alt: label,
            icon: L.divIcon({
                className: 'photo-relocate__marker',
                html: this.markerContent(photo),
                iconSize: ICON_SIZE,
                iconAnchor: ICON_ANCHOR,
            }),
        }).addTo(this.map);

        photo.marker.on('click', () => this.selectPhoto(photo));
        photo.marker.on('dragstart', () => this.selectPhoto(photo));
        photo.marker.on('dragend', () => {
            const { lat, lng } = photo.marker.getLatLng();

            this.moveTo(photo, positionAt(lat, lng));
        });

        const element = photo.marker.getElement();

        if (element) {
            element.setAttribute('aria-label', label);
            element.addEventListener('keydown', (event) => this.onMarkerKey(event, photo));
        }
    }

    // Das Vorschaubild des Listeneintrags, als Element gebaut statt als Zeichenkette.
    markerContent(photo) {
        const source = photo.item.querySelector('img');
        const image = document.createElement('img');

        image.alt = '';
        image.draggable = false;

        if (source) {
            image.src = source.currentSrc || source.src;
        }

        return image;
    }

    onMarkerKey(event, photo) {
        const direction = ARROWS[event.key];

        if (!direction || !photo.position) {
            return;
        }

        // Sonst verschiebt dieselbe Taste auch den Kartenausschnitt.
        event.preventDefault();
        event.stopPropagation();

        const moved = nudge(photo.position, direction[0], direction[1], degreesPerPixels(this.map, photo.position, KEY_STEP));

        if (moved) {
            this.selected = photo;
            this.moveTo(photo, moved);
            this.map.panInside([moved.latitude, moved.longitude], { padding: [40, 40] });
        }
    }

    fitView(orientation) {
        const bounds = orientation.getBounds();
        let markers = 0;

        for (const photo of this.photos.values()) {
            if (photo.position) {
                bounds.extend([photo.position.latitude, photo.position.longitude]);
                markers += 1;
            }
        }

        if (!bounds.isValid()) {
            return;
        }

        if (orientation.getLayers().length === 0 && markers === 1) {
            this.map.setView(bounds.getCenter(), 16);

            return;
        }

        this.map.fitBounds(bounds, { padding: [40, 60], maxZoom: 17 });
    }
}
