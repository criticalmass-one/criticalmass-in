# MCP-Server

criticalmass.in stellt einen **Model-Context-Protocol-Server** bereit, damit
KI-Assistenten wie **Claude** oder **ChatGPT** mit der Plattform „chatten"
können – Rides einer Stadt abfragen, Teilnahme melden usw.

Der Server spricht **MCP über Streamable HTTP** (JSON-RPC 2.0) und ist per
**OAuth 2.1** (Authorization Code + PKCE) abgesichert. Schreibende Aktionen
laufen immer im Namen des eingeloggten Users: Neue und geänderte Objekte tragen
sein Konto, soweit sie eines kennen, und jeder Aufruf steht im Protokoll (unten).

## Endpunkte

| Zweck | Methode & Pfad |
|---|---|
| MCP-Endpunkt (JSON-RPC) | `POST /mcp` |
| Health-Check (nur `{"status": "ok"}`, keine Kontodaten) | `GET /mcp/health` |
| Protected-Resource-Metadata (RFC 9728) | `GET /.well-known/oauth-protected-resource` |
| Authorization-Server-Metadata (RFC 8414) | `GET /.well-known/oauth-authorization-server` |
| Dynamic Client Registration (RFC 7591) | `POST /oauth2/register` |
| Authorization | `GET /authorize` |
| Token | `POST /token` |

Discovery und Registrierung sind öffentlich; `/mcp` erfordert ein gültiges
Bearer-Token. Der Client durchläuft automatisch: Discovery → (optional) Dynamic
Client Registration → Login + Consent → Token → MCP.

## Scopes

| Scope | Bedeutung |
|---|---|
| `ride:read` | Termine und Rides lesen |
| `city:read` | Städte, Orte und Cycles lesen |
| `track:read` | Tracks lesen |
| `photo:read` | Fotos lesen |
| `post:read` | Forenbeiträge lesen |
| `estimate:read` | Teilnehmerschätzungen lesen |
| `track:write` | Tracks löschen, auch fremde |
| `participation:write` | Eigene Teilnahme an Rides melden und ändern |
| `estimate:write` | Teilnehmerzahlen schätzen und Schätzungen ändern, auch fremde |
| `weather:write` | Wetterdaten zu Rides anlegen und ändern |
| `ride:write` | Rides anlegen, ändern und abschalten, auch fremde |
| `city:write` | Städte anlegen, ändern und abschalten |
| `cycle:write` | Termin-Zyklen anlegen, ändern und beenden |
| `socialnetwork:write` | Social-Network-Profile anlegen, ändern und abschalten, auch fremde |
| `activity:write` | Aktivitäts-Scores von Städten festlegen |
| `location:write` | Treffpunkte (Locations) anlegen und ändern |
| `subride:write` | Subrides (Anfahrten) anlegen und ändern, auch fremde |
| `post:write` | Beiträge schreiben, ändern und zurückziehen, auch fremde |
| `photo:write` | Fotos ändern, ausblenden und löschen, auch fremde |

`tools/list` zeigt nur Werkzeuge, deren Scope das Token besitzt; `tools/call`
weist fehlende Scopes ab. Quelle der Wahrheit ist `App\OAuth2\OAuthScope`.

## Werkzeuge

Die Tools spiegeln die REST-API (`/api/*`).

| Tool | Scope | Gespiegelter Endpunkt |
|---|---|---|
| `list_rides` | `ride:read` | `GET /api/ride` (Filter: Stadt, Region, Typ, Datum, Geo) |
| `get_ride` | `ride:read` | `GET /api/{citySlug}/{rideIdentifier}` |
| `get_current_ride` | `ride:read` | `GET /api/{citySlug}/current` |
| `list_subrides` | `ride:read` | `GET /api/{citySlug}/{rideIdentifier}/subride` |
| `list_cities` | `city:read` | `GET /api/city` |
| `get_city` | `city:read` | `GET /api/{citySlug}` |
| `list_locations` | `city:read` | `GET /api/{citySlug}/location` |
| `list_city_cycles` | `city:read` | `GET /api/{citySlug}/cycles` |
| `list_tracks` | `track:read` | `GET /api/track` |
| `get_track` | `track:read` | `GET /api/track/{id}` |
| `list_ride_tracks` | `track:read` | `GET /api/{citySlug}/{rideIdentifier}/listTracks` |
| `list_photos` | `photo:read` | `GET /api/photo` |
| `get_photo` | `photo:read` | `GET /api/photo/{id}` |
| `list_ride_photos` | `photo:read` | `GET /api/{citySlug}/{rideIdentifier}/listPhotos` |
| `list_posts` | `post:read` | `GET /api/post` |
| `list_ride_estimates` | `estimate:read` | `GET /api/{citySlug}/{rideIdentifier}/estimates` |
| `set_participation` | `participation:write` | Teilnahme melden (`yes`/`maybe`/`no`) |
| `create_ride_estimate` | `estimate:write` | `POST /api/estimate` (je Konto und Ride eine Schätzung) |
| `set_weather` | `weather:write` | `PUT /api/{citySlug}/{rideIdentifier}/weather` |
| `create_ride`, `update_ride` | `ride:write` | `PUT`/`POST /api/{citySlug}/{rideIdentifier}` |
| `create_city` | `city:write` | `PUT /api/{citySlug}` (mit `region`) |
| `create_cycle`, `update_cycle` | `cycle:write` | `PUT`/`POST /api/{citySlug}/cycles` |
| `delete_cycle` | `cycle:write` | beendet den Zyklus, wie `DELETE` mit API-Token |
| `create_social_profile`, `update_social_profile` | `socialnetwork:write` | `/api/{citySlug}/socialnetwork-profiles` |
| `delete_social_profile` | `socialnetwork:write` | schaltet das Profil ab und löst es bei feeds, wie `DELETE` mit API-Token |
| `create_post`, `update_post` | `post:write` | `PUT /api/{citySlug}/post`, `POST /api/post/{id}` (nur zu einem Ride, ohne `dateTime` und `enabled`) |
| `delete_post` | `post:write` | zieht den Beitrag zurück, wie `DELETE` mit API-Token |
| `create_city_activity` | `activity:write` | `POST /api/city/{citySlug}/activity` |

