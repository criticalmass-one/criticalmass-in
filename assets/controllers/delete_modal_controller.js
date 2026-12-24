/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { Modal } from 'bootstrap';
import { escapeHtml } from '../lib/safe_html';

const SIZES = ['sm', 'md', 'lg', 'xl'];

export default class extends Controller {
    static values = {
        title: String,
        text: String,
        token: String,
        size: { type: String, default: 'md' }
    }

    open(event) {
        event.preventDefault();

        const href = this.element.getAttribute('href');

        document.body.insertAdjacentHTML('beforeend', this.renderModal());

        const modalElement = document.getElementById('delete-modal');
        const modal = new Modal(modalElement);
        modal.show();

        modalElement.addEventListener('hidden.bs.modal', () => {
            modal.dispose();
            modalElement.remove();
        }, { once: true });

        const deleteButton = modalElement.querySelector('.btn-danger');
        deleteButton.addEventListener('click', (e) => {
            e.preventDefault();
            this.performDeleteRequest(href);
        }, { once: true });
    }

    performDeleteRequest(url) {
        fetch(url, { method: 'POST', body: new URLSearchParams({ _token: this.tokenValue }) })
            .then(response => {
                if (response.ok) {
                    location.reload();
                }
            });
    }

    // Titel und Text sind reiner Text und kommen maskiert in den Dialog.
    renderModal() {
        const size = SIZES.includes(this.sizeValue) ? this.sizeValue : 'md';

        return '' +
            '<div class="modal fade" id="delete-modal" tabindex="-1" aria-labelledby="delete-modal-label" aria-hidden="true">' +
            '  <div class="modal-dialog modal-' + size + '">' +
            '    <div class="modal-content">' +
            '      <div class="modal-header">' +
            '        <h5 class="modal-title" id="delete-modal-label">' + escapeHtml(this.titleValue) + '</h5>' +
            '        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>' +
            '      </div>' +
            '      <div class="modal-body">' + escapeHtml(this.textValue) + '</div>' +
            '      <div class="modal-footer">' +
            '        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Abbrechen</button>' +
            '        <button type="button" class="btn btn-danger">Löschen</button>' +
            '      </div>' +
            '    </div>' +
            '  </div>' +
            '</div>';
    }
}
