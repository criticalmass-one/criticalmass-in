import { Controller } from '@hotwired/stimulus';

const PHOTO_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'heic', 'heif'];
const TRACK_EXTENSIONS = ['gpx', 'fit', 'tcx', 'gz'];
const PARALLEL_UPLOADS = 3;

const BADGES = {
    waiting: { css: 'text-bg-light', label: 'Wartet' },
    uploading: { css: 'text-bg-primary', label: 'Lädt' },
    published: { css: 'text-bg-success', label: 'Hinzugefügt' },
    duplicate: { css: 'text-bg-secondary', label: 'Schon vorhanden' },
    error: { css: 'text-bg-danger', label: 'Fehler' },
};

/**
 * Upload auf der Tourseite: Fotos und Tracks werden irgendwo auf die Seite gezogen oder
 * über einen Knopf gewählt und je Datei einzeln an die Tour geschickt. Der Server hängt
 * sie sofort an die Tour; hier entsteht nur die Liste mit Fortschritt und Ergebnis.
 *
 * Bewusst ohne Uppy und nicht lazy: Der Controller muss schon da sein, wenn jemand eine
 * Datei über die Seite zieht, und soll die Tourseite dafür nicht um eine Bibliothek
 * schwerer machen. Die Bilder gehen unverändert hoch (EXIF-Zeit und GPS bleiben erhalten).
 */
export default class extends Controller {
    static targets = ['input', 'overlay', 'panel', 'list', 'summary', 'close'];

    static values = {
        url: String,
        csrfToken: String,
        galleryUrl: String,
    };

    connect() {
        this.dragDepth = 0;
        this.queue = [];
        this.running = 0;
        this.counts = { total: 0, finished: 0, published: 0, photos: 0, problems: 0 };

        this.onDragEnter = this.dragEnter.bind(this);
        this.onDragOver = this.dragOver.bind(this);
        this.onDragLeave = this.dragLeave.bind(this);
        this.onDrop = this.drop.bind(this);

        window.addEventListener('dragenter', this.onDragEnter);
        window.addEventListener('dragover', this.onDragOver);
        window.addEventListener('dragleave', this.onDragLeave);
        window.addEventListener('drop', this.onDrop);
    }

    disconnect() {
        window.removeEventListener('dragenter', this.onDragEnter);
        window.removeEventListener('dragover', this.onDragOver);
        window.removeEventListener('dragleave', this.onDragLeave);
        window.removeEventListener('drop', this.onDrop);
    }

    pick(event) {
        event.preventDefault();
        this.inputTarget.click();
    }

    picked() {
        this.addFiles(this.inputTarget.files);
        this.inputTarget.value = '';
    }

    close() {
        if (this.counts.published > 0) {
            this.leave();

            return;
        }

        this.panelTarget.classList.add('d-none');
        this.listTarget.replaceChildren();
        this.counts = { total: 0, finished: 0, published: 0, photos: 0, problems: 0 };
    }

    // Nur Dateien vom Rechner zählen — markierter Text oder ein Bild der Seite, das jemand
    // zieht, soll die Ablegefläche nicht aufrufen.
    carriesFiles(event) {
        return Array.from(event.dataTransfer?.types || []).includes('Files');
    }

    dragEnter(event) {
        if (!this.carriesFiles(event)) {
            return;
        }

        event.preventDefault();
        this.dragDepth += 1;
        this.overlayTarget.classList.remove('d-none');
    }

    dragOver(event) {
        if (!this.carriesFiles(event)) {
            return;
        }

        event.preventDefault();
        event.dataTransfer.dropEffect = 'copy';
    }

    dragLeave(event) {
        if (!this.carriesFiles(event)) {
            return;
        }

        this.dragDepth = Math.max(0, this.dragDepth - 1);

        if (this.dragDepth === 0) {
            this.overlayTarget.classList.add('d-none');
        }
    }

    drop(event) {
        if (!this.carriesFiles(event)) {
            return;
        }

        event.preventDefault();
        this.dragDepth = 0;
        this.overlayTarget.classList.add('d-none');
        this.addFiles(event.dataTransfer.files);
    }

    addFiles(fileList) {
        const files = Array.from(fileList || []);

        if (files.length === 0) {
            return;
        }

        this.panelTarget.classList.remove('d-none');
        this.closeTarget.classList.add('d-none');

        files.forEach((file) => {
            const entry = { file, row: this.addRow(file.name) };
            this.counts.total += 1;

            if (!this.isAccepted(file.name)) {
                this.finish(entry, 'error', 'Nur Fotos (JPG, PNG, WebP, GIF, HEIC) und Tracks (GPX, FIT, TCX).');

                return;
            }

            this.queue.push(entry);
        });

        this.renderSummary();
        this.panelTarget.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        this.next();
    }

