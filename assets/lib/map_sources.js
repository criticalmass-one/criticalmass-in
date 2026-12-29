// Alle Kartendienste laufen ueber den Proxy auf maps.jetzt (server2). So sieht
// nur der eigene Server die IP-Adressen der Besucher; OpenFreeMap, die
// OSM-Kachelserver und Nominatim sehen nur maps.jetzt.
//
// Der Proxy schreibt im Stil und im TileJSON alle Adressen von OpenFreeMap auf
// sich selbst um (Kacheln, Sprites, Schriften); die Namensnennung bleibt
// erhalten und erscheint wie bisher unten rechts.
//
// Nominatim: hoechstens 1 Anfrage pro Sekunde fuer alle Nutzer zusammen (der
// Proxy drosselt) und kein Autovervollstaendigen — nur auf Knopfdruck suchen.
const PROXY = 'https://maps.jetzt';

export const MAP_STYLE_URL = `${PROXY}/tiles/ofm/styles/liberty`;
export const RASTER_TILE_URL = `${PROXY}/tiles/osm/{z}/{x}/{y}.png`;
export const GEOCODE_SEARCH_URL = `${PROXY}/geocode/search`;
