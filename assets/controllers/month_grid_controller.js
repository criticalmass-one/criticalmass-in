import { Controller } from '@hotwired/stimulus';

const MONTH_NAMES = ['Jan', 'Feb', 'Mär', 'Apr', 'Mai', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dez'];

/**
 * Schaltet das Kalender-Raster der Stadtstatistik zwischen den Kennzahlen um.
 * Die Werte stehen als data-value-<kennzahl> an jeder Zelle, der Höchstwert je
 * Kennzahl als data-month-grid-max-<kennzahl> am Element; die erste Ansicht
 * rendert der Server, damit sie auch ohne JavaScript stimmt.
 */
export default class extends Controller {
    static targets = ['cell', 'button'];
    static values = { metric: String, color: { type: String, default: '51, 122, 183' } };

    select(event) {
        this.metricValue = event.currentTarget.dataset.metric;
    }

    metricValueChanged() {
        const metric = this.metricValue;
        const max = Number(this.element.dataset[`monthGridMax${metric.charAt(0).toUpperCase()}${metric.slice(1)}`] || 0);
        const button = this.buttonTargets.find((candidate) => candidate.dataset.metric === metric);
        const label = button ? button.textContent.trim() : metric;

        this.buttonTargets.forEach((candidate) => {
            const active = candidate.dataset.metric === metric;
            candidate.classList.toggle('active', active);
            candidate.setAttribute('aria-pressed', active ? 'true' : 'false');
        });

        this.cellTargets.forEach((cell) => {
            const value = Number(cell.dataset[`value${metric.charAt(0).toUpperCase()}${metric.slice(1)}`] || 0);
            const share = max > 0 ? value / max : 0;

            cell.style.backgroundColor = `rgba(${this.colorValue}, ${value > 0 ? (0.15 + 0.85 * share).toFixed(2) : 0.06})`;
            cell.classList.toggle('text-white', value > 0 && share > 0.55);
            cell.textContent = value > 0 ? String(value) : ' ';
            cell.title = `${MONTH_NAMES[Number(cell.dataset.month) - 1]} ${cell.dataset.year}: ${value} ${label}`;
        });
    }
}
