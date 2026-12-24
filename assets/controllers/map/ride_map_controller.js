import BaseMapController from './base_map_controller';
import L from 'leaflet';
import 'leaflet-extra-markers';
import 'leaflet-extra-markers/dist/css/leaflet.extra-markers.min.css';
import 'leaflet.markercluster';
import 'leaflet.markercluster/dist/MarkerCluster.Default.css';
import polylineEncoded from 'polyline-encoded';

// Erst holen, wenn wirklich eine Karte im Dokument steht. Ohne diese Zeile
// landet die gesamte Kartenmaschine im Startbuendel und wird auf JEDER Seite
// geladen — auch im Impressum und in der Datenschutzerklaerung, wo keine
// Karte steht. Es geht dabei nicht um ein paar Kilobyte: base_map_controller
// zieht MapLibre GL samt Leaflet herein, zusammen ueber fuenf Megabyte, die
// der Browser entpacken und auswerten muss, bevor irgendetwas bedienbar ist.
//
// Die Schreibweise ist vorgegeben: Der lazy-controller-loader erkennt genau
// diesen einzeiligen Kommentar und lehnt jede andere Form ab.
/* stimulusFetch: 'lazy' */
export default class extends BaseMapController {
    static values = {
        ...BaseMapController.values,
        dataUrl: String,
        latitude: Number,
        longitude: Number,
        hasLocation: { type: Boolean, default: true },
        // Der Routenverlauf der Tour als kodierte Polylinie; leer, wenn es keinen gibt.
        routePolyline: String
    };

    async connect() {
        super.connect();

        if (!this.hasLatitudeValue || !this.hasLongitudeValue) {
            console.error('[ride-map] latitude/longitude sind Pflicht!');

            return;
        }

        this.map.setView(
            [this.latitudeValue, this.longitudeValue],
            this.hasLocationValue ? 14 : 12
        );

        if (this.hasLocationValue) {
            this.addLocationMarker();
        }

        // Vor den Tracks, damit die gefahrenen Strecken darueber liegen. Ohne
        // Tracks (vor der Tour der Normalfall) zeigt die Karte den ganzen Verlauf.
        const routeLayer = this.addRoute();

        if (routeLayer) {
            this.fitTo(routeLayer);
        }

        if (!this.hasDataUrlValue) {
            return;
        }

        try {
            const { tracks, photos } = await this.loadJson(this.dataUrlValue);

            this.addTracks(tracks);
            this.addPhotos(photos);
        } catch (err) {
            console.warn('Ride map data load failed', err);
        }
    }

    addRoute() {
        if (!this.hasRoutePolylineValue || !this.routePolylineValue) {
            return null;
        }

        try {
            const latLngs = polylineEncoded.decode(this.routePolylineValue);

            if (latLngs.length < 2) {
                return null;
            }

            // Breiter und durchscheinend: Der Verlauf ist die Ansage, die Tracks
            // sind das, was gefahren wurde, und bleiben darueber lesbar.
            return L.polyline(latLngs, {
                color: '#0d6efd',
                weight: 6,
                opacity: 0.55,
                interactive: false
            }).addTo(this.map);
        } catch (err) {
            console.warn('Ride route decode failed', err);

            return null;
        }
    }

    addLocationMarker() {
        const lat = this.latitudeValue;
        const lng = this.longitudeValue;

        const icon = L.ExtraMarkers.icon({
            icon: 'fa-bicycle',
            markerColor: 'blue',
            shape: 'circle',
            prefix: 'fas'
        });

        const marker = this.createMarker(lat, lng, { icon, title: 'Treffpunkt' });
    }

    addTracks(tracks) {
        if (!tracks.length) return;

        const trackLayer = L.featureGroup();

        for (const { polyline, color } of tracks) {
            L.polyline(polylineEncoded.decode(polyline), { color, weight: 3 }).addTo(trackLayer);
        }

        trackLayer.addTo(this.map);
        this.fitTo(trackLayer);
    }

    addPhotos(photos) {
        if (!photos.length) return;

        // markercluster verlangt eine hoechste Zoomstufe, die MapLibre-Ebene nennt keine.
        this.map.setMaxZoom(19);

        const photoLayer = L.markerClusterGroup({
            showCoverageOnHover: false,
            iconCreateFunction: () => this.getPhotoIcon()
        });

        for (const { latitude, longitude } of photos) {
            photoLayer.addLayer(L.marker([latitude, longitude], { icon: this.getPhotoIcon(), title: 'Foto' }));
        }

        photoLayer.addTo(this.map);
    }

    getPhotoIcon() {
        return L.ExtraMarkers.icon({
            icon: 'fa-camera',
            markerColor: 'yellow',
            shape: 'square',
            prefix: 'fas'
        });
    }
}
