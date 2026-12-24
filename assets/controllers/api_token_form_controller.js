import { Controller } from '@hotwired/stimulus';

// Blendet Schreibrechte aus, solange ein Token nur lesen soll. Geprueft wird
// das auf dem Server.
export default class extends Controller {
    static targets = ['write', 'readOnly'];

    connect() {
        this.update();
    }

    update() {
        const readOnly = this.hasReadOnlyTarget && this.readOnlyTarget.checked;

        this.writeTargets.forEach((checkbox) => {
            checkbox.disabled = readOnly;
            checkbox.checked = checkbox.checked && !readOnly;
            checkbox.closest('.form-check')?.classList.toggle('d-none', readOnly);
        });
    }
}
