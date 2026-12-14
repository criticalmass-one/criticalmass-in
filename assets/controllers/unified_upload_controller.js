import { Controller } from '@hotwired/stimulus';
import Uppy from '@uppy/core';
import Dashboard from '@uppy/dashboard';
import XHRUpload from '@uppy/xhr-upload';
import German from '@uppy/locales/lib/de_DE.js';

import '@uppy/core/dist/style.min.css';
import '@uppy/dashboard/dist/style.min.css';

const ACCEPTED_FILE_TYPES = ['.gpx', '.fit', '.tcx', '.gz', '.jpg', '.jpeg', '.png', '.webp', '.gif', '.heic', '.heif'];

/**
 * Unified upload via Uppy. GPX/FIT/TCX tracks and image files are dropped together and
 * each is uploaded individually (one request per file) to the dispatcher endpoint.
 * Tracks that clearly belong to a ride come back as published. Photos are only stored
 * at first; when the batch is done, one more request assigns them per day to their ride.
 * What stays unclear is listed right below — that part of the page is fetched anew.
 *
 * No Compressor plugin is used on purpose — image bytes (and their EXIF date/GPS,
 * which the photo matching relies on) are uploaded untouched.
 */
// Erst holen, wenn die Seite das braucht: Dieser Controller zieht
// Uppy samt Oberflaeche und Sprachdateien herein, und das gehoert nicht in jede Seite, die es nie
// benutzt.
//
// Die Schreibweise ist vorgegeben — der lazy-controller-loader
// erkennt genau diesen einzeiligen Kommentar.
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static targets = ['dashboard', 'results', 'reviewLink', 'summary', 'open'];

    static values = {
        uploadUrl: String,
        assignUrl: String,
        pageUrl: String,
        csrfToken: String,
    };

    connect() {
        this.uppy = new Uppy({
            autoProceed: true,
            locale: German,
            restrictions: {
                allowedFileTypes: ACCEPTED_FILE_TYPES,
            },
            meta: {
                _token: this.csrfTokenValue,
            },
        });

        this.uppy.use(Dashboard, {
            target: this.dashboardTarget,
            inline: true,
            width: '100%',
            height: 360,
            proudlyDisplayPoweredByUppy: false,
            showProgressDetails: true,
        });

        this.uppy.use(XHRUpload, {
            endpoint: this.uploadUrlValue,
            method: 'post',
            fieldName: 'file',
            formData: true,
            bundle: false,
            limit: 4,
            timeout: 0,
            allowedMetaFields: ['_token'],
            // Nur bei echten Netzfehlern noch einmal: Eine Absage des Servers (falsches Format,
            // unlesbare Datei) wird durch Wiederholen nicht besser und kostet nur Kontingent.
            shouldRetry: (xhr) => xhr.status === 0,
        });

        this.uppy.on('upload-success', (file, response) => this.handleSuccess(file, response));
        this.uppy.on('upload-error', (file, error, response) => this.handleError(file, error, response));
        this.uppy.on('complete', () => this.batchFinished());
    }

    disconnect() {
        if (this.uppy) {
            this.uppy.destroy();
            this.uppy = null;
        }
    }

    handleSuccess(file, response) {
        const body = (response && response.body) || {};
        const status = body.status || 'parked';

        // Fotos bekommen keine eigene Zeile: Was aus ihnen wird, steht nach dem Stapel je Tour da.
        if (status === 'staged') {
            this.count('staged');

            return;
        }

        this.addResult(file.name, status, body.message || this.defaultMessage(status), body.ride, body.url);
    }

    // Stapel durch: Fotos ihren Touren zuordnen lassen, dann zeigen, was noch offen ist.
    async batchFinished() {
        this.counts = this.counts || {};

        if (!this.hasAssignUrlValue) {
            this.revealReviewLink();
            this.renderSummary();

            return;
        }

        let open = 0;

        try {
            const body = new FormData();
            body.append('_token', this.csrfTokenValue);

            const response = await fetch(this.assignUrlValue, { method: 'POST', body, credentials: 'same-origin' });
            const data = await response.json();

            (data.assigned || []).forEach((gallery) => {
                this.counts.staged = Math.max(0, (this.counts.staged || 0) - gallery.count);
                this.counts.photos = (this.counts.photos || 0) + gallery.count;
                this.addRow('published', `${gallery.count} ${gallery.count === 1 ? 'Foto' : 'Fotos'}`, '', gallery.ride, gallery.url, true);
            });

            open = data.open || 0;
        } catch (e) {
            // Die Fotos liegen sicher; sie erscheinen dann unten zum Zuordnen.
            open = 1;
        }

        this.renderSummary();

        if (open > 0 || (this.hasOpenTarget && this.openTarget.children.length > 0)) {
            await this.refreshOpen();
        }
    }

    // Holt den Abschnitt „Noch zuzuordnen“ frisch vom Server, statt die ganze Seite neu zu laden —
    // die Liste mit den Ergebnissen soll stehen bleiben.
    async refreshOpen() {
        if (!this.hasOpenTarget || !this.hasPageUrlValue) {
            return;
        }

        try {
            const response = await fetch(this.pageUrlValue, { credentials: 'same-origin' });
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const fresh = page.getElementById(this.openTarget.id);

            if (fresh) {
                this.openTarget.innerHTML = fresh.innerHTML;
            }
        } catch (e) {
            // Dann zeigt erst der nächste Seitenaufruf den Stand.
        }
    }

    // Der Grund steht in der JSON-Antwort des Servers; Uppy selbst kennt nur „Netzwerkfehler“.
    handleError(file, error, response) {
        const request = response || (error && error.request);

        this.addResult(file.name, 'error', this.serverMessage(request) || 'Beim Hochladen ist ein Fehler aufgetreten.');
    }

    serverMessage(request) {
        if (!request) {
            return null;
        }

        if (request.status === 413) {
            return 'Die Datei ist zu groß.';
        }

        try {
            const data = request.body && request.body.message ? request.body : JSON.parse(request.responseText);

            return data && data.message ? data.message : null;
        } catch (e) {
            return null;
        }
    }

    revealReviewLink() {
        if (this.hasReviewLinkTarget) {
            this.reviewLinkTarget.classList.remove('d-none');
        }
    }

    renderSummary() {
        this.counts = this.counts || {};

        if (!this.hasSummaryTarget) {
            return;
        }

        const labels = [
            ['published', 'Tracks hinzugefügt'],
            ['photos', 'Fotos hinzugefügt'],
            ['staged', 'Fotos noch zuzuordnen'],
            ['matched', 'zugeordnet'],
            ['parked', 'Tracks noch zuzuordnen'],
            ['skipped', 'aussortiert'],
            ['duplicate', 'schon vorhanden'],
            ['error', 'mit Fehler'],
        ];

        const parts = labels
            .filter(([status]) => this.counts[status])
            .map(([status, label]) => `${this.counts[status]} ${label}`);

        this.summaryTarget.textContent = parts.join(' · ');
        this.summaryTarget.classList.toggle('d-none', parts.length === 0);
    }

    count(status) {
        this.counts = this.counts || {};
        this.counts[status] = (this.counts[status] || 0) + 1;
    }

    addResult(name, status, message, ride, url) {
        this.count(status);
        this.addRow(status, name, message, ride, url, false);
    }

    addRow(status, name, message, ride, url, first) {
        if (!this.hasResultsTarget) {
            return;
        }

        this.resultsTarget.classList.remove('d-none');

        const badge = this.badgeFor(status);
        const link = ride && url ? `<a href="${this.escape(url)}">${this.escape(ride)}</a>` : '';

        const item = document.createElement('li');
        item.className = 'list-group-item d-flex align-items-center';
        item.innerHTML = `
            <span class="badge ${badge.css} me-2">${badge.label}</span>
            <span class="text-truncate me-2 fw-semibold">${this.escape(name)}</span>
            <span class="text-muted small ms-auto text-end">${link}${link && message ? ' · ' : ''}${this.escape(message || '')}</span>
        `;

        if (first) {
            this.resultsTarget.prepend(item);
        } else {
            this.resultsTarget.appendChild(item);
        }
    }

    badgeFor(status) {
        const badges = {
            published: { css: 'text-bg-success', label: 'Hinzugefügt' },
            matched: { css: 'text-bg-success', label: 'Zugeordnet' },
            parked: { css: 'text-bg-warning', label: 'Zuordnen' },
            duplicate: { css: 'text-bg-secondary', label: 'Duplikat' },
            skipped: { css: 'text-bg-light', label: 'Aussortiert' },
            error: { css: 'text-bg-danger', label: 'Fehler' },
        };

        return badges[status] || badges.parked;
    }

    defaultMessage(status) {
        const messages = {
            parked: 'Keine Tour eindeutig.',
            duplicate: 'Wurde bereits hochgeladen.',
            skipped: 'Nicht gespeichert.',
        };

        return messages[status] || '';
    }

    escape(value) {
        const div = document.createElement('div');
        div.textContent = String(value);

        return div.innerHTML;
    }
}
