/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { Modal } from 'bootstrap';
import { sanitizeHtml } from '../lib/safe_html';

const SIZES = ['sm', 'md', 'lg', 'xl'];

// Der Hinweistext ist HTML aus messages.*.yml (<p>…</p>) mit eingesetzten
// Parametern wie dem Stadtnamen. Die Parameter maskiert schon der Twig-Filter
// hint_trans; hier kommt der Text trotzdem nur ueber sanitizeHtml() ins DOM
// (Positivliste ohne Attribute), nie per innerHTML. Frueher stand er als
// Handlebars-{{{ text }}} im Dialog -- ein Stadtname wie
// <img src=x onerror=…> lief dann als Skript (Sicherheitsbericht F7).
export default class extends Controller {
    static values = {
        hintTitle: String,
        hintText: String,
        hintSize: { type: String, default: 'md' }
    }

    connect() {
        this.openHandler = this.open.bind(this);
        this.element.addEventListener('click', this.openHandler);
    }

    disconnect() {
        this.element.removeEventListener('click', this.openHandler);
    }

    open(event) {
        event.preventDefault();

        const target = event.currentTarget;

        const modalElement = this.buildModal(
            target.dataset.modalHintTitle || '',
            target.dataset.modalHintText || '',
            target.dataset.modalHintSize || 'md'
        );

        document.body.append(modalElement);

        const modal = new Modal(modalElement);
        modal.show();

        modalElement.addEventListener('hidden.bs.modal', () => {
            modal.dispose();
            modalElement.remove();
        }, { once: true });
    }

    buildModal(title, text, size) {
        const el = (tag, className) => {
            const node = document.createElement(tag);

            if (className) {
                node.className = className;
            }

            return node;
        };

        const modalElement = el('div', 'modal fade');
        modalElement.id = 'hint-modal';
        modalElement.tabIndex = -1;
        modalElement.setAttribute('aria-labelledby', 'hint-modal-label');
        modalElement.setAttribute('aria-hidden', 'true');

        const dialog = el('div', `modal-dialog modal-${SIZES.includes(size) ? size : 'md'}`);
        const content = el('div', 'modal-content');

        const header = el('div', 'modal-header');
        const heading = el('h5', 'modal-title');
        heading.id = 'hint-modal-label';
        heading.textContent = title;
        const close = el('button', 'btn-close');
        close.type = 'button';
        close.dataset.bsDismiss = 'modal';
        close.setAttribute('aria-label', 'Close');
        header.append(heading, close);

        const body = el('div', 'modal-body');
        body.append(sanitizeHtml(text));

        const footer = el('div', 'modal-footer');
        const dismiss = el('button', 'btn btn-secondary');
        dismiss.type = 'button';
        dismiss.dataset.bsDismiss = 'modal';
        dismiss.textContent = 'Schließen';
        footer.append(dismiss);

        content.append(header, body, footer);
        dialog.append(content);
        modalElement.append(dialog);

        return modalElement;
    }
}
