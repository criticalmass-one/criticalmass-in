import Chart from 'chart.js/auto';
import { tickLabel } from './axis_ticks.js';

// Eine Messreihe als Kurve ueber Strecke oder Zeit: die Kurven einer
// Aufzeichnung (track_analysis_controller.js) und das Hoehenprofil im
// Routeneditor. Wer diese Datei laedt, laedt Chart.js — deshalb nur aus
// nachgeladenen Controllern oder per import() einbinden.

/** Die Hoehe ueber die Strecke: bei einer Aufzeichnung wie im Hoehenprofil einer geplanten Route. */
export const ELEVATION_ROW = Object.freeze({ key: 'elevation', label: 'Höhe', unit: 'm', color: '#6c757d', fill: true });

/**
 * Haengt eine Kurve an `container` an.
 *
 * @param {HTMLElement} container
 * @param {{label: string, unit: string, color: string, fill?: boolean}} row
 * @param {number[]} axisValues Kilometer oder Minuten, ein Wert je Messwert
 * @param {Array<number|null>} values
 * @param {object} [options]
 * @param {string} [options.unit] Einheit der Achse
 * @param {number} [options.height] Hoehe in Pixeln
 * @param {boolean} [options.title] Beschriftung ueber der Kurve
 * @param {(x: number, index: number) => void} [options.onHover] Stelle unter dem Zeiger
 * @param {() => void} [options.onLeave] der Zeiger hat die Kurve verlassen
 * @returns {Chart}
 */
export function createSeriesChart(container, row, axisValues, values, { unit = 'km', height = 120, title = true, onHover = null, onLeave = null } = {}) {
    const wrapper = document.createElement('div');
    wrapper.style.position = 'relative';
    wrapper.style.height = `${height}px`;

    const canvas = document.createElement('canvas');
    canvas.setAttribute('aria-label', row.label);
    canvas.setAttribute('role', 'img');
    wrapper.appendChild(canvas);
    container.appendChild(wrapper);

    if (onLeave) {
        canvas.addEventListener('mouseleave', onLeave);
        canvas.addEventListener('touchend', onLeave, { passive: true });
    }

    return new Chart(canvas, {
        type: 'line',
        data: {
            datasets: [{
                label: `${row.label} (${row.unit})`,
                data: points(axisValues, values),
                borderColor: row.color,
                backgroundColor: row.fill ? 'rgba(108, 117, 125, 0.35)' : row.color,
                fill: row.fill ? 'start' : false,
                borderWidth: 1.5,
                pointRadius: 0,
                spanGaps: true,
                tension: 0.2,
            }],
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: false,
            interaction: { mode: 'index', intersect: false },
            onHover: onHover ? (event, elements, chart) => {
                if (elements.length) {
                    const index = elements[0].index;

                    onHover(chart.data.datasets[0].data[index].x, index);
                }
            } : undefined,
            plugins: {
                legend: { display: false },
                title: { display: title, text: `${row.label} (${row.unit})`, align: 'start', padding: { top: 0, bottom: 4 }, color: '#212529', font: { weight: 'normal' } },
                tooltip: {
                    callbacks: {
                        title: (items) => `${Number(items[0].parsed.x).toLocaleString('de-DE', { maximumFractionDigits: 1 })} ${unit}`,
                        label: (item) => `${row.label}: ${Number(item.parsed.y).toLocaleString('de-DE', { maximumFractionDigits: 1 })} ${row.unit}`,
                    },
                },
            },
            scales: {
                x: {
                    type: 'linear',
                    min: 0,
                    max: axisValues[axisValues.length - 1],
                    ticks: {
                        // Die Stellenzahl folgt der Schrittweite der Marken, siehe axis_ticks.js.
                        callback: (value, index, ticks) => tickLabel(value, ticks.length > 1 ? Math.abs(ticks[1].value - ticks[0].value) : 0, unit),
                        maxTicksLimit: 12,
                        includeBounds: false,
                    },
                },
                y: {
                    ...range(values),
                    ticks: { maxTicksLimit: 4 },
                    // Gleiche Breite fuer alle Kurven, damit die Kilometer untereinander stehen.
                    afterFit: (axis) => { axis.width = 48; },
                },
            },
        },
    });
}

/**
 * Tauscht die Werte einer Kurve aus, ohne sie neu anzulegen.
 *
 * @param {Chart} chart
 * @param {number[]} axisValues
 * @param {Array<number|null>} values
 */
export function updateSeriesChart(chart, axisValues, values) {
    chart.data.datasets[0].data = points(axisValues, values);
    chart.options.scales.x.max = axisValues[axisValues.length - 1];
    Object.assign(chart.options.scales.y, range(values));
    chart.update('none');
}

function points(axisValues, values) {
    return values.map((value, index) => ({ x: axisValues[index], y: value }));
}

function range(values) {
    const present = values.filter((value) => value !== null);

    return { suggestedMin: Math.min(...present), suggestedMax: Math.max(...present) };
}