Schreibende Tools erben von `AbstractWriteTool` (Deserialisierung mit der Group
`api-write`, Validierung, Persistenz wie im API-BaseController), lesende
Listen-Tools von `AbstractDataQueryTool`. Alle implementieren
`App\Mcp\Tool\McpToolInterface` und werden über den Tag `app.mcp_tool`
automatisch registriert.

**Kein Werkzeug löscht Datensätze.** Die `delete_*`-Werkzeuge schalten ab wie die
REST-API bei API-Tokens; Treffpunkte, Subrides, Wetter und Schätzungen haben
keinen solchen Weg und deshalb kein Löschwerkzeug.

**Protokoll:** Jeder Aufruf eines Schreib-Werkzeugs steht in `mcp_write_log`
(`McpWriteLogger`): Zeit, Konto, OAuth-Client, Werkzeug, Ziel (nur Kennungen wie
`citySlug` oder `postId`, nie Texte) und ob er geklappt hat.

Mächtige Schreib-Tools (Anlage/Änderung von Rides, Städten, Cycles, Social-
Network-Daten, Aktivitäts-Scores) sind über eigene `*:write`-Scopes abgesichert
und damit nur mit ausdrücklicher Nutzer-Zustimmung im OAuth-Consent nutzbar.

## Absicherung von Registrierung und Consent (Funde F4/F5/F30, 12/2026)

- **Registrierung** (`POST /oauth2/register`) bleibt anonym, ist aber gedrosselt
  (`oauth2_register`: 20 je IP und Stunde; angenommene Registrierungen am Tag:
  `oauth2_register_daily` 100 je Netz, `oauth2_register_daily_wide` 200 je /24
  bzw. IPv6 /48, `oauth2_register_global` 2000 insgesamt; ist der globale Eimer leer, bekommen auch echte Connectoren 429 — im
  Notfall den Schlüssel `global` im Pool `cache.rate_limiter` zurücksetzen).
  Höchstens fünf `redirect_uris` à 512 Zeichen, nur `https` oder `http` auf
  Loopback (`localhost`, `127.0.0.1`, `[::1]`), ohne Fragment, ohne Backslash,
  ohne Zugangsdaten in der Adresse und mit schlichtem Hostnamen
  (`App\OAuth2\RedirectUriPolicy`). Dieselbe Regel prüft `/authorize` für die
  tatsächlich verwendete Adresse — auch bei Clients, die vor ihr registriert
  wurden; die bekommen eine Fehlerseite statt der Consent-Seite.
  `client_name` wird gesäubert und auf 100 Zeichen gekürzt. Eigene URL-Schemata
  (z. B. `cursor://`) werden abgelehnt.
- **Consent:** Die Seite zeigt den Ziel-Host der `redirect_uri`. Das Formular
  trägt nur eine Kennung der angezeigten Anfrage plus CSRF-Token; die
  Zustimmung gilt einmal und nur für dieselbe Anfrage (Client, `redirect_uri`,
  Scopes, `state`, `code_challenge`, Nutzer). Zurück geht es immer an
  `/authorize` mit der gespeicherten Query (`AuthorizationConsent`).
