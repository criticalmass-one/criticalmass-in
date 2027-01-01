/*
 * Matomo (selbst gehostet, cookielos, IP-anonymisiert — siehe Datenschutzerklärung).
 * Als externe Datei statt Inline-Snippet, damit die CSP mit `script-src 'self'`
 * ohne unsafe-inline/Nonce auskommt. Auch der Tracker (matomo.js) liegt als Kopie
 * hier, siehe docs/content-security-policy.md.
 */
var _paq = window._paq = window._paq || [];
_paq.push(['disableCookies']);
_paq.push(['disableBrowserFeatureDetection']);
(function () {
    // Adressen nur mit Pfad melden, ohne Parameter und Sprungmarke.
    var withoutQuery = function (url) {
        return url.split(/[?#]/)[0];
    };
    // Die eigene vorherige Seite ist kein Verweis und wird nicht gemeldet.
    var isInternal = document.referrer.indexOf(window.location.origin + '/') === 0;

    _paq.push(['setCustomUrl', withoutQuery(window.location.href)]);
    _paq.push(['setReferrerUrl', isInternal ? '' : withoutQuery(document.referrer)]);
    // Angeklickte Links und Downloads setzt der Tracker selbst in die Anfrage ein.
    _paq.push(['setCustomRequestProcessing', function (request) {
        return request.replace(/((?:^|&)(?:link|download)=[^&]*?)%(?:3F|23)[^&]*/gi, '$1');
    }]);
})();
_paq.push(['trackPageView']);
_paq.push(['enableLinkTracking']);
// Verweildauer auch auf der letzten Seite eines Besuchs.
_paq.push(['enableHeartBeatTimer']);
(function () {
    // Lokale Entwicklungsserver nicht messen.
    if (['localhost', '127.0.0.1', '[::1]'].indexOf(window.location.hostname) !== -1) return;

    var u = 'https://matomo.caldera.cc/';
    _paq.push(['setTrackerUrl', u + 'matomo.php']);
    _paq.push(['setSiteId', '5']);
    var d = document, g = d.createElement('script'), s = d.getElementsByTagName('script')[0];
    g.async = true; g.src = '/js/matomo.js?v=1'; s.parentNode.insertBefore(g, s);
})();

// Ereignisse: nur feste Bezeichnungen, nie Eingaben oder Kennungen; jedes höchstens einmal je Seitenaufruf.
(function () {
    var clicks = [
        ['.search-result-item a', 'Suche', 'Vorschlag gewählt'],
        ['.leaflet-container, .maplibregl-map', 'Karte', 'Benutzt'],
        ['[data-action~="clipboard#copy"]', 'Einbinden', 'Code kopiert'],
    ];
    // Abgeschickte Formulare, erkannt am Pfad ihres Ziels.
    var forms = [
        [/^\/search\//, 'Suche', 'Abgeschickt'],
        [/\/participation\/[^\/]+$/, 'Mitmachen', 'Teilnahme angegeben'],
        [/\/(add|anonymous)estimate$/, 'Mitmachen', 'Teilnehmerzahl geschätzt'],
        [/\/add-ride$/, 'Mitmachen', 'Tour eingetragen'],
        [/^\/[^\/]+\/[^\/]+\/edit$/, 'Mitmachen', 'Tour bearbeitet'],
        [/\/addcity$|^\/[^\/]+\/add$/, 'Mitmachen', 'Stadt eingetragen'],
        [/^\/[^\/]+\/edit$/, 'Mitmachen', 'Stadt bearbeitet'],
        [/\/addthread$/, 'Forum', 'Thema eröffnet'],
        [/^\/post\/write\//, 'Forum', 'Beitrag geschrieben'],
        [/^\/login$/, 'Konto', 'Anmeldung angefordert'],
    ];
    var sent = {};
    var track = function (category, action) {
        var key = category + '/' + action;
        if (sent[key]) return;
        sent[key] = true;
        window._paq.push(['trackEvent', category, action]);
    };

    document.addEventListener('click', function (event) {
        if (!event.target.closest) return;
        clicks.forEach(function (rule) {
            if (event.target.closest(rule[0])) track(rule[1], rule[2]);
        });
    }, true);
    document.addEventListener('submit', function (event) {
        var path = new URL(event.target.getAttribute('action') || '', window.location.href).pathname;
        for (var i = 0; i < forms.length; i++) {
            if (forms[i][0].test(path)) { track(forms[i][1], forms[i][2]); return; }
        }
    }, true);
})();
