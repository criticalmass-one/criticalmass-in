import { Controller } from '@hotwired/stimulus';
import Chart from 'chart.js/auto';

const COLORS = ['#6f42c1', '#adb5bd'];

function formatDuration(seconds) {
    if (seconds < 60) {
        return `${seconds} s`;
    }

    return seconds < 3600 ? `${seconds / 60} min` : `${seconds / 3600} h`;
}

// Chart.js nur auf Seiten laden, die es brauchen.
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static values = { curves: Array };

    connect() {
        const curves = this.curvesValue.filter((curve) => curve.points.length > 0);

        if (curves.length === 0) {
            return;
        }

        const durations = [...new Set(curves.flatMap((curve) => curve.points.map((point) => point.x)))].sort((a, b) => a - b);

        this.canvas = document.createElement('canvas');
        this.canvas.setAttribute('role', 'img');
        this.canvas.setAttribute('aria-label', 'Leistungskurve');
        this.element.appendChild(this.canvas);

        this.chart = new Chart(this.canvas, {
            type: 'line',
            data: {
                datasets: curves.map((curve, index) => ({
                    label: curve.label,
                    data: curve.points,
                    borderColor: COLORS[index % COLORS.length],
                    backgroundColor: COLORS[index % COLORS.length],
                    borderWidth: 2,
                    pointRadius: 3,
                    tension: 0.2,
                })),
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: false,
                interaction: { mode: 'x', intersect: false },
                plugins: {
                    legend: { display: curves.length > 1 },
                    tooltip: {
                        callbacks: {
                            title: (items) => (items.length > 0 ? formatDuration(items[0].parsed.x) : ''),
                            label: (item) => `${item.dataset.label}: ${Math.round(item.parsed.y).toLocaleString('de-DE')} W`,
                        },
                    },
                },
                scales: {
                    x: {
                        type: 'logarithmic',
                        min: durations[0],
                        max: durations[durations.length - 1],
                        // Marken genau auf den Dauern statt auf Zehnerpotenzen.
                        afterBuildTicks: (axis) => { axis.ticks = durations.map((value) => ({ value })); },
                        ticks: { callback: (value) => formatDuration(value), autoSkip: true, autoSkipPadding: 8, maxRotation: 0 },
                    },
                    y: { beginAtZero: true, ticks: { callback: (value) => `${value} W` } },
                },
            },
        });
    }

    disconnect() {
        this.chart?.destroy();
        this.canvas?.remove();
        this.chart = null;
        this.canvas = null;
    }
}
