import L from 'leaflet';

// Kleine Bausteine, die mehrere Karten brauchen.

/**
 * Ein Knopf mit Icon im Stil von Leaflets eigenen Knoepfen. Der Knopf selbst
 * steht nach addTo() in `control.button`.
 *
 * @param {object} options
 * @param {string} options.position Leaflets Ecke, etwa 'topright'
 * @param {string} options.className Klasse des Knopfs
 * @param {string} options.title Titel und Name fuer Vorleseprogramme
 * @param {string} options.icon Font-Awesome-Name ohne „fa-“
 * @param {() => void} options.onClick
 */
export function iconControl({ position, className, title, icon, onClick }) {
    const control = L.control({ position });

    control.onAdd = () => {
        const container = L.DomUtil.create('div', 'leaflet-bar leaflet-control');
        const button = L.DomUtil.create('a', className, container);
        button.href = '#';
        button.title = title;
        button.setAttribute('role', 'button');
        button.setAttribute('aria-label', title);
        button.innerHTML = `<i class="far fa-${icon}" aria-hidden="true"></i>`;

        L.DomEvent.disableClickPropagation(container);
        L.DomEvent.on(button, 'click', (event) => {
            L.DomEvent.preventDefault(event);
            onClick();
        });

        control.button = button;

        return container;
    };

    return control;
}

/**
 * Der Rand oben links fuer fitBounds(), wenn ein Feld ueber der Karte schwebt:
 * Eingepasst wird in den freien Teil — rechts neben dem Feld oder, wo es die
 * ganze Breite einnimmt, darunter.
 *
 * @param {HTMLElement} panel das schwebende Feld
 * @param {HTMLElement} container das Element, in dem Karte und Feld liegen
 * @param {number} gap Abstand zum Feld in Pixeln
 * @returns {[number, number]}
 */
export function freePadding(panel, container, gap) {
    const { offsetLeft, offsetTop, offsetWidth, offsetHeight } = panel;

    return offsetWidth < container.clientWidth / 2
        ? [offsetLeft + offsetWidth + gap, 30]
        : [30, offsetTop + offsetHeight + gap];
}
