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
        citySlug: String,
        rideIdentifier: String,
        latitude: Number,
        longitude: Number,
        hasLocation: { type: Boolean, default: true }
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

        const trackLayer = await this.loadTracks();
        this.loadPhotos();

        if (trackLayer) {
            this.fitTo(trackLayer);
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

    getTrackUrl() {
        if (this.hasCitySlugValue && this.hasRideIdentifierValue) {
            return `/api/${encodeURIComponent(
                this.citySlugValue
            )}/${encodeURIComponent(this.rideIdentifierValue)}/listTracks`;
        }
        return null;
    }

    async loadTracks() {
        const url = this.getTrackUrl();
        if (!url) return null;

        try {
            const trackList = await this.loadJson(url);
            if (!Array.isArray(trackList) || !trackList.length) return null;

            const trackLayer = L.featureGroup();

            for (const track of trackList) {
                const polylineString = this.getPolylineFromTrack(track);
                if (!polylineString || !track.user) continue;

                const { color_red, color_green, color_blue } = track.user;
                const toHex = (v) =>
                    Math.max(0, Math.min(255, v)).toString(16).padStart(2, '0');
                const color = `#${toHex(color_red)}${toHex(color_green)}${toHex(color_blue)}`;

                const latLngs = polylineEncoded.decode(polylineString);
                L.polyline(latLngs, { color, weight: 3 }).addTo(trackLayer);
            }

            if (trackLayer.getLayers().length) {
                trackLayer.addTo(this.map);

                return trackLayer;
            }

            return null;
        } catch (err) {
            console.warn('Ride tracks load failed', err);
            return null;
        }
    }

    getPhotosUrl() {
        if (this.hasCitySlugValue && this.hasRideIdentifierValue) {
            return `/api/${encodeURIComponent(
                this.citySlugValue
            )}/${encodeURIComponent(this.rideIdentifierValue)}/listPhotos`;
        }
        return null;
    }

    async loadPhotos() {
        const url = this.getPhotosUrl();
        if (!url) return;

        try {
            const photoList = await this.loadJson(url);
            if (!Array.isArray(photoList) || !photoList.length) return;

            const photoLayer = L.markerClusterGroup({
                showCoverageOnHover: false,
                iconCreateFunction: () => this.getPhotoIcon()
            });

            for (const photo of photoList) {
                const lat = parseFloat(photo.latitude);
                const lng = parseFloat(photo.longitude);

                if (!Number.isFinite(lat) || !Number.isFinite(lng)) {
                    continue;
                }

                const marker = L.marker([lat, lng], {
                    icon: this.getPhotoIcon(),
                    title: photo.title || 'Foto'
                });

                if (photo.thumbnail || photo.url) {
                    const src = photo.thumbnail || photo.url;
                    marker.bindPopup(
                        `<img src='${src}' alt='' style='max-width:150px;'>`
                    );
                }

                photoLayer.addLayer(marker);
            }

            photoLayer.addTo(this.map);
        } catch (err) {
            console.warn('Ride photos load failed', err);
        }
    }

    getPolylineFromTrack(track) {
        if (track.track_polylines && track.track_polylines.length) {
            // Die API liefert die Aufloesung als Zahl (10), nicht als Enum-Objekt.
            const resolutionOf = (p) => (p.resolution && typeof p.resolution === 'object') ? p.resolution.value : p.resolution;
            const preferred = track.track_polylines.find(p => resolutionOf(p) === 10)
                || track.track_polylines.find(p => resolutionOf(p) === 2)
                || track.track_polylines[0];

            return preferred.polyline;
        }

        return track.polylineString || track.polyline || null;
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
