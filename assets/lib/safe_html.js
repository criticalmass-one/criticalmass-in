// Gemeinsame Helfer gegen DOM-XSS. Gegenstueck zu App\Criticalmass\Util\SafeUrl
// und den Twig-Filtern safe_url/hint_trans auf der PHP-Seite.
//
// Regel: Text aus Daten (API, data-Attribute, Feeds) kommt per textContent ins
// DOM. Wo HTML gewollt ist (Hinweis-Dialoge), laeuft es durch sanitizeHtml(),
// das nur eine kleine Positivliste an Elementen ohne Attribute uebernimmt.

/**
 * Maskiert &, <, >, " und ' -- auch fuer Attributwerte geeignet.
 */
export function escapeHtml(value) {
    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

/**
 * Liefert die Adresse zurueck, wenn sie http(s) ist oder seitenintern mit "/",
 * "?" oder "#" beginnt (nicht "//"); sonst null.
 */
export function safeUrl(value) {
    if (typeof value !== 'string') {
        return null;
    }

    const url = value.trim();

    // eslint-disable-next-line no-control-regex
    if (url === '' || /[\u0000-\u001F\u007F]/.test(url)) {
        return null;
    }

    if (/^[/?#]/.test(url)) {
        return /^\/[/\\]/.test(url) ? null : url;
    }

    return /^https?:\/\/[^/?#\s]+/i.test(url) ? url : null;
}

const ALLOWED_TAGS = new Set(['P', 'BR', 'STRONG', 'EM', 'B', 'I', 'UL', 'OL', 'LI']);

/**
 * Baut aus einem HTML-Schnipsel ein DocumentFragment, das nur Text und die
 * Elemente aus ALLOWED_TAGS enthaelt -- ohne jedes Attribut. Alles andere
 * (img, script, iframe, Event-Handler, Links) faellt weg; der Text darin
 * bleibt als Text erhalten. Geparst wird in einem eigenen, inerten Dokument
 * (DOMParser), dort laedt kein Bild und feuert kein onerror.
 */
export function sanitizeHtml(html) {
    const source = new DOMParser().parseFromString(`<body>${String(html ?? '')}</body>`, 'text/html').body;
    const fragment = document.createDocumentFragment();

    const copy = (from, to) => {
        for (const node of from.childNodes) {
            if (node.nodeType === Node.TEXT_NODE) {
                to.append(document.createTextNode(node.textContent));
            } else if (node.nodeType === Node.ELEMENT_NODE) {
                const tag = node.tagName.toUpperCase();

                if (tag === 'SCRIPT' || tag === 'STYLE' || tag === 'TEMPLATE') {
                    continue;
                }

                if (ALLOWED_TAGS.has(tag)) {
                    const el = document.createElement(tag.toLowerCase());
                    copy(node, el);
                    to.append(el);
                } else {
                    copy(node, to);
                }
            }
        }
    };

    copy(source, fragment);

    return fragment;
}
