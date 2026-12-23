import { Controller } from '@hotwired/stimulus';
import Chart from 'chart.js/auto';

// Chart.js nur auf Seiten laden, die es brauchen.
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static values = { series: Object };

    static rows = [
        { key: 'elevation', label: 'Höhe', unit: 'm', color: '#6c757d', fill: true },
        { key: 'speed', label: 'Tempo', unit: 'km/h', color: '#0d6efd' },
        { key: 'heartRate', label: 'Herzfrequenz', unit: 'bpm', color: '#dc3545' },
        { key: 'cadence', label: 'Trittfrequenz', unit: 'U/min', color: '#d63384' },
        { key: 'power', label: 'Leistung', unit: 'W', color: '#6f42c1' },
        { key: 'temperature', label: 'Temperatur', unit: '°C', color: '#a17f00' },
    ];

    connect() {
        this.charts = [];
        const series = this.seriesValue;
        // Aufzeichnungen ohne GPS haben keine Strecke; ihre Kurven laufen über die Zeit.
        this.overTime = !series.distance;
        const axis = (this.overTime ? series.time?.map((seconds) => seconds / 60) : series.distance) || [];

        this.constructor.rows
            .filter((row) => Array.isArray(series[row.key]) && series[row.key].some((value) => value !== null))
            .forEach((row) => this.charts.push(this.createChart(row, axis, series[row.key])));
    }

    disconnect() {
        this.charts.forEach((chart) => chart.destroy());
        this.charts = [];
    }

    createChart(row, axisValues, values) {
        const unit = this.overTime ? 'min' : 'km';
        const wrapper = document.createElement('div');
        wrapper.style.position = 'relative';
        wrapper.style.height = row.key === 'elevation' ? '150px' : '120px';

        const canvas = document.createElement('canvas');
        canvas.setAttribute('aria-label', row.label);
        canvas.setAttribute('role', 'img');
        wrapper.appendChild(canvas);
        this.element.appendChild(wrapper);

        const present = values.filter((value) => value !== null);

        return new Chart(canvas, {
            type: 'line',
            data: {
                datasets: [{
                    label: `${row.label} (${row.unit})`,
                    data: values.map((value, index) => ({ x: axisValues[index], y: value })),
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
                plugins: {
                    legend: { display: false },
                    title: { display: true, text: `${row.label} (${row.unit})`, align: 'start', padding: { top: 0, bottom: 4 }, color: '#212529', font: { weight: 'normal' } },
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
                        ticks: { callback: (value) => `${Math.round(value)} ${unit}`, maxTicksLimit: 12, includeBounds: false },
                    },
                    y: {
                        suggestedMin: Math.min(...present),
                        suggestedMax: Math.max(...present),
                        ticks: { maxTicksLimit: 4 },
                        // Gleiche Breite für alle Kurven, damit die Kilometer untereinander stehen.
                        afterFit: (axis) => { axis.width = 48; },
                    },
                },
            },
        });
    }
}
