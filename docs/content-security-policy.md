# Content-Security-Policy

Die Richtlinie baut `App\Security\ContentSecurityPolicy`, gesendet wird sie vom
`SecurityHeadersEventSubscriber`.

| `CSP_ENFORCE` | Kopfzeile | Wirkung |
|---|---|---|
| `0` (Vorgabe) | `Content-Security-Policy-Report-Only` | Browser melden Verstöße nur |
| `1` | `Content-Security-Policy` | Browser blockieren Verstöße und melden sie |

## Umschalten und zurück

1. `var/log/csp-<Datum>.log` durchsehen (siehe „Meldungen“).
2. In der `.env.local` der Installation `CSP_ENFORCE=1` setzen. Der Container liest den
   Wert bei jedem Request: kein `cache:clear`, kein Neustart, kein Build.
3. Prüfen: `curl -sI https://criticalmass.in/login | grep -i '^content-security-policy'`
   zeigt die Kopfzeile ohne `-report-only`. Neue Zeilen im Log tragen danach `"enforced":1`.

Zurück: `CSP_ENFORCE=0` setzen oder die Zeile entfernen, wirkt ebenfalls sofort. Offene
Seiten behalten die Regel, mit der sie geladen wurden, bis zum nächsten Laden.

Die Vorgabe im Repo bleibt `0`.

## Quellen

| Zweck | Regel | Quelle |
|---|---|---|
| Encore-Bundles, `public/js` | `script-src` | `'self'` |
| MapLibre-Worker (`/build/maplibre-gl-worker.*.js`) | `worker-src` | `'self'` |
| Captcha: rechnet in einem Worker aus einer Blob-Adresse | `worker-src` | `blob:` |
| Captcha: Aufgabe und Statistik | `connect-src` | Host aus `CAPTCHA_SERVER_URL` |
| Matomo: Seitenaufrufe (`matomo.php`) | `connect-src`, `img-src` | `https://matomo.caldera.cc` |
| Kartenstil, Kacheln, Schriften der Karte, Ortssuche | `connect-src`, `img-src` | `https://maps.jetzt` |
| Fertige Kartenbilder der Timeline | `img-src` | Host aus `MAPS_JETZT_URL` |
| Vorschaubilder im Upload, Kartensymbole | `img-src` | `blob:`, `data:` |
| Eigene Bilder in Beiträgen | `img-src` | `criticalmass.in`, `criticalmass.one` samt Subdomains |
| Font Awesome | `font-src` | `'self'` |
| `style`-Attribute in Vorlagen, Leaflet, MapLibre | `style-src` | `'unsafe-inline'` |
| Formulare | `form-action` | `'self'`; beim Verbinden einer App (Zustimmungsseite und die Bestätigung des Anmeldelinks davor) auch andere Seiten, weil es von dort zur App weitergeht |

`'unsafe-eval'` und `'wasm-unsafe-eval'` braucht keine Seite, Nonces auch nicht: Es
gibt keine Inline-Skripte. `ContentSecurityPolicyTest` prüft das für alle Vorlagen.
Deshalb kein Handlebars in Controllern (es erzeugt Code im Browser), sondern
`assets/lib/mini_template.js`.

## Meldungen

Browser melden Verstöße an `POST /csp-report`. `CspReportController` schreibt je
Meldung eine Zeile nach `var/log/csp-<Datum>.log` (Produktion, 14 Tage): Regel, Host der
blockierten Quelle, Name der Route, Skriptdatei. Vollständige Adressen, IP-Adresse und
Browserkennung stehen nicht darin. `csp_report` im Ratenbegrenzer deckelt die Menge.

Vor dem Umschalten auf `CSP_ENFORCE=1` die Meldungen zwei Wochen ansehen. Folgende sind
harmlos, die Regel ist dafür richtig:

- `img-src` mit `http://criticalmass.in` oder `http://criticalmass.one`: alte Beiträge mit
  `http:`-Bildern. Durchgesetzt lädt das Bild trotzdem, weil der Browser die Adresse vorher
  auf `https:` hebt (in Chrome geprüft); gemeldet wird die ursprüngliche Adresse.
- `frame-ancestors`: Eine andere Seite bettet mehr ein als das Stadt-Widget.
- Hosts, die im Code nirgends stehen: meist Erweiterungen oder Schutzsoftware des Besuchers.

## Lokal prüfen

`CSP_ENFORCE=1` in der `.env.local`, dazu die Web-Profiler-Leiste abschalten: Sie trägt sich
mit Nonces in die Regel ein, geprüft würde also eine andere. Dann die Seiten in beiden
Ansichten bedienen und auf „Content Security Policy“ in der Konsole achten. `/api/doc`
(nur in `dev` und `test`) lädt Swagger von einem CDN und bleibt dabei leer.

`EnforcedContentSecurityPolicyTest` prüft das fertige HTML wichtiger Seiten in beiden
Ansichten, aber nicht, was Skripte erst im Browser nachladen.

## Kopien fremder Skripte

Beide Dateien liegen unverändert in `public/js`, damit nur Skripte des eigenen Hosts
laufen. Neue Fassungen kommen nicht von selbst:

| Datei | Herkunft | Danach |
|---|---|---|
| `captcha-widget.js` | `https://captcha.maltehuebner.dev/js/captcha-widget.js` | `?v=` in `templates/Captcha/_widget.html.twig` erhöhen |
| `matomo.js` | `https://matomo.caldera.cc/matomo.js` (BSD-3-Clause), nach jedem Matomo-Update | `?v=` in `public/js/matomo-init.js` und an deren Einbindung im `MasterTemplate` erhöhen |

`public/js` steht in der `.gitignore`; neue Dateien dort mit `git add -f` aufnehmen.

## Hostnamen

`TRUSTED_HOSTS` nennt die Hostnamen, unter denen die Seite antwortet (Kommas, ohne
Muster). Jeder andere bekommt 400. Ohne Angabe gilt in Produktion die Vorgabe aus
`config/packages/framework.yaml`, in `dev` und `test` jeder Name. Ein neuer Domainname
muss hier eingetragen sein, bevor er live geht.