- **Schreib-Scopes nie automatisch:** Ein Client darf sie anfragen, im Token
  landen nur die, die ein Administrator auf der Consent-Seite einzeln ankreuzt
  (`OAuth2ScopeResolveListener`). Die Freigabe gilt nur für
  den Code genau dieser Anfrage (gebunden an ihre `code_challenge`, eingelöst
  über den `code_verifier`). Ohne Haken bekommt der Client ein Token mit den
  Lese-Scopes, ohne Fehler. Bleibt gar kein Scope übrig, scheitert der Tausch
  mit `invalid_scope` (Nicht-Admins sehen bei `/authorize` dann gleich eine Fehlerseite): Ein
  Token ohne Scopes bekäme beim Refresh sonst alle Scopes des Clients zurück.
  `RefreshScopeGuard` lehnt einen Refresh mit leerer Scope-Liste zusätzlich ab.
- **Abgelaufene Consent-Seiten** (30 Minuten, oder von zehn neueren Anfragen
  verdrängt) zeigen eine Seite mit der Bitte, in der App neu zu verbinden.
- **Fehler bei `/authorize`:** Zur `redirect_uri` geht es nur nach einer Entscheidung auf
  der Consent-Seite. Alles davor (unbekannter Scope, nur Schreibrechte ohne Admin, Konto
  ohne Adresse) endet auf einer Fehlerseite mit 400 (`AuthorizationErrorPage`), denn
  Clients registrieren sich selbst.
- **Gesperrte Konten:** `criticalmass:user:block` widerruft alle Tokens des Kontos, und
  `/token` stellt ihm keine neuen aus. Nach dem Entsperren neu verbinden.
- **Widerruf:** Unter `/profile/connected-apps` („Verbundene Apps“) sieht jeder
  Nutzer die Clients mit gültigem Token und widerruft sie per POST + CSRF
  (`oauth_app_revoke_<client_id>`). `league:oauth2-server:clear-expired-tokens`
  nicht laufen lassen: Es trennt Refresh-Tokens von ihrem Access-Token, danach
  sind sie keinem Nutzer mehr zuzuordnen und nicht mehr widerrufbar.
- **Drossel:** `/mcp` je Access-Token (`mcp_token`: 120 Aufrufe am Stück, dann 30
  je Minute) und je Konto über alle Apps (`mcp_account`: 240, dann 60 je Minute).
  Darüber antwortet der Server mit 429, `Retry-After` und einem JSON-RPC-Fehler
  (`McpRateLimitSubscriber`). `/token` je Netz (`oauth2_token`: 600 am Stück, dann 120
  je Minute) und je Konto (`oauth2_token_account`: 200, dann 100 je Stunde); darüber 429
  mit `too_many_requests`, das Refresh-Token bleibt dabei gültig.
- **Kennung im Token:** `sub` ist `user:<UUID>` (`App\OAuth2\TokenSubject`), nie
  die Mailadresse. Ältere Tokens mit der Adresse gelten bis zu ihrem Ablauf und
  bekommen beim Erneuern die neue Kennung. Gibt es das Konto nicht mehr, endet
  ein Aufruf mit 401 und das Erneuern mit `invalid_grant`.
- **Aufräumen:** Stattdessen täglich per Cron
  `criticalmass:oauth2:purge-expired-tokens` (`--dry-run` zählt nur). Der Befehl
  löscht abgelaufene und widerrufene Tokens und Codes samt der darin
  gespeicherten Kontokennung und behält jedes Access-Token, auf das noch ein
  gültiges Refresh-Token zeigt. Clients löscht er nicht.

## Client einrichten

- **Claude / ChatGPT (Remote Connector):** als Server-URL die MCP-URL angeben
  (`https://<host>/mcp`). Der Connector findet Authorization-Server und
  Registrierung selbstständig über die Well-Known-Endpunkte.
- **Claude Desktop / Code:** Remote-MCP-Server mit derselben URL eintragen.

## Setup (Server)

Der OAuth-Authorization-Server (`league/oauth2-server-bundle`) braucht JWT-Keys
und Secrets (siehe `.env`-Block `league/oauth2-server-bundle`):

```bash
# Schlüsselpaar erzeugen (Passphrase = OAUTH_PASSPHRASE aus .env)
openssl genpkey -algorithm RSA -out config/jwt/private.pem -aes256 \
  -pass "pass:$OAUTH_PASSPHRASE" -pkeyopt rsa_keygen_bits:2048
openssl pkey -in config/jwt/private.pem -passin "pass:$OAUTH_PASSPHRASE" \
  -pubout -out config/jwt/public.pem

# OAUTH_ENCRYPTION_KEY für die .env.local erzeugen; mit dem Platzhalter aus
# .env.dist antworten /token und /authorize außerhalb von dev und test nicht
openssl rand -hex 16

# OAuth2-Tabellen anlegen
php bin/console doctrine:migrations:migrate
```

Die Test-Keys unter `config/jwt/test/` sind bewusst eingecheckt (nur
`APP_ENV=test`, keine Geheimnisse); die Dev-/Prod-Keys bleiben gitignored.
