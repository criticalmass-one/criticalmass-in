import { Controller } from '@hotwired/stimulus';
import {
    DEBOUNCE_MS,
    LatestRequest,
    SuggestGate,
    buildRequest,
    enterPicks,
    moveActive,
    normalizeQuery,
    parsePlaces,
    toGeocodingResult,
} from '../lib/place_suggest';

// Vorschlaege unter einem Suchfeld, waehrend getippt wird (ARIA-Combobox).
//
// Gefragt wird der eigene Server (urlValue, POST mit JSON und CSRF-Kopfzeile);
// Suchbegriffe stehen so in keiner Adresse. Eine Auswahl loest dasselbe
// Ereignis „geocoding-result“ aus wie die Suche ueber geocoding_controller.js.
// Enter ohne mit den Pfeiltasten markierten Eintrag reicht dieser Controller
// durch: Dann sucht der naechste in data-action wie bisher. Ein Eintrag unter
// der Maus ist nur hervorgehoben, nicht gewaehlt; und wer weitertippt, hebt
// die Markierung auf — Enter gilt dann wieder dem getippten Text. Dafuer muss „keydown->place-suggest#key“
// im Feld vor der Aktion der Suche stehen.
//
// Wer die Vorschlaege zur Kartenmitte hin gewichten will, hoert auf
// „place-suggest-context“ am document und traegt in event.detail lat und lon ein.
//
// Antwortet der Server nicht mit 200, bleibt die Liste zu — ohne Meldung.
export default class extends Controller {
    static targets = ['input', 'list'];

    static values = {
        url: String,
        csrf: String,
    };

    connect() {
        this.places = [];
        this.active = -1;
        this.byKeys = false;
        this.latest = new LatestRequest();
        this.gate = new SuggestGate();
        this.onPointerDown = this.onPointerDown.bind(this);

        if (!this.listTarget.id) {
            this.listTarget.id = `place-suggest-${Math.random().toString(36).slice(2)}`;
        }

        const input = this.inputTarget;
        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-autocomplete', 'list');
        input.setAttribute('aria-haspopup', 'listbox');
        input.setAttribute('aria-controls', this.listTarget.id);
        input.setAttribute('aria-expanded', 'false');

        document.addEventListener('pointerdown', this.onPointerDown);
    }

    disconnect() {
        clearTimeout(this.timer);
        this.latest.cancel();
        this.close();
        document.removeEventListener('pointerdown', this.onPointerDown);

        for (const name of ['role', 'aria-autocomplete', 'aria-haspopup', 'aria-controls', 'aria-expanded', 'aria-activedescendant']) {
            this.inputTarget.removeAttribute(name);
        }
    }

    // ---------- Eingabe ----------

    input() {
        clearTimeout(this.timer);
        this.latest.cancel();

        const query = normalizeQuery(this.inputTarget.value);

        if (null === query) {
            this.close();

            return;
        }

        // Die Liste gehoert noch zum alten Text. Sie bleibt stehen, bis die neue
        // da ist (sonst flackert sie), aber markiert ist darin nichts mehr.
        if (this.active >= 0) {
            this.mark(-1);
        }

        this.timer = setTimeout(() => this.ask(query), DEBOUNCE_MS);
    }

    key(event) {
        // Waehrend einer Zeichenkomposition (IME) gehoeren die Tasten der Eingabe.
        if (event.isComposing) {
            return;
        }

        switch (event.key) {
            case 'ArrowDown':
            case 'ArrowUp':
                if (!this.isOpen()) {
                    return;
                }

                event.preventDefault();
                this.mark(moveActive(this.active, this.places.length, 'ArrowDown' === event.key ? 1 : -1), true);
                break;
            case 'Enter':
                if (enterPicks(this.isOpen(), this.active, this.byKeys)) {
                    // Sonst suchte die naechste Aktion des Felds zusaetzlich, und das Formular ginge ab.
                    event.preventDefault();
                    event.stopImmediatePropagation();
                    this.choose(this.active);
                } else {
                    // Die Suche uebernimmt; eine Antwort von hier kaeme danach nur noch in die Quere.
                    this.dismiss();
                }
                break;
            case 'Escape':
                if (this.isOpen()) {
                    event.preventDefault();
                    // Die Seite hat eigene Kuerzel am document.
                    event.stopPropagation();
                    this.dismiss();
                }
                break;
            case 'Tab':
                this.dismiss();
                break;
            default:
        }
    }

    // Auch der Knopf der Suche schliesst die Liste.
    dismiss() {
        clearTimeout(this.timer);
        this.latest.cancel();
        this.close();
    }

