import { Controller } from '@hotwired/stimulus';
import { createSeriesChart } from '../lib/series_chart';

// Die Messreihen einer Aufzeichnung als Kurven untereinander; auch das
// Hoehenprofil einer geplanten Route kommt in dieser Form.
//
// Laufen die Kurven ueber die Strecke, meldet der Controller die Stelle unter
// dem Zeiger als Ereignis `track-analysis:hover` (detail.kilometers) und das
// Verlassen als `track-analysis:leave`. Eine Karte auf derselben Seite kann
// darauf hoeren (planned_route_map_controller.js); ohne Zuhoerer passiert nichts.
//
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
        const overTime = !series.distance;
        const axis = (overTime ? series.time?.map((seconds) => seconds / 60) : series.distance) || [];

        this.constructor.rows
            .filter((row) => Array.isArray(series[row.key]) && series[row.key].some((value) => value !== null))
            .forEach((row) => this.charts.push(createSeriesChart(this.element, row, axis, series[row.key], {
                unit: overTime ? 'min' : 'km',
                height: row.key === 'elevation' ? 150 : 120,
                onHover: overTime ? null : (kilometers) => this.dispatch('hover', { detail: { kilometers } }),
                onLeave: overTime ? null : () => this.dispatch('leave'),
            })));
    }

    disconnect() {
        this.charts.forEach((chart) => chart.destroy());
        this.charts = [];
    }
}
