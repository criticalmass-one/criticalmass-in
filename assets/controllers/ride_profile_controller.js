import { Controller } from '@hotwired/stimulus';
import Chart from 'chart.js/auto';

/**
 * Lädt Höhen-/Tempoprofil und Critical-Maps-Gruppe einer Tour nach und zeigt
 * den Abschnitt erst, wenn es etwas zu zeigen gibt.
 */
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static targets = ['canvas', 'criticalMaps', 'summary'];
    static values = { url: String };

    async connect() {
        let data;

        try {
            const response = await fetch(this.urlValue);

            if (!response.ok) {
                return;
            }

            data = await response.json();
        } catch (error) {
            return;
        }

        const hasCriticalMaps = data.criticalMaps && data.criticalMaps.devices > 0;
        const hasProfile = data.profile && Array.isArray(data.profile.points) && data.profile.points.length > 1;

        if (!hasCriticalMaps && !hasProfile) {
            return;
        }

        // Erst einblenden, sonst misst Chart.js eine Breite von null.
        this.element.classList.remove('d-none');

        if (hasCriticalMaps) {
            const parts = [`${data.criticalMaps.devices} Geräte in Critical Maps`];

            if (data.criticalMaps.routeKilometers) {
                parts.push(`${data.criticalMaps.routeKilometers.toLocaleString('de-DE')} km Gruppenroute`);
            }

            this.criticalMapsTarget.textContent = parts.join(' · ');
            this.criticalMapsTarget.classList.remove('d-none');
        }

        if (hasProfile) {
            const parts = [`${data.profile.distanceKilometers.toLocaleString('de-DE')} km`];

            if (data.profile.elevationGain !== null) {
                parts.push(`${data.profile.elevationGain} m bergauf`);
            }

            this.summaryTarget.textContent = parts.join(' · ');
            this.canvasTarget.classList.remove('d-none');
            this.summaryTarget.classList.remove('d-none');
            this.drawChart(data.profile.points);
        }
    }

    disconnect() {
        if (this.chart) {
            this.chart.destroy();
            this.chart = null;
        }
    }

    drawChart(points) {
        const elevation = points.map(([km, ele]) => ({ x: km, y: ele }));
        const speed = points.map(([km, , kmh]) => ({ x: km, y: kmh }));
        const hasElevation = elevation.some((point) => point.y !== null);

        const datasets = [{
            label: 'km/h',
            data: speed,
            yAxisID: 'speed',
            borderColor: '#337ab7',
            borderWidth: 1.5,
            pointRadius: 0,
            spanGaps: true,
            tension: 0.3,
        }];

        if (hasElevation) {
            datasets.unshift({
                label: 'Höhe (m)',
                data: elevation,
                yAxisID: 'elevation',
                borderColor: '#6c757d',
                backgroundColor: 'rgba(108, 117, 125, 0.15)',
                fill: true,
                borderWidth: 1,
                pointRadius: 0,
                spanGaps: true,
            });
        }

        this.chart = new Chart(this.canvasTarget, {
            type: 'line',
            data: { datasets },
            options: {
                animation: false,
                aspectRatio: window.matchMedia('(max-width: 560px)').matches ? 1.4 : 640 / 240,
                parsing: false,
                interaction: { mode: 'index', intersect: false },
                plugins: { legend: { display: true, labels: { boxWidth: 12 } } },
                scales: {
                    x: { type: 'linear', min: 0, max: points[points.length - 1][0], title: { display: true, text: 'km' } },
                    speed: { position: 'right', beginAtZero: true, grid: { drawOnChartArea: !hasElevation } },
                    ...(hasElevation ? { elevation: { position: 'left' } } : {}),
                },
            },
        });
    }
}