    onPointerDown(event) {
        if (!this.element.contains(event.target)) {
            this.dismiss();
        }
    }

    // ---------- Fragen ----------

    async ask(query) {
        if (!this.urlValue || !this.gate.allows(Date.now())) {
            this.close();

            return;
        }

        // Wer zuhoert, traegt die Kartenmitte ein.
        const context = {};
        document.dispatchEvent(new CustomEvent('place-suggest-context', { detail: context }));

        const ticket = this.latest.begin();
        let places = null;

        try {
            const response = await fetch(this.urlValue, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-Token': this.csrfValue,
                },
                body: JSON.stringify(buildRequest(query, context)),
                signal: ticket.signal,
            });

            if (!this.latest.isCurrent(ticket)) {
                return;
            }

            if (response.ok) {
                places = parsePlaces(await response.json());
                this.gate.succeeded();
            } else {
                this.gate.failed(response.status, parseInt(response.headers.get('Retry-After'), 10), Date.now());
            }
        } catch (error) {
            // Abgebrochen von der naechsten Eingabe: kein Ausfall.
            if (!this.latest.isCurrent(ticket)) {
                return;
            }

            this.gate.failed(0, NaN, Date.now());
        }

        if (!this.latest.isCurrent(ticket)) {
            return;
        }

        if (places && places.length && document.activeElement === this.inputTarget) {
            this.show(places);
        } else {
            this.close();
        }
    }

    // ---------- Liste ----------

    isOpen() {
        return !this.listTarget.hidden;
    }

    show(places) {
        this.places = places;
        this.active = -1;
        this.byKeys = false;

        const list = this.listTarget;
        list.replaceChildren(...places.map((place, index) => {
            const option = document.createElement('li');
            option.id = `${list.id}-${index}`;
            option.className = 'place-suggest__option';
            option.setAttribute('role', 'option');
            option.setAttribute('aria-selected', 'false');
            option.dataset.index = String(index);

            // Fremde Texte nur als Text.
            const label = document.createElement('span');
            label.className = 'place-suggest__label';
            label.textContent = place.label;
            option.append(label);

            if (place.detail) {
                const detail = document.createElement('span');
                detail.className = 'place-suggest__detail';
                detail.textContent = place.detail;
                option.append(detail);
            }

            return option;
        }));

        list.hidden = false;
        this.inputTarget.setAttribute('aria-expanded', 'true');
        this.inputTarget.removeAttribute('aria-activedescendant');
    }

    close() {
        this.places = [];
        this.active = -1;
        this.byKeys = false;

        if (!this.hasListTarget || !this.hasInputTarget) {
            return;
        }

        this.listTarget.hidden = true;
        this.listTarget.replaceChildren();
        this.inputTarget.setAttribute('aria-expanded', 'false');
        this.inputTarget.removeAttribute('aria-activedescendant');
    }

    // byKeys: mit den Pfeiltasten markiert. Nur dann uebernimmt Enter den Eintrag.
    mark(index, byKeys = false) {
        this.active = index;
        this.byKeys = byKeys && index >= 0;

        Array.from(this.listTarget.children).forEach((option, position) => {
            const selected = position === index;
            option.setAttribute('aria-selected', selected ? 'true' : 'false');
            option.classList.toggle('place-suggest__option--active', selected);

            if (selected && this.byKeys) {
                this.inputTarget.setAttribute('aria-activedescendant', option.id);
                option.scrollIntoView({ block: 'nearest' });
            }
        });

        if (!this.byKeys) {
            this.inputTarget.removeAttribute('aria-activedescendant');
        }
    }

    // Das Feld behaelt den Fokus, wenn ein Eintrag angefasst wird.
    hold(event) {
        event.preventDefault();
    }

    hover(event) {
        const option = event.target.closest('[role="option"]');

        if (option && this.listTarget.contains(option)) {
            const index = Number(option.dataset.index);

            if (index !== this.active) {
                this.mark(index);
            }
        }
    }

    // Verlaesst die Maus die Liste, ist nichts mehr hervorgehoben — ausser, die
    // Pfeiltasten haben markiert.
    leave() {
        if (this.active >= 0 && !this.byKeys) {
            this.mark(-1);
        }
    }

    pick(event) {
        const option = event.target.closest('[role="option"]');

        if (option && this.listTarget.contains(option)) {
            event.preventDefault();
            this.choose(Number(option.dataset.index));
        }
    }

    choose(index) {
        const place = this.places[index];

        if (!place) {
            return;
        }

        this.inputTarget.value = place.label;
        this.dismiss();

        document.dispatchEvent(new CustomEvent('geocoding-result', { detail: toGeocodingResult(place) }));
    }
}
