import { Controller } from '@hotwired/stimulus';

/**
 * Am Handy laufen die Reiter aus dem Bild. Der aktive wird in die Mitte
 * geschoben, damit man sieht, wo man ist. scrollIntoView() verschoebe dabei
 * auch die Seite, deshalb nur die Leiste selbst.
 */
export default class extends Controller {
    connect() {
        const active = this.element.querySelector('.is-active, .active');

        if (!active || this.element.scrollWidth <= this.element.clientWidth) {
            return;
        }

        const bar = this.element.getBoundingClientRect();
        const tab = active.getBoundingClientRect();

        this.element.scrollLeft += tab.left - bar.left - (bar.width - tab.width) / 2;
    }
}
