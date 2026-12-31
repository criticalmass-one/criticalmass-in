import { Controller } from '@hotwired/stimulus';
import Chart from 'chart.js/auto';
import { measuredValue, monthsInOrder } from '../lib/statistic_series';

const MAX_CITIES = 10;
const COLORS = ['#d9480f', '#337ab7', '#2b8a3e', '#862e9c', '#e67700', '#0b7285', '#c2255c', '#495057', '#5c940d', '#5f3dc4'];

// Erst holen, wenn die Seite das braucht: Dieser Controller zieht
// Chart.js herein, und das gehoert nicht in jede Seite, die es nie
// benutzt.
//
// Die Schreibweise ist vorgegeben — der lazy-controller-loader
// erkennt genau diesen einzeiligen Kommentar.
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static targets = ['participantsCanvas', 'durationCanvas', 'distanceCanvas', 'rideMonth', 'city', 'rideData'];

    cities = [];
    rideMonths = [];

    connect() {
        this.initData();
        this.createParticipantsChart();
        this.createDurationChart();
        this.createDistanceChart();
    }

    disconnect() {
        if (this.participantsChart) this.participantsChart.destroy();
        if (this.durationChart) this.durationChart.destroy();
        if (this.distanceChart) this.distanceChart.destroy();
    }

    initData() {
        this.rideMonths = monthsInOrder(this.rideMonthTargets.map(el => el.dataset.rideMonth));

        this.cities = this.cityTargets.map(el => ({
            citySlug: el.dataset.citySlug,
            cityName: el.dataset.cityName,
            colorRed: el.dataset.colorRed,
            colorGreen: el.dataset.colorGreen,
            colorBlue: el.dataset.colorBlue
        }));
    }

    collectParticipantsData() {
        return this.rideDataTargets.map(el => ({
            citySlug: el.dataset.citySlug,
            rideMonth: el.dataset.rideMonth,
            value: el.dataset.estimatedParticipants
        }));
    }

    collectDurationData() {
        return this.rideDataTargets.map(el => ({
            citySlug: el.dataset.citySlug,
            rideMonth: el.dataset.rideMonth,
            value: el.dataset.estimatedDuration
        }));
    }

    collectDistanceData() {
        return this.rideDataTargets.map(el => ({
            citySlug: el.dataset.citySlug,
            rideMonth: el.dataset.rideMonth,
            value: el.dataset.estimatedDistance
        }));
    }

    createParticipantsChart() {
        if (!this.hasParticipantsCanvasTarget) return;

        const datasets = this.createDatasets(this.collectParticipantsData());

        this.participantsChart = new Chart(this.participantsCanvasTarget, {
            type: 'line',
            data: {
                labels: this.rideMonths,
                datasets: datasets
            },
            options: this.chartOptions()
        });
    }

    createDurationChart() {
        if (!this.hasDurationCanvasTarget) return;

        const datasets = this.createDatasets(this.collectDurationData());

        this.durationChart = new Chart(this.durationCanvasTarget, {
            type: 'line',
            data: {
                labels: this.rideMonths,
                datasets: datasets
            },
            options: this.chartOptions()
        });
    }

    createDistanceChart() {
        if (!this.hasDistanceCanvasTarget) return;

        const datasets = this.createDatasets(this.collectDistanceData());

        this.distanceChart = new Chart(this.distanceCanvasTarget, {
            type: 'line',
            data: {
                labels: this.rideMonths,
                datasets: datasets
            },
            options: this.chartOptions()
        });
    }

    // Auf schmalen Bildschirmen frisst die Legende sonst fast die ganze Zeichenflaeche.
    chartOptions() {
        return { aspectRatio: window.innerWidth < 600 ? 1 : 2 };
    }

    // Mehr als zehn Linien kann niemand auseinanderhalten: Es bleiben die Staedte mit den hoechsten Werten.
    createDatasets(list) {
        return this.cities
            .map(city => ({
                label: city.cityName,
                data: this.rideMonths.map(rideMonth => {
                    const item = list.find(i => i.rideMonth === rideMonth && i.citySlug === city.citySlug);
                    return measuredValue(item?.value);
                })
            }))
            .filter(dataset => dataset.data.some(value => value !== null))
            .sort((a, b) => Math.max(...b.data) - Math.max(...a.data))
            .slice(0, MAX_CITIES)
            .map((dataset, index) => {
                const color = COLORS[index];

                return {
                    ...dataset,
                    fill: false,
                    backgroundColor: color,
                    borderColor: color,
                    pointBorderColor: color,
                    pointBackgroundColor: '#fff',
                    pointHoverBackgroundColor: color,
                    pointHoverRadius: 5,
                    tension: 0.1,
                    spanGaps: true
                };
            });
    }
}
