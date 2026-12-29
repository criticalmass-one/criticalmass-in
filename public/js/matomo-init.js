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
(function () {
    var u = 'https://matomo.caldera.cc/';
    _paq.push(['setTrackerUrl', u + 'matomo.php']);
    _paq.push(['setSiteId', '5']);
    var d = document, g = d.createElement('script'), s = d.getElementsByTagName('script')[0];
    g.async = true; g.src = '/js/matomo.js?v=1'; s.parentNode.insertBefore(g, s);
})();
