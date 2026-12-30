import { Controller } from '@hotwired/stimulus';

/**
 * Kopiert den Inhalt des Ziel-Felds in die Zwischenablage und zeigt kurz
 * ein Häkchen am Knopf.
 */
export default class extends Controller {
    static targets = ['source'];

    async copy(event) {
        const button = event.currentTarget;
        const icon = button.querySelector('i');

        try {
            await navigator.clipboard.writeText(this.sourceTarget.value);
        } catch (error) {
            this.sourceTarget.select();
            return;
        }

        if (!icon) {
            const label = button.textContent;
            button.textContent = 'Kopiert';
            setTimeout(() => { button.textContent = label; }, 1500);
        }

        if (icon) {
            icon.classList.replace('fa-copy', 'fa-check');
            setTimeout(() => icon.classList.replace('fa-check', 'fa-copy'), 1500);
        }
    }
}
