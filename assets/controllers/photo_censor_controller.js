import { Controller } from '@hotwired/stimulus';
import {
    HANDLES,
    canAdd,
    deletePlacement,
    isTap,
    isTooSmall,
    moveRect,
    normalizeRect,
    resizeRect,
    toFraction,
    toImageSpace,
} from '../lib/censor_areas';

// Kleinere Flaechen (in Bildpunkten der Anzeige) gelten als versehentliches Antippen.
const MIN_SIZE = 8;

// So weit darf ein Finger verrutschen, damit es noch als Antippen gilt.
const TAP_TOLERANCE = 6;

// Platz ueber oder unter der Flaeche fuer den Knopf zum Entfernen (28 px und Abstand).
const DELETE_ROOM = 36;

// Laedt das Bild nicht (die Bildroute ist gedrosselt), folgt ein zweiter Versuch.
const RETRY_DELAY = 15000;

const KEY_STEPS = {
    ArrowLeft: [-1, 0],
    ArrowRight: [1, 0],
    ArrowUp: [0, -1],
    ArrowDown: [0, 1],
};

/**
 * Flaechen auf einem Foto markieren, die beim Speichern unkenntlich gemacht
 * werden: auf freier Flaeche aufziehen, an der Flaeche verschieben, an den
 * Ecken die Groesse aendern, mit dem Kreuz oder Entf entfernen. Ein Weg fuer
 * Maus, Stift und Finger (Pointer Events).
 *
 * Das Kreuz entfernt nur beim Antippen. Beginnt dort ein Ziehen, verschiebt es
 * die Flaeche: Browser ordnen eine Beruehrung dem naechsten Knopf zu, kleine
 * Flaechen liessen sich sonst mit dem Finger nicht greifen.
 *
 * Die Flaechen liegen als Bruchteile des Bildes vor (assets/lib/censor_areas.js)
 * und werden erst beim Absenden in Bildpunkte der gezeigten Fassung umgerechnet.
 */
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static targets = ['form', 'frame', 'image', 'overlay', 'areas', 'width', 'height', 'save', 'clear', 'failed'];

    connect() {
        this.rects = [];
        this.elements = [];
        this.selected = null;
        this.drag = null;
        this.ready = false;

        this.retried = false;
        this.retryTimer = null;

        this.onImageLoad = () => this.enable();
        this.onImageError = () => this.imageFailed();

        this.imageTarget.addEventListener('load', this.onImageLoad);
        this.imageTarget.addEventListener('error', this.onImageError);

        // Der Controller wird nachgeladen: Das Bild kann laengst da sein — oder
        // laengst gescheitert.
        if (this.imageTarget.complete) {
            if (this.imageTarget.naturalWidth > 0) {
                this.enable();
            } else {
                this.imageFailed();
            }
        }
    }

    disconnect() {
        this.imageTarget.removeEventListener('load', this.onImageLoad);
        this.imageTarget.removeEventListener('error', this.onImageError);
        clearTimeout(this.retryTimer);
    }

    // Vor dem Laden ist die natuerliche Groesse des Bildes unbekannt.
    enable() {
        clearTimeout(this.retryTimer);
        this.ready = true;
        this.failedTarget.hidden = true;
        // Das Bild bleibt niedriger als das Fenster (siehe _photo_censor.scss).
        this.frameTarget.style.setProperty('--photo-censor-ratio', String(this.imageTarget.naturalWidth / this.imageTarget.naturalHeight));
        this.overlayTarget.classList.add('photo-censor__overlay--ready');
        this.refreshButtons();
    }

    // Ohne Bild gibt es nichts zu markieren: einmal von selbst neu versuchen,
    // sonst bleibt der Knopf zum Neuladen.
    imageFailed() {
        this.ready = false;
        this.overlayTarget.classList.remove('photo-censor__overlay--ready');
        this.failedTarget.hidden = false;
        this.refreshButtons();

        if (!this.retried) {
            this.retried = true;
            this.retryTimer = setTimeout(() => this.reloadImage(), RETRY_DELAY);
        }
    }

    reloadImage() {
        clearTimeout(this.retryTimer);

        const source = this.imageTarget.getAttribute('src');

        this.imageTarget.removeAttribute('src');
        this.imageTarget.setAttribute('src', source);
    }

    pointerDown(event) {
        if (!this.ready || this.drag || !event.isPrimary || (event.pointerType === 'mouse' && event.button !== 0)) {
            return;
        }

        const point = this.pointOf(event);
        const onDelete = event.target.closest('.photo-censor__delete') !== null;
        const handle = onDelete ? null : event.target.closest('[data-handle]');
        const area = event.target.closest('.photo-censor__area');

        if (area) {
            const index = this.elements.indexOf(area);

            // Die Flaeche bekommt den Fokus, damit Pfeiltasten und Entf sie treffen.
            area.focus({ preventScroll: true });
            this.select(index);
            this.drag = {
                pointerId: event.pointerId,
                type: handle ? 'resize' : 'move',
                handle: handle ? handle.dataset.handle : null,
                index,
                start: point,
                origin: { ...this.rects[index] },
                // Auf dem Kreuz begonnen: Erst die Bewegung entscheidet, ob
                // entfernt oder verschoben wird.
                onDelete,
                screen: { x: event.clientX, y: event.clientY },
                moved: !onDelete,
            };
        } else {
            if (!canAdd(this.rects)) {
                return;
            }

            this.rects.push({ x: point.x, y: point.y, width: 0, height: 0 });
            this.rebuild();
            this.select(this.rects.length - 1);
            this.drag = { pointerId: event.pointerId, type: 'draw', index: this.rects.length - 1, start: point, moved: true };
        }

        this.overlayTarget.setPointerCapture(event.pointerId);
        event.preventDefault();
    }

    pointerMove(event) {
        const drag = this.drag;

        if (!drag || drag.pointerId !== event.pointerId) {
            return;
        }

        const point = this.pointOf(event);

        if (!drag.moved) {
            if (isTap(drag.screen, { x: event.clientX, y: event.clientY }, TAP_TOLERANCE)) {
                return;
            }

            drag.moved = true;
        }

        if (drag.type === 'draw') {
            this.rects[drag.index] = normalizeRect(drag.start, point);
        } else if (drag.type === 'move') {
            this.rects[drag.index] = moveRect(drag.origin, point.x - drag.start.x, point.y - drag.start.y);
        } else {
            this.rects[drag.index] = resizeRect(drag.origin, drag.handle, point.x - drag.start.x, point.y - drag.start.y);
        }

        this.place(drag.index);
        event.preventDefault();
    }

    pointerUp(event) {
        this.finishDrag(event, false);
    }

    pointerCancel(event) {
        this.finishDrag(event, true);
    }

    finishDrag(event, cancelled) {
        const drag = this.drag;

        if (!drag || drag.pointerId !== event.pointerId) {
            return;
        }

        this.drag = null;

        if (this.overlayTarget.hasPointerCapture(event.pointerId)) {
            this.overlayTarget.releasePointerCapture(event.pointerId);
        }

        if (drag.type === 'draw') {
            if (cancelled || isTooSmall(this.rects[drag.index], this.displayedSize(), MIN_SIZE)) {
                this.remove(drag.index);

                return;
            }

            this.elements[drag.index]?.focus({ preventScroll: true });
        } else if (drag.onDelete && !drag.moved) {
            if (!cancelled) {
                this.remove(drag.index);

                return;
            }
        } else if (cancelled) {
            this.rects[drag.index] = drag.origin;
            this.place(drag.index);
        } else if (isTooSmall(this.rects[drag.index], this.displayedSize(), MIN_SIZE)) {
            // Auf nichts zusammengeschoben: Die Flaeche bleibt, wie sie war.
            this.rects[drag.index] = drag.origin;
            this.place(drag.index);
        }

        this.refreshButtons();
    }

    keyDown(event) {
        const area = event.target.closest('.photo-censor__area');

        if (!area || event.target.closest('.photo-censor__delete')) {
            return;
        }

        const index = this.elements.indexOf(area);

        if (event.key === 'Delete' || event.key === 'Backspace') {
            event.preventDefault();
            this.remove(index);

            return;
        }

        const step = KEY_STEPS[event.key];

        if (step) {
            const size = event.shiftKey ? 0.02 : 0.005;

            event.preventDefault();
            this.rects[index] = moveRect(this.rects[index], step[0] * size, step[1] * size);
            this.place(index);
        }
    }

    focusIn(event) {
        const area = event.target.closest('.photo-censor__area');

        if (area) {
            this.select(this.elements.indexOf(area));
        }
    }

    // Nur Tastatur und Hilfstechnik (detail 0): Zeiger entfernen ueber pointerUp,
    // damit ein Ziehen, das auf dem Kreuz beginnt, die Flaeche verschiebt.
    removeArea(event) {
        event.preventDefault();

        if (event.detail !== 0) {
            return;
        }

        this.remove(this.elements.indexOf(event.currentTarget.closest('.photo-censor__area')));
    }

    clear() {
        this.rects = [];
        this.selected = null;
        this.rebuild();
        this.refreshButtons();
    }

    submit(event) {
        const result = this.ready
            ? toImageSpace(this.rects, { width: this.imageTarget.naturalWidth, height: this.imageTarget.naturalHeight })
            : { width: 0, height: 0, areas: [] };

        if (result.areas.length === 0) {
            event.preventDefault();

            return;
        }

        this.areasTarget.value = JSON.stringify(result.areas);
        this.widthTarget.value = String(result.width);
        this.heightTarget.value = String(result.height);
        this.saveTarget.disabled = true;
    }

    remove(index) {
        if (index < 0 || index >= this.rects.length) {
            return;
        }

        const hadFocus = this.elements[index]?.contains(document.activeElement);

        this.rects.splice(index, 1);
        this.selected = null;
        this.rebuild();
        this.refreshButtons();

        // Die Tastatur bleibt bei den Flaechen, solange es welche gibt.
        if (hadFocus) {
            (this.elements[Math.min(index, this.elements.length - 1)] ?? this.clearTarget).focus();
        }
    }

    select(index) {
        this.selected = index;

        this.elements.forEach((element, position) => {
            element.classList.toggle('photo-censor__area--selected', position === index);
        });
    }

    // Die Flaechen als Elemente ueber dem Bild, in Prozent: Sie bleiben an Ort
    // und Stelle, wenn das Bild seine Groesse aendert.
    rebuild() {
        this.elements.forEach((element) => element.remove());
        this.elements = this.rects.map((rect, index) => this.createArea(index));
        this.elements.forEach((element, index) => {
            this.overlayTarget.appendChild(element);
            this.place(index);
        });
        this.select(this.selected);
    }

    createArea(index) {
        const number = index + 1;
        const area = document.createElement('div');

        area.className = 'photo-censor__area';
        area.tabIndex = 0;
        area.setAttribute('role', 'group');
        area.setAttribute('aria-label', `Fläche ${number}`);

        for (const handle of HANDLES) {
            const element = document.createElement('span');

            element.className = `photo-censor__handle photo-censor__handle--${handle}`;
            element.dataset.handle = handle;
            area.appendChild(element);
        }

        const remove = document.createElement('button');

        remove.type = 'button';
        remove.className = 'photo-censor__delete';
        remove.setAttribute('aria-label', `Fläche ${number} entfernen`);
        remove.textContent = '×';
        remove.addEventListener('click', (event) => this.removeArea(event));
        area.appendChild(remove);

        return area;
    }

    place(index) {
        const rect = this.rects[index];
        const element = this.elements[index];

        if (!rect || !element) {
            return;
        }

        element.style.left = `${rect.x * 100}%`;
        element.style.top = `${rect.y * 100}%`;
        element.style.width = `${rect.width * 100}%`;
        element.style.height = `${rect.height * 100}%`;
        element.dataset.delete = deletePlacement(rect, this.displayedSize().height, DELETE_ROOM);
    }

    refreshButtons() {
        const empty = this.rects.length === 0;

        this.saveTarget.disabled = !this.ready || empty;
        this.clearTarget.disabled = empty;
    }

    displayedSize() {
        const box = this.overlayTarget.getBoundingClientRect();

        return { width: box.width, height: box.height };
    }

    pointOf(event) {
        const box = this.overlayTarget.getBoundingClientRect();

        return toFraction({ x: event.clientX - box.left, y: event.clientY - box.top }, { width: box.width, height: box.height });
    }
}