    isAccepted(name) {
        const extension = name.split('.').pop().toLowerCase();

        return PHOTO_EXTENSIONS.includes(extension) || TRACK_EXTENSIONS.includes(extension);
    }

    next() {
        while (this.running < PARALLEL_UPLOADS && this.queue.length > 0) {
            this.send(this.queue.shift());
        }
    }

    send(entry) {
        this.running += 1;
        this.setBadge(entry.row, 'uploading');

        const body = new FormData();
        body.append('_token', this.csrfTokenValue);
        body.append('file', entry.file, entry.file.name);

        const request = new XMLHttpRequest();
        request.open('POST', this.urlValue);
        request.setRequestHeader('X-Requested-With', 'XMLHttpRequest');

        request.upload.addEventListener('progress', (event) => {
            if (event.lengthComputable) {
                entry.row.bar.style.width = `${Math.round((event.loaded / event.total) * 100)}%`;
            }
        });

        const settle = () => {
            this.running -= 1;

            const answer = this.parse(request);
            this.finish(entry, answer.status, answer.message, answer.kind);
            this.next();
        };

        request.addEventListener('load', settle);
        request.addEventListener('error', settle);
        request.addEventListener('abort', settle);

        request.send(body);
    }

    parse(request) {
        try {
            const data = JSON.parse(request.responseText);

            if (data && data.status) {
                return data;
            }
        } catch (e) {
            // Keine JSON-Antwort: Der Server oder ein Proxy davor hat abgelehnt.
        }

        if (request.status === 413) {
            return { status: 'error', message: 'Die Datei ist zu groß.' };
        }

        return { status: 'error', message: 'Beim Hochladen ist ein Fehler aufgetreten.' };
    }

    finish(entry, status, message, kind) {
        const known = BADGES[status] ? status : 'error';

        this.counts.finished += 1;

        if (known === 'published') {
            this.counts.published += 1;

            if (kind === 'photo') {
                this.counts.photos += 1;
            }
        } else {
            this.counts.problems += 1;
        }

        this.setBadge(entry.row, known);
        entry.row.progress.classList.add('d-none');
        entry.row.message.textContent = known === 'published' ? '' : (message || '');

        this.renderSummary();

        if (this.counts.finished === this.counts.total) {
            this.allFinished();
        }
    }

    // Lief alles durch, zeigt die Seite gleich das Ergebnis. Gab es Fehler oder Doppelte,
    // bleibt die Liste stehen, bis sie jemand schließt — sonst wären die Gründe weg.
    allFinished() {
        if (this.counts.problems === 0 && this.counts.published > 0) {
            window.setTimeout(() => this.leave(), 600);

            return;
        }

        this.closeTarget.classList.remove('d-none');
    }

    leave() {
        if (this.counts.photos > 0 && this.galleryUrlValue) {
            window.location.assign(this.galleryUrlValue);

            return;
        }

        window.location.reload();
    }

    renderSummary() {
        const { total, finished } = this.counts;

        this.summaryTarget.textContent = finished < total
            ? `${finished} von ${total} hochgeladen`
            : `${this.counts.published} von ${total} hinzugefügt`;
    }

    addRow(name) {
        const item = document.createElement('li');
        item.className = 'list-group-item';

        const line = document.createElement('div');
        line.className = 'd-flex align-items-center';

        const badge = document.createElement('span');
        badge.className = 'badge me-2';

        const title = document.createElement('span');
        title.className = 'text-truncate me-2 fw-semibold';
        title.textContent = name;

        const message = document.createElement('span');
        message.className = 'text-muted small ms-auto text-end';

        const progress = document.createElement('div');
        progress.className = 'progress mt-2';
        progress.style.height = '4px';

        const bar = document.createElement('div');
        bar.className = 'progress-bar';
        bar.style.width = '0%';

        progress.appendChild(bar);
        line.append(badge, title, message);
        item.append(line, progress);
        this.listTarget.appendChild(item);

        const row = { badge, message, progress, bar };
        this.setBadge(row, 'waiting');

        return row;
    }

    setBadge(row, status) {
        const badge = BADGES[status];

        row.badge.className = `badge me-2 ${badge.css}`;
        row.badge.textContent = badge.label;
    }
}
