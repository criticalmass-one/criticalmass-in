# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

**criticalmass.in** — web platform for coordinating and documenting Critical Mass bicycle rides worldwide. Manages cities, rides/events, participants, GPS tracks, photos, forums, and statistics.

**Stack:** Symfony 8.1 (kein LTS, Wartung bis 01/2027), Doctrine ORM 3 / DBAL 4 mit DoctrineBundle 3, PHP 8.5 (composer.json erlaubt >=8.4, maltehuebner/ordered-entities-bundle verlangt aber ^8.5), **PostgreSQL 17** (seit 05.09.2026; vorher MariaDB, siehe unten), Bootstrap 5, Webpack Encore with Stimulus

## Common Commands

### Testing
```bash
composer test              # Full cycle: drop DB, create schema, load fixtures, run PHPUnit
composer test:run          # Just run PHPUnit (no DB reset)
composer test:api          # Only API test suite
vendor/bin/phpunit tests/Path/To/TestFile.php              # Single test file
vendor/bin/phpunit --filter testMethodName                  # Single test method
npm test                   # JS tests (tests/js, node --test; needs Node 22.7+, checked with 24)
# **Ein Suite-Lauf ist nur reproduzierbar, wenn vorher DREI Dinge weg sind.**
# Sonst misst man die Vorgeschichte statt den Code — zwei Vergleiche zwischen
# main und einem Branch lieferten so 341 Fehler gegen 35, obwohl beide Staende
# vollstaendig gruen sind:
#   1. die Testdatenbank (composer test:db:reset) — die Suite ueberschreibt
#      ihren eigenen Bestand,
#   2. var/cache/test — dort liegt der Zustand des API-Ratenbegrenzers. Die
#      Suite schreibt mehr als 120 API-Anfragen je 15 Minuten und wirft sich
#      beim zweiten Lauf selbst mit 429ern zurueck,
#   3. der FilesystemAdapter von CachedTimeline in sys_get_temp_dir():
#        find "$(php -r 'echo sys_get_temp_dir();')/symfony-cache" -maxdepth 1 \
#          -name '*criticalmass-timeline*' -exec rm -rf {} +
#      Er wird an der Cache-Konfiguration vorbei gebaut, ueberdauert Laeufe und
#      laesst Startseiten-Tests gruen aussehen, ohne etwas zu pruefen.
#      (In zsh scheitert das Glob-Muster ohne Treffer — deshalb `find`.)
# Controller/DB tests brauchen eine laufende Datenbank; reine Unit-Tests laufen ohne.
# Die CI faehrt PostgreSQL 17, wie die Produktion. Der Code ist portabel geblieben
# und besteht die Suite auch gegen MariaDB — das ist aber nicht mehr die Zielplattform.
# Use `php bin/console ...` (the bare `bin/console` may report "permission denied").
# Console commands often need more memory: `php -d memory_limit=-1 bin/console ...`
```

**Time-dependent tests:** `phpunit.dist.xml` wires Symfony's `SymfonyExtension` with
`clock-mock-namespaces=App`, so unqualified `time()` calls inside `App\…` are mockable.
That is why e.g. `RideRepository` builds "now" via
`new \DateTime('@' . time())` — do not "simplify" this to `new \DateTime()`. Test pattern (see `tests/Repository/RideRepositoryTest.php`):
tag the test `#[Group('time-sensitive')]`, then `ClockMock::register(TheClass::class)` +
`ClockMock::withClockMock($timestamp)`; reset with `ClockMock::withClockMock(false)` in
`tearDown()`. Fixtures compute ride dates **relative to load time**
(`RideFixtures`: `"±N months last friday 19:00"`), so tests must not assume absolute
dates — read the fixture entity's datetime from the DB and set the mock clock relative
to it.

**"Current ride" semantics:** `RideRepository::findCurrentRideForCity()` returns the next
ride with `dateTime >= now − CURRENT_RIDE_GRACE_HOURS` (4 h), i.e. a ride that already
started stays "current" during the grace period — on the city page (old and v2),
`/api/{citySlug}/current` and the MCP `GetCurrentRideTool`. The city list uses
`findCurrentRidesIndexedByCityId()`, which shares the same threshold via
`getCurrentRideThreshold()` — keep both in sync.

### Database Migrations

```bash
php bin/console doctrine:migrations:migrate       # apply
php bin/console doctrine:migrations:status
```

**Die CI führt Migrationen nie aus.** `composer test:db:reset` baut das Schema mit
`doctrine:schema:drop --full-database` → `schema:create` → `fixtures:load`. Ein grüner
CI-Lauf sagt daher **nichts** über eine Migration aus — genau dadurch blieb jahrelang
unbemerkt, dass 97 der bis dahin 119 Migrationen `getDatabasePlatform()->getName()` riefen,
eine Methode, die DBAL 4 entfernt hat, und die Kette nicht mehr von null abspielbar war.

**Jede neue Migration deshalb lokal gegen eine Wegwerf-Datenbank prüfen:** leere DB →
`migrations:migrate` → `schema:update --dump-sql` muss „Nothing to update" melden, und
`migrations:migrate prev` einmal zurück. Die echte Dev-DB dabei nie anfassen.

Die Geschichte beginnt bei der Baseline `Version20260904120000` (31 Tabellen, 91
Anweisungen). Die 119 Migrationen davor stehen in der Git-Historie. **Bestehende
Datenbanken führen die Baseline nicht aus, sondern tragen sie als erledigt ein:**

```bash
php bin/console doctrine:migrations:version 'DoctrineMigrations\Version20260904120000' --add
# danach die Altmeldungen entfernen:
# DELETE FROM doctrine_migration_versions WHERE version <> 'DoctrineMigrations\\Version20260904120000';
```

**Die Baseline ist reines PostgreSQL** und bricht auf anderen Plattformen per `abortIf` ab.
Eine leere PostgreSQL-17-Datenbank laesst sich damit von null migrieren. Achtung bei
`migrations:migrate prev`: `Version20260904130000` ueberspringt sich selbst und wird nie
als ausgefuehrt eingetragen, `prev` laeuft deshalb vorwaerts statt zurueck. Einen Schritt
zurueck geht es mit `doctrine:migrations:execute --down '<Version>'`.

**Spaltennamen sind in PostgreSQL kleingeschrieben.** Doctrine legt sie unquotiert an,
PostgreSQL faltet sie: `dateTime` heisst dort `datetime`. In rohem SQL camelCase
deshalb **nicht** quoten — `"dateTime"` greift ins Leere.

**Vorsicht bei `schema:update`:** Das Produktivschema weicht in 18 Punkten vom Entity-Modell
ab. 13 davon sind folgenlose `(DC2Type:…)`-Spaltenkommentare, aber vier Spalten kennt kein
Entity mehr und sie enthalten Daten (`track.estimate_id`, `track.md5Hash`, `track.geoJson`,
`social_network_profile.mainNetwork`). Ein `--force` gegen die Produktion würde sie
unumkehrbar löschen — immer erst `--dump-sql` lesen.

### Static Analysis
```bash
vendor/bin/phpstan analyse                  # PHPStan level 6
# Baseline: phpstan-baseline.neon — update when adding accepted errors
# If the parallel run crashes in a worker (seen on PHP 8.5), analyse specific
# paths single-process: vendor/bin/phpstan analyse <paths> --debug
```

### Package Audits
```bash
composer audit --locked                      # must be clean
npm audit --package-lock-only --omit=dev     # must be clean
npm audit --package-lock-only                # build tools: CI fails on unknown "high" ones
```
Runs daily and on lock file changes (`.github/workflows/audit.yml`). A Composer advisory without a
fixed version goes into `config.audit.ignore` in `composer.json`, with a reason; one for npm build
tools goes into `KNOWN_ADVISORIES` in the workflow. Packages shipped to the browser belong into
`dependencies`, not `devDependencies`, so the strict check covers them. Actions are pinned
to commit SHAs (version as comment); Dependabot (`.github/dependabot.yml`) opens one grouped PR per
ecosystem and week. CI does not build the frontend, so run `npm ci && npm run build` before merging
an npm update.

### Frontend Assets
```bash
# Braucht Node 20+. Liegt eine ältere Version im PATH, bricht encore mit
# "SyntaxError: Unexpected token '?'" ab — dann z. B.
# export PATH="$HOME/.nvm/versions/node/v20.18.1/bin:$PATH"
yarn dev          # Build once for development
yarn watch        # Dev build with file watching
yarn build        # Production build
```

### Docker Services
```bash
docker-compose up -d      # MariaDB (port 8002), Mailcatcher (port 1080)
# Achtung: docker-compose.yaml faehrt noch MariaDB. Fuer einen Lauf gegen die
# Zielplattform stattdessen einen Wegwerf-Container nehmen:
#   docker run -d --name pg -p 55432:5432 -e POSTGRES_PASSWORD=postgres \
#     -e POSTGRES_DB=cm postgres:17
# und in .env.test.local eine passende DATABASE_URL setzen.
```

## Architecture

### Source Layout (`src/`)

- **`Entity/`** — 25 Doctrine entities. Core: `City`, `Ride`, `Track`, `Photo`, `User`, `Participation`, `RideEstimate`. Entities use PHP attribute mapping and implement interfaces from `EntityInterface/` (e.g. `CoordinateInterface`, `PhotoInterface`, `RouteableInterface`).
- **`Controller/`** — Web controllers + `Controller/Api/` for REST API endpoints (documented via NelmioApiDocBundle at `/api/doc`)
- **`Criticalmass/`** — Domain logic (~30 sub-namespaces): `Image/` (photo processing), `Geo/` (GPS/coordinates), `DataQuery/` (API filtering), `Participation/`, `Statistic/`, `Timeline/`, `RideNamer/`, `Router/` (custom entity routing), etc.
- **`Repository/`** — One Doctrine repository per entity
- **`Command/`** — Console commands: `Cycles/`, `Photo/`, `Track/`, `Statistic/`, `SocialNetwork/`
- **`EventSubscriber/`** — Domain event subscribers for Photo, Track, Participation, RideEstimate, etc.
- **`ValueResolver/`** — Symfony argument resolvers for `City`, `Region`, `Ride`, `Thread` (resolved from route slugs)
- **`Twig/Extension/`** — 9 custom extensions (Router, DateTime, Seo, SocialNetwork, etc.)

### API-Serialisierung nur mit Gruppen

`CriticalSerializer` verweigert jede Entity ohne Serialisierungsgruppen (`UngroupedSerializationException`,
Fund F3 vom 21.12.2026): ohne Gruppen gab der ObjectNormalizer alle Getter samt Relationen aus, so gingen
gelöschte Tracks über `Ride::$tracks` hinaus. Jeder `createStandardResponse()`/`serialize()`-Aufruf nennt deshalb
seine Gruppen; `CriticalSerializerInterface::ALLOW_UNGROUPED` ist nur für Tests (ein Test prüft `src/`).
Relationen gehen nur gefiltert hinaus: `Ride::getVisibleTracks()`/`getVisiblePosts()`/
`getVisibleSocialNetworkProfiles()`, `City::getVisibleSocialNetworkProfiles()`; `City::getCurrentRide()` ist
`#[Ignore]`. Feste Gruppensätze: `City::DETAIL_GROUPS` (`/api/{citySlug}`), `CityCycle::API_GROUPS` (`/api/cycles`,
liefert dem ride-generator Rechenregel und Sondertage), `socialnetwork-profile` (nur die beiden
socialnetwork-profiles-Endpunkte, aktive Profile, mit `additional_data` — feeds setzt das Feld beim Import
sonst auf null), `estimate`, `city-activity`, `location`, `subride-list`. Abrufstatus, Abruffehler und
`feeds_profile_id` stehen in `SocialNetworkProfile::INTERNAL_GROUP`; die GET-Endpunkte geben sie nur bei gültigem
`X-Criticalmass-Token` oder einem API-Token mit `socialnetwork:read` aus, unabhängig von `API_SCOPES_ENFORCED`.

### Zugriff auf die API

Jeder Endpunkt unter `/api` nennt mit `#[ApiAccess]` sein Recht (`ApiScope`) oder `serviceOnly`; ohne Angabe gilt er als
gesperrt. `API_SCOPES_ENFORCED=1` schaltet die Lesesperre ein (Standard 0, dann wird nur protokolliert, was sie träfe).
Eingeschaltet bleibt ohne Token genau eine Abfrage frei: `GET /api/ride` mit `centerLatitude`, `centerLongitude`,
`radius` (höchstens 20), `year` (ab 1990), `month` und wahlweise `extended` (`PublicRideQuery`) — Karten-Apps im Umlauf stellen
genau diese, deshalb dort weder Parameter noch Antwortformat ändern. Die Antwort enthält dann nur die Felder aus
`Ride::PUBLIC_LIST_GROUP` und `Ride::PUBLIC_EXTENDED_LIST_GROUP` (was die Critical-Maps-App liest); mit `ride:read`, mit dem
Dienst-Token oder bei ausgeschalteter Sperre bleibt sie vollständig. Alles andere: 401 ohne Token, 403 ohne Recht; eine
Anmeldung im Browser ersetzt kein Token, eigenes JavaScript darf also nicht aus `/api` lesen. Das Dienst-Token
(`X-Criticalmass-Token`) liest alles.

Nutzer-Tokens gibt es in zwei Varianten (`ApiTokenVariant`, beim Beantragen gewählt, danach fest): `ReadWrite` mit einzeln
freigegebenen Rechten, nur in der Kopfzeile, 25.000 Aufrufe am Tag; `ReadOnly` ohne jedes Schreibrecht, beim Lesen (GET,
HEAD) auch als `?token=cm_…`, 1.000 Aufrufe am Tag. Ein Tag ist der Kalendertag in Berliner Zeit (`ApiTokenDailyLimit`,
Drosseln `api_token_daily_…`), das Dienst-Token ist ausgenommen, gilt nie als Parameter und geht als Kopfzeile
einem mitgeschickten `?token=…` vor. `ApiTokenParameterSubscriber`
nimmt den Parameter vor allen anderen Listenern aus der Anfrage; im übrigen Code taucht er nirgends auf, gelesen wird das
Token nur über `ApiTokenRequestMatcher::extract()`. Zugriffslogs des Webservers sehen die Adresse trotzdem.

Die Kartendaten der Seiten (`/map/…`, `/{stadt}/{tour}/mapdata`) liegen außerhalb von `/api` und bleiben ohne Token
lesbar; `MapDataRateLimitSubscriber` drosselt sie je Client-Netz. Eine neue solche Route dort eintragen.

Die Obergrenzen für `size` (`ListParameterConverter`) liegen mit geprüftem Token (`ApiGrant`) bei 10.000, für Touren mit
`extended` bei 5.000; solche Listen gibt der `RideController` in Portionen aus, damit der Speicher reicht.

**Zugriffsprotokoll (`api_access_log`):** Mit 429 abgewiesene Anfragen stehen nur im Tageszähler (`api_access_daily`).
Alte Zeilen löscht `criticalmass:api:purge-access-log --days=N [--dry-run]`. `--days` hat keine Vorgabe und der Befehl
keinen Cron, weil die Datenschutzerklärung keine Frist nennt; wer eine festlegt, ändert beides zusammen.

### Custom Entity Router

Notable pattern: entities are annotated with `#[Routing\DefaultRoute]` and `#[Routing\RouteParameter]` attributes. The `DelegatedRouterManager` in `src/Criticalmass/Router/` generates canonical URLs for any entity by introspecting these attributes. Used extensively in Twig via `RouterTwigExtension`.

### Umkreissuchen

- **`findNearCities()` und `findRidesForLocation()`** rechnen mit `ST_DWithin` über `coordinates::geography` und
  brauchen dafür die Ausdrucksindizes aus `Version20261229210000`. Ein GiST-Index auf `coordinates` allein gilt nur für
  `geometry`. Doctrine kennt Ausdrucksindizes nicht: Sie stehen nur in der Migration, `schema:create` legt sie nicht an.
- **Kartenausschnitt der API** (`BoundingBoxQuery` in `src/Criticalmass/DataQuery/Query/`): Was dazugehört, entscheiden die
  Vergleiche mit `latitude` und `longitude`; `ST_Intersects` auf `coordinates` grenzt nur über den GiST-Index vor. Bei
  Breite 0 oder Länge 0 ist `coordinates` null, dann bleibt der Vorfilter weg. Nicht durch `ST_Within` ersetzen: Es lässt
  Punkte auf dem Rand aus. Gemessen mit 28.000 / 90.000 erfundenen Zeilen: 6 → 0,2 ms / 21 → 1,4 ms.
  Wer Orte per SQL einträgt, muss `coordinates` mitschreiben, sonst fehlen sie hier und in den Umkreissuchen.
- **Umkreis der API** (`RadiusQuery` und `OrderDistanceParameter` im dataquery-bundle) rechnet weiter mit `latitude` und
  `longitude` auf einer Kugel von 6371 km. Über `coordinates` fehlten Touren ohne Treffpunkt (0/0) und solche knapp
  innerhalb des Umkreises; `RadiusQueryContractTest` hält das fest. Deshalb bleibt auch `beberlei/doctrineextensions`:
  Das Bundle schreibt DQL mit `ASIN`, `COS`, `POWER`, `RADIANS` und `SIN`.

### Zeitzonen

PHP läuft in Prod mit `date.timezone = UTC`, Doctrine schreibt über `UTCDateTimeType`. Drei Konventionen, die
man nicht verwechseln darf:

- `ride.datetime` ist **UTC**; anzeigen mit `|date(…, ride.city.timezone)`.
- `city_cycle.time` und `subride.datetime` sind **Ortszeit der Stadt ohne Umrechnung**; anzeigen mit
  `|date('H:i', 'UTC')` bzw. `.format('H:i')`. Wer eine Mini-Mass aus einer Tour ableitet, rechnet deren
  UTC-Zeit erst in Ortszeit um (`SubrideController::localWallTime()`). Alle Bestandsdaten folgen dem (#1569).
- Daten von Hand per SQL eintragen: Ortszeit über `… at time zone c.timezone at time zone 'UTC'` nach UTC
  bringen. Beim Alex-Pretti-Import (#1556) stand die Ortszeit als UTC in der Datenbank.

### Unified Upload (tracks + photos)

Users upload GPX/FIT **tracks and photos through one form** at `/upload` (`UnifiedUploadController`, Uppy dashboard, one POST per file to `/upload/file`). There is no import through the Strava API any more (removed 12/2026, #1371) and it must not come back: the API Agreement's retention/deletion rules (Policy §6.2/§6.3/§7.4) forbid permanently and publicly archiving API-sourced data (epic #1388). What remains on purpose: signing in with Strava, the tracks imported earlier (`TRACK_SOURCE_STRAVA`, `track.stravaactitityid`) and the old rows in `track_candidate` with `CANDIDATE_SOURCE_STRAVA`. `UploadDispatcher` (`Criticalmass/Upload/`) routes each file by extension to a handler that parses it into a **candidate** and either matches it to a ride or parks it for review:

- **Tracks** (`.gpx`, `.fit`) → `TrackUploadHandler` → `UploadedTrackCandidateFactory` → `TrackImportCandidate` → `TrackDecider` (voters in `Criticalmass/MassTrackImport/Voter/`, threshold 0.75, wired via `TrackVoterPass`) → `FileTrackImporter` turns a confirmed candidate into a `Track`. FIT is normalised to GPX on ingest (`Geo/FitService/FitToGpxConverter`), so everything downstream stays GPX-only. FIT is read by our own `Geo/FitService/FitReader` (linear, only the record/session fields we use) — the former library `adriangibbons/php-fit-file-analysis` was abandoned and quadratic (security finding G1, 12/2026). **Every uploaded track file goes through `Geo/TrackFile/TrackFileNormalizer`**, which enforces `TrackFileLimits` *before* parsing: 20 MB per upload, unpacked FIT 10 MB / GPX and TCX 20 MB, at most 200,000 points, and for GPX/TCX no DTD, at most 1.25 million XML nodes (elements + attributes) and capped `trk`/`rte`/`trkseg`/`link` counts (libxml memory is outside `memory_limit`). **All of these checks read raw bytes, so `assertXmlLimits()` first rejects every encoding in which the parser would see other characters than the byte scan** (`assertXmlEncoding()`, 12/2026): any NUL byte, wherever it is (UTF-16/UTF-32 with or without BOM; also leading and trailing ones — libxml 2.9 stops reading at a trailing NUL, 2.14 rejects the file), a UTF-16 BOM, the EBCDIC signature, and any `encoding` in the XML declaration other than UTF-8, US-ASCII, ISO-8859-1, ISO-8859-15 or windows-1252 (libxml reads UTF-7 and EBCDIC via iconv; a `<!DOCTYPE` in those files is not these bytes). A UTF-8 BOM is fine; FIT is binary and never passes this check. New XML checks on raw bytes belong behind that guard, and new upload paths must go through the normalizer: `TcxToGpxConverter` checks nothing itself and only takes text the normalizer has read. It strips `TcxToGpxConverter::LEADING_PADDING` (what `ltrim()` strips: whitespace, vertical tab, NUL) before parsing, and the guard skips exactly that constant before it looks for the XML declaration — whoever strips more there (a BOM, say) must extend the guard. Local unit tests in a worktree whose `vendor` is a symlink load `App\` from the symlink's target, not from the worktree; run them with a bootstrap that prepends a PSR-4 loader for the worktree's `src/` and `tests/`, or rely on CI. On the ride page it memoises the conversion so validator and controller parse once. `FitReader` precomputes the offsets of the fields it reads per definition — a data message must never cost O(declared fields). `/addtrack` and `/upload/file` share the `upload` rate limiter (key `user-<id>`); `/addtrack` persists and processes the track in one transaction. Trim/time-shift POSTs use the `track_edit` limiter; the range page and photo geolocation read a cached compact point index (`GpxService`, keyed by file mtime/size) instead of parsing the GPX per request. Sensor data survives the conversion (`Geo/GpxService/TrackPointSensors`): heart rate, cadence, temperature and speed (m/s) go into the Garmin `gpxtpx:TrackPointExtension`, power into a plain `<power>` element like Strava's GPX export. phpGPX writes prefixed unknown extensions (e.g. `pwr:PowerInWatts`) back without a namespace declaration, so uploads are normalised to `<power>` first. The original upload file is not kept — what a converter drops is gone for good.
- **Images** (`.jpg/.jpeg/.png/.webp/.gif/.heic/.heif`) → `PhotoUploadHandler` → `PhotoCandidateFactory` → `PhotoImportCandidate` (staged **outside the web root** in `var/photo-candidates`, #1395) → `PhotoDecider` (date + GPS proximity) → `PhotoCandidateImporter` turns a confirmed gallery into `Photo`s via the normal `PhotoUploadedEvent` enrichment. HEIC/HEIF are normalised to JPEG on ingest (`PhotoImport/Normalizer/ImagickPhotoNormalizer`, EXIF preserved for date/GPS matching).

The photo pipeline in `Criticalmass/PhotoImport/` deliberately mirrors the track pipeline in `Criticalmass/MassTrackImport/` (`PhotoImportCandidate`↔`TrackImportCandidate`, factory/decider/importer, HEIC→JPEG ↔ FIT→GPX). Both candidate entities are source-agnostic (`source`/`fileHash`/`originalName`).

Everything is confirmed on **one review page** at `/upload/review` (`UnifiedReviewController`): **photos are reviewed per whole gallery** (grouped by capture date via `UploadReviewAssembler`, never per single photo) — confirm to the suggested ride, reassign to another ride **on the same date**, or reject the whole gallery; tracks are confirmed/rejected or reassigned to a same-date ride. The old `/trackupload/bulk` (Dropzone) and `/trackupload/review` routes redirect here. Housekeeping: `criticalmass:tracks:purge-import-candidates` (#1387, meant to run daily by cron) and `criticalmass:photos:purge-import-candidates` remove rejected candidates, those never confirmed within 30 days (`--max-age`) and files without a row that are older than a day; always look at `--dry-run` first. The photo variant permanently deletes unconfirmed photo uploads: do not schedule or run it without explicit approval of the operator. They only touch the staging storage (`var/photo-candidates`, `tracks/candidates`), never published photos or tracks. `criticalmass:tracks:purge-import-candidates --strava-candidates` is a separate one-off run that removes the rows left by the discontinued Strava import and nothing else. Per-ride single uploads still exist: `TrackUploadController` (`/{city}/{ride}/addtrack`) and `PhotoUploadController` (`/{city}/{ride}/addphoto`).

**Staged files belong to one account:** the path carries the user id (`<user>/<sha1>.<ext>`, `candidates/<user>/<sha1>.gpx`), so discarding or importing never touches another account's copy of the same file. Always use the stored path (`stagedFilename`, `trackFilename`); older rows have none of these directories and may share a file, so every place that deletes one asks `isStagedFileShared()`/`isTrackFileShared()` first.

**Daily limits per account** (`Criticalmass/Upload/Quota/UploadQuota`, limiters `upload_daily_files` and `upload_daily_volume`): call `isExhausted()` before storing and `record()` after; duplicates and skipped files do not count. City and ride image forms go through `ImageFormThrottle::accept()` between `handleRequest()` and `isValid()`; without an image the form is not throttled.

**Storing and matching:** original names go through `Upload/Naming/OriginalFilename::clean()` (control characters, 255 characters, extension kept). `UploadCandidateStore` writes file and row together and removes the file if the row cannot be stored. The review page shows 50 tracks per page, "Alle übernehmen/verwerfen" act on all of them. A photo candidate is imported in one transaction that locks its row, so parallel confirmations import it once. Track matching compares against at most 150 stored routes per ride (3 per account), the grid keeps at most 200,000 points.

**Temporary copies:** whoever calls `UploadFaker::fakeUpload()` removes the returned file with `discard()` in a `finally` block, after the last reader (`PhotoUploadedEvent` still reads EXIF from it).

**Frontend note:** the uploader is **Uppy** (`assets/controllers/unified_upload_controller.js`), no Compressor plugin so image EXIF survives. The `@uppy/*` packages are declared in `package.json`, but `package-lock.json` is **frozen** — `webpack`/`@babel/core` are not declared deps and survive only via the committed lock, so any re-resolution (`npm install`/`yarn install`) breaks the tree; use `npm ci`, and regenerate the lock deliberately when adding frontend deps. Frontend assets are **not** built in CI.

**Housekeeping belongs in the crontab** — without it, rejected and never-confirmed uploads stay forever (#1707). Run each once with `--dry-run` before scheduling it:

```
27 3 * * *  php -d memory_limit=-1 bin/console criticalmass:photos:purge-import-candidates --quiet
37 3 * * *  php -d memory_limit=-1 bin/console criticalmass:tracks:purge-import-candidates --quiet
47 3 * * *  php -d memory_limit=-1 bin/console criticalmass:removed-content:purge --quiet
17 * * * *  php -d memory_limit=-1 bin/console criticalmass:tracks:remove-withdrawn-map-images --quiet
```

**What a track file is, is decided by its content** (`Geo/TrackFile/TrackFileContent`), not by name or MIME type: finfo reports FIT as `application/octet-stream` like any other binary and some GPX as `text/html`. The name only picks the pipeline (track or photo) and is the fallback when the content is unknown. Stored tracks are always `<uniqid>.gpx` (`Upload/Naming/TrackFileNamer`).

#### Ablage der Uploads

Je Art einstellbar über `UPLOAD_DIR_TRACKS`, `_PHOTOS`, `_CITIES`, `_RIDES`, `_TEASER` und `_USERS` (absolute Pfade, `config/services.yaml`); Vorgabe ist `public/…`. Im Code immer `upload_destination.*` benutzen, nie `public/photos` zusammensetzen.

- **Die Anwendung verschiebt keine Dateien.** Umzug: Verzeichnis verschieben, Variable setzen, `cache:clear`. Auf demselben Dateisystem ist das Verschieben ein Umbenennen, unabhängig von der Größe. Die Einstellung zählt erst, wenn die Dateien dort liegen, sonst fehlen alle Originale.
- `public/media/cache` zieht **nicht** mit um: nginx liefert es direkt aus, und für rund 1.000 Fotos ist es die einzige Kopie.
- Ausgeliefert werden Originale nur über Controller; alle Templates benutzen Liip-Fassungen. `public/.htaccess` sperrt alle Upload-Verzeichnisse (`tracks`, `photos`, `users`, `cities`, `rides`, `teaser`) ganz und dort samt `media` jede Skript-Endung.

### Aktivitäten (private Aufzeichnungen, später caldera.cc)

Seit 12/2026 können Nutzer **alle** eigenen Aufzeichnungen ablegen, nicht nur die einer Critical Mass — als Ersatz für das, was Strava über seine API nicht mehr hergibt. Der Bereich soll später unter dem Namen **caldera.cc** laufen (selbe App, selbe Konten, zweite Adresse mit eigenem Rahmen; Entscheidung des Nutzers vom 16.12.2026). **Vorerst nur für Konten mit `ROLE_ACTIVITIES`** (`bin/console criticalmass:user:role <konto> ROLE_ACTIVITIES`).

- **`Activity` ist eine eigene Tabelle und bewusst kein Track ohne Tour.** Aktivitäten beginnen an der Haustür. Alles, was Tracks liest (Statistik, API, Stadtseiten, Timeline, Datenexport), kennt die Tabelle nicht — so kann nichts durchsickern. Wer hier etwas „wiederverwendet“ und Aktivitäten in `track` schreibt, macht sie öffentlich.
- **Nur der Besitzer sieht eine Aktivität**, auch Admins nicht; fremde Nummern ergeben 404 (`ActivityController`, `/aktivitaeten`, `/aktivitaeten/{id}`). Ohne die Rolle antwortet schon `access_control` (`^/aktivitaeten`), bevor etwas geladen wird; `{id}` ist deshalb auch kein Entity-Argument. Jede Antwort geht durch `keepPrivate()` (`private, no-store`, in `App\Controller\AbstractController`).
- **Import:** `ActivityImporter` (`Criticalmass/Activity/`) nimmt GPX, FIT, TCX, auch `.gz` (`TrackFileNormalizer`), rechnet die Kennzahlen mit dem `TrackAnalyzer` und schreibt sie fertig in die Zeile — Listen, Summen und später Kalender brauchen die Datei nicht. Dieselbe Datei (SHA-1 des Originals je Nutzer) wird nur einmal angenommen. Der Importer flusht nicht.
- **Dateien** liegen gepackt als `var/activities/<user>/<hh>/<hash>.gpx.gz` (`ActivityFileStorage`, Flysystem `flysystem_activity`), **außerhalb des Web-Verzeichnisses**. `var/activities` ist kein Cache: bei Deploy und Serverumzug mitnehmen, nie mit `var/` aufräumen.
- **Auswertungen der Einzelansicht** merkt sich der Pool `cache.activity_analysis` 30 Tage unter `var/activities-cache` (Modus 700, `PrivateFilesystemAdapter`), bewusst nicht unter `var/cache`. Der Ordner darf jederzeit weg, alles darin wird neu gerechnet. Verfallene Dateien räumt nur `bin/console cache:pool:prune` weg. Die Auswertungen der Tour-Tracks (`TrackAnalysisProvider`, ebenfalls Puls und Leistung) liegen am selben Ort im Pool `cache.track_analysis`.
- **Strava-Export einlesen:** `bin/console criticalmass:activities:import-strava-export <konto> <verzeichnis> [--timezone=Europe/Berlin] [--limit=N] [--dry-run]` liest den entpackten Kontoexport (`activities.csv` + `activities/`). Wiederholbar, ein abgebrochener Lauf setzt fort. `StravaExportReader` verlässt sich auf die Reihenfolge der ersten Spalten (Nummer, Datum, Name, Art) und erkennt die Dateispalte am Inhalt — Strava übersetzt die Spaltenköpfe in die Kontosprache. Zeilen ohne Datei (Krafttraining, von Hand eingetragen) werden gezählt und ausgelassen. **Stravas Kennzahlen gehen vor** (`RecordedNumbers`: Strecke, Zeiten, Anstieg, Tempo), damit die Zahlen mit Strava übereinstimmen — der `TrackAnalyzer` misst bei echten Daten rund doppelt so viel Anstieg. **Geteilten oder gekürzten Aktivitäten legt Strava die ganze Originaldatei bei**; `TimeWindow` schneidet anhand von Beginn und Dauer aus der Liste, der Hash gilt dann je Ausschnitt. Geschnitten wird nur, wenn der Ausschnitt Stravas Strecke näher kommt als die ganze Datei — bei alten Aufzeichnungen (2014–2016) stimmen Beginn und Dauer nicht.
- **Leistungskurve** (`/aktivitaeten/leistung`): `PowerCurveCalculator` rechnet beim Import die beste Durchschnittsleistung je Dauer aus und legt sie in `activity.powerCurve` ab (`{Sekunden: Watt}`, null ohne Leistungsmesser). Ein Messwert gilt höchstens 10 s, Pausen zählen 0 Watt, Werte über 2.500 W gelten als Aussetzer. Ändern sich Dauern oder Regeln, müssen die Kurven aus den Dateien nachgerechnet werden — einen Befehl dafür gibt es noch nicht.
- **Aufzeichnungen ohne GPS** (Rolle, Halle; nur FIT und TCX): Der normale Weg wirft `NoGpsPointsException`, der Importer liest dann per `TrackFileNormalizer::loadSensorFile()` nur die Messwerte. Karte, Polylinie und Startpunkt sind null, Strecke kommt aus dem Tempowert, abgelegt wird `….sensors.json.gz` statt GPX — nie 0/0 als Platzhalter. Alles, was Aktivitäten auf Karten zeichnet, muss `polyline IS NOT NULL` prüfen. Für Tracks bleibt GPS Pflicht.
- **Zeit:** `startedAt` ist UTC, `timezone` nennt die Zone, in der der Tag zählt. Der Jahresfilter der Liste schneidet vorerst an UTC-Jahresgrenzen.
- **Heatmap** (`/aktivitaeten/heatmap`): dieselbe Karte wie `/profile/heatmap` (`Profile/Heatmap/_map.html.twig`, `user_heatmap_controller.js`), nur lädt der Browser jahresweise nach (`/aktivitaeten/heatmap/{jahr}`), und `HeatLineLayer` zählt die Fahrten je Bildpunkt und färbt logarithmisch (`counting`) — sonst wäre bei Tausenden Aktivitäten jede Alltagsstrecke gleich hell.
- **Kalender:** `/aktivitaeten/kalender/{jahr}` (Monatskacheln, Balken je Tag und Woche) und `/aktivitaeten/kalender/{jahr}/{monat}` (Wochenraster). `ActivityCalendarBuilder` ordnet nach dem **Ortstag** der Aktivität, nicht nach dem UTC-Tag, und lädt deshalb mit einem Tag Rand. Balken sind reines CSS, kein Skript.
- **Noch nicht gebaut:** Feed mit Kartenbildern, Fitness/Form, Upload im Browser, Löschen/Bearbeiten, Aufnahme in den Datenexport (`/profile/export`), der Rahmen für caldera.cc.

### Routenverlauf an einer Tour (`/{citySlug}/{rideIdentifier}/routenverlauf`)

Der öffentliche Verlauf einer Tour: `RideRoute` (Tabelle `ride_route`), `RideRouteController`, `Criticalmass/RideRoute/`. Eine **eigene Kopie** des Verlaufs, kein Verweis auf eine private Route. Nichts davon steht in API oder MCP (keine Serialisierungsgruppen).

- **Jedes angemeldete Konto darf setzen, ersetzen und entfernen** (`ROLE_USER` wie beim Bearbeiten der Tour, entschieden am 23.12.2026: „ist ja ein Wiki“). Kein Voter, keine eigene Rolle. `user_id` (gesetzt von) und `disabled_by_id`/`disabledAt` (ersetzt oder entfernt von, wann) werden gespeichert und nirgends angezeigt; beim Zusammenführen doppelter Touren bleibt `disabled_by_id` leer.
- **Keine Zeile wird gelöscht, kein Verlauf gekürzt.** Ersetzen legt eine neue Zeile an, Ersetzen und Entfernen deaktivieren die alte (`RideRoute::disable()`). **Den eigenen Verlauf zu ersetzen oder zu entfernen leert Polylinie und Höhen sofort**, beim Entfernen auch die der früheren Verläufe desselben Kontos an dieser Tour. **Ersetzt oder entfernt ihn ein anderes Konto (auch ein Admin), bleibt der Inhalt 30 Tage in der Datenbank**, damit sich Vandalismus rückgängig machen lässt; danach leert ihn `criticalmass:ride-routes:clear-disabled` (täglicher Cron, `--dry-run`). Öffentlich ist er in der Zeit nirgends, nur im Datenexport des Kontos, das ihn gesetzt hat. Einen Knopf zum Wiederherstellen gibt es nicht. Es gilt die jüngste aktive Zeile (`RideRouteRepository::findActiveForRide()`). Was hochgeladen wird, ist samt Anfang und Ende öffentlich — es gibt keine Vorschau.
- **Ersetzen läuft in einer Transaktion mit Sperre auf die Tour** (`RideRouteManager`, `EntityManager::lock(…, PESSIMISTIC_WRITE)`), damit zwei gleichzeitige Änderungen nicht zwei aktive Zeilen hinterlassen. Einen partiellen Unique-Index gibt es bewusst nicht.
- **Formular `RideRouteType`: genau eine Quelle**, GPX-Datei oder eigene private Route. Die Auswahl gibt es nur mit `ROLE_ACTIVITIES` (Option `planned_route_owner`), als `EntityType` mit `query_builder` auf den Besitzer; eine fremde Nummer ist dort keine gültige Auswahl, und `RideRouteManager::setFromPlannedRoute()` prüft den Besitz noch einmal. Zur Auswahl stehen die 100 zuletzt geänderten Routen (`RideRouteType::MAX_CHOICES`). Der EntityType lädt dafür bei jedem Aufruf des Formulars ganze Zeilen samt Verlauf: an der Punktgrenze rund 0,6 MB je Route, im äußersten Fall (100 Routen mit je 20.000 Punkten und Höhen) rund 60 MB — an den Rohdaten gemessen, nicht am Hydrator. Eine Auswahl aus einer skalaren Abfrage (`ChoiceType`) käme ohne das aus, weicht aber von der Entscheidung für den `EntityType` ab und ist deshalb nicht gebaut. Die Datei liest der `PlannedRouteImporter`, also nur GPX und `.gpx.gz`; Größe, Dateiarten und `accept` stehen einmal als `PlannedRouteImporter::UPLOAD_*` und gelten für dieses Formular wie für den Import privater Routen (`RouteUploadFieldTest`). Fehler am Formular selbst (abgelaufenes CSRF-Token, POST über `post_max_size`) gibt `form_errors(form)` aus — ohne den Aufruf käme die Seite mit 422 und ohne Meldung zurück.
- **Höchstens 5.000 Punkte** (`RideRoute::MAX_POINTS`), weil die Polylinie als Data-Attribut in jeder Tourseite steht. Ausgedünnt wird nur darüber.
- **Sichtbar nur mit der Tour:** Bei abgesagter Tour (`enabled = false`) keine Linie und GPX 404, bei gesperrter Stadt gibt es alle drei Routen nicht (404). Das Formular selbst geht auch bei abgesagter Tour, damit sich ein Verlauf entfernen lässt; es zeigt dann aber weder Karte noch Länge, nur den Knopf zum Entfernen — sonst stünde die Linie für jedes angemeldete Konto im HTML.
- **Tourseite:** `RideController::showAction` reicht `rideRoute` immer durch (nicht nur bei vergangenen Touren); `ride_map_controller.js` zeichnet die Linie vor den Tracks und passt die Karte darauf ein, solange es keine Tracks gibt. Länge und GPX-Knopf stehen in der Info-Spalte, der Einstieg ins Formular im Aufklappmenü neben „Bearbeiten“. Die Route steht nicht in `listTracks`.
- **GPX** (`…/routenverlauf/gpx`, öffentlich, `RideRouteGpx`): derselbe Schreiber wie bei privaten Routen. Der Name hat höchstens 15 Zeichen und beginnt mit dem Ortstag („08.01. Hamburg“, „08.01 Stuttgart“) — Geräte zeigen oft nicht mehr. Der Name aus der hochgeladenen Datei oder der privaten Route wird nicht übernommen.
- **Drosseln:** `track_edit` und `ride_route_change` (30 am Tag, Admins ausgenommen) bei jedem Speichern und Entfernen, zusätzlich `upload` beim Hochladen einer Datei (nicht beim Übernehmen einer privaten Route). `track_edit` und `upload` teilt sich das Konto mit Track-Bearbeitung und den übrigen Uploads; die Kommentare in `rate_limiter.yaml` nennen die Verbraucher.
- **Priorität 70** wie `/edit` und `/profil`; kein anderes Muster trifft die drei Pfade (per `router:match` und über alle kompilierten Routen geprüft).
- **`RideMerger` hängt die Verläufe mit um** (`Ride::$rideRoutes`), sonst bricht `criticalmass:ride-duplicates:merge` am Fremdschlüssel. Hat die Zieltour schon einen aktiven Verlauf, bleibt der; mitgebrachte werden deaktiviert.
- **Noch offen:** v2-Fassung der Tourseite und des Formulars.

### Geplante Routen (privat, unter `/aktivitaeten/routen`)

Je Konto höchstens 2.000 Routen (`PlannedRouteRepository::MAX_PER_ACCOUNT`), Importe zählen zusätzlich als Upload. Entwürfe im `sessionStorage` entfernt das Abmelden (`forget_drafts_controller.js`, an jedes neue Abmeldeformular hängen).

Routen zum Nachfahren, getrennt von den Aufzeichnungen: `PlannedRoute` (Tabelle `planned_route`), `PlannedRouteController`, `Criticalmass/PlannedRoute/`. Wie Aktivitäten nur mit `ROLE_ACTIVITIES`, nur für den Besitzer (fremde Nummern 404, auch für Admins), alle Antworten `private, no-store`. Einstieg ist der Knopf „Routen“ in der Aktivitätenliste, kein Menüpunkt.

- **Keine Datei, keine PostGIS-Spalte:** Der Verlauf steht als kodierte Polylinie in der Zeile, die Höhen daneben als JSON-Liste mit **einem Wert je Punkt** (`RouteGeometry::decode()` verwirft die Höhen, wenn die Längen nicht passen). Höchstens 20.000 Punkte (`PlannedRoute::MAX_POINTS`). `profile` nennt das Routing-Profil und ist null, solange kein Abschnitt Wegen folgt; `waypoints` füllt der Editor (siehe unten), bei importierten Routen sind sie bis zum ersten Speichern dort null.
- **Import nur GPX und `.gpx.gz`** (`PlannedRouteImporter`). Die Endung wird geprüft, **bevor** der `TrackFileNormalizer` die Datei bekommt — der wandelt FIT und TCX nach Dateiname um, und TCX-Kurse scheitern dort. `#[ValidTrackFile]` gehört nicht an das Formularfeld: Der Validator verlangt Trackpunkte mit Zeit. Dateien in UTF-16/-32/-7 und EBCDIC lehnt der Importer ab, weil der Normalizer DTD und Punkte in den Rohbytes sucht: Nach optionalem UTF-8-BOM und Leerraum muss ein ASCII-`<` stehen, kein Nullbyte, und die **ganze** XML-Deklaration (bis `?>`, nicht nur die ersten Bytes) darf `encoding` höchstens einmal und nur mit einem ASCII-verträglichen Namen nennen. Tests zur Kodierung prüfen nur, **dass** abgelehnt wird, nicht die Meldung — je nach Stand lehnt schon der Normalizer ab und sagt es anders.
- **`RoutePointReader`:** Zeit ist optional, es gilt die Reihenfolge der Datei (nicht sortieren). Genommen wird der Track mit den meisten Punkten, alle Segmente hintereinander, und nur ohne Track die `<rte>` mit den meisten Punkten. Punkte auf 0/0 fallen weg.
- **Ausdünnen in Metern mit Höhe** (`RoutePointReducer`, 5 m, verdoppelt bis die Grenze passt, danach `PointCap`). `RadialDistance` taugt dafür nicht: Es rechnet in Grad und wirft die Höhe weg.
- **GPX-Export** (`PlannedRouteGpxWriter`): GPX 1.1, ein `<trk>` mit einem `<trkseg>`, `creator` gesetzt, **ohne Zeit**, höchstens 10.000 Punkte; ausgedünnt wird nur darüber, sonst Punkt für Punkt wie gespeichert (die Polylinie rundet auf etwa einen Meter, ein zweites Ausdünnen mit 5 m würde deshalb Punkte kosten). „Wie gespeichert“ gilt für die Lage: **Höhen an kurzen Lücken ergänzt der Schreiber** (`RouteGeometry::fillElevationGaps()`, siehe „Höhenprofil“ unten), vor dem Ausdünnen — auch im Datenexport und im öffentlichen GPX eines Tourverlaufs, die denselben Schreiber nutzen. Lange Lücken bleiben ohne `<ele>`; ob Garmin oder Wahoo so einen Punkt als 0 m lesen, ist ungeprüft. Von Hand per DOM statt über phpGPX, weil dessen Schreiber Koordinaten nahe 0° in Exponentenschreibweise ausgibt. Ob Garmin-Geräte einen Track ohne Zeit annehmen, ist nur am echten Gerät zu prüfen.
- **Löschen löscht wirklich** (`POST …/{id}/loeschen`, CSRF `planned_route_delete_<id>` im Feld `_token`) — die ausdrückliche Ausnahme von „nur deaktivieren“, entschieden am 23.12.2026. Umbenennen über `PlannedRouteTitleType`.
- **Der Seitentitel einer Route ist fest „Route“**, ebenso der Brotkrumen: Der Name einer privaten Route (oft eine Adresse) gehört nicht in Statistik, Verlauf oder Logs. Fehlermeldungen des Imports nennen nie Inhalte der Datei.
- **Anstieg und Luftlinie nicht kopieren:** `RouteGeometry` rechnet den Anstieg über `TrackAnalysis\ElevationGain` (dieselbe Schwelle von 3 m wie der `TrackAnalyzer`) und die Entfernung über `TrackRideMatcher::meters()`.
- **Listen sortieren und filtern nicht über die Adresse:** `PaginatorRequestParameterPass` entfernt den Sortier- und den Filter-Subscriber von KnpPaginator für die ganze Anwendung; `?sort=` und `?filterField=` bleiben wirkungslos.
- **`{id}` mit `\d{1,9}`:** Der `IdOutOfRangeSubscriber` fängt überlange Nummern nur bei GET ab, beim Löschen wäre es ein 500er.
- **Tests räumen selbst auf:** Routen aus dem Importer bekommen `source = 'test'`, über das Formular angelegte merkt sich der Test an der Nummer aus der Weiterleitung.
- **Die Ansicht zeichnet nicht gerechnete Abschnitte gestrichelt** wie der Editor (`assets/lib/route_runs.js`, getestet): `routed`-Abschnitte mit `pending` oder aus nur zwei Punkten. Das Template gibt der Karte dafür je Stützpunkt nur `i`, `mode` und `pending` mit. Distanz und Kacheln zählen so einen Abschnitt weiter als Gerade mit.
- **Noch nicht gebaut:** v2-Fassungen.

#### Routeneditor (`/aktivitaeten/routen/neu`, `/aktivitaeten/routen/{id}/bearbeiten`)

- **Der Browser schickt den ganzen Stand, der Server entscheidet.** `PlannedRouteType` hat die Profilwahl (`profile`), die Streckenführung (`preference`) und drei versteckte Felder (`polyline`, `waypoints`, `elevations` als JSON), **aber kein Titelfeld** (siehe „Titel“ unten); `PlannedRouteEditor::apply()` prüft alles, bevor es die Route anfasst, und rechnet Strecke und Anstieg selbst. Grenzen: 20.000 Punkte, 250 Stützpunkte, Höhen entweder je Punkt eine oder gar keine, kein Punkt auf 0/0. Die Lage der Stützpunkte nimmt der Server aus dem Verlauf, nicht aus der Liste. Gelesen wird mit `RouteGeometry::decodeCoordinates()` — `\Polyline::decode()` nimmt jeden Unsinn an und wirft unter PHP 8.5 je Zeichen eine Deprecation.
- **Stützpunkte:** `[{lat, lon, i, mode}]`, `i` ist der Index im Verlauf (aufsteigend, erster 0, letzter der letzte Punkt). **`mode` beschreibt den Abschnitt, der an diesem Punkt ankommt** (`straight`, `routed`, `imported`), beim ersten Stützpunkt ist er ohne Bedeutung. **Noch nicht gerechnet** ist ein `routed`-Abschnitt, wenn er nur aus zwei Punkten besteht oder sein Stützpunkt `pending: true` trägt (alter Verlauf nach einem Profilwechsel, siehe unten). Der Editor zeichnet ihn gestrichelt und fragt beim Öffnen und vor dem Speichern erneut. `pending` ist das einzige Feld, das der Server dem Browser glaubt, weil es sich nicht nachrechnen lässt — und nur als echtes `true` an einem `routed`-Abschnitt; sonst fällt es weg.
- **Titel:** Der Editor fragt keinen ab. Eine neue Route heißt „Route vom TT.MM.JJJJ“ (`PlannedRoute::defaultTitle()`, Tag in `Europe/Berlin` aus `createdAt`), beim Bearbeiten bleibt der Titel unberührt. Nach dem ersten Speichern merkt sich der Controller `planned_route_fresh_<id>` in der Sitzung; die Ansicht zeigt dann **einmal** die Titelkarte über der Karte, das Feld leer, mit `autofocus` und dem automatischen Titel als Platzhalter. Oben steht die Karte sonst nur bei einem abgelehnten Titel, in allen anderen Fällen unten und vorbelegt. Geändert wird der Titel weiter über `PlannedRouteTitleType` und `renameAction`. Ein Editor, der seit der Zeit mit Titelfeld offen ist, schickt noch `planned_route[title]`: `PlannedRouteType` verwirft genau diesen Schlüssel vor dem Prüfen (PRE_SUBMIT), jedes andere unbekannte Feld bleibt ein Fehler (kein `allow_extra_fields`).
- **Kein Umschalter „Gerade / Wege folgen“ mehr.** Mit Dienst entstehen nur `routed`-Abschnitte, ohne Dienst nur `straight`. Alte Geraden und importierte Abschnitte bleiben, wie sie sind, bis ein Nachbarpunkt bewegt oder gelöscht wird — dann wird der Abschnitt mit Dienst geroutet (`RouteModel.move()`/`remove()`). `straight` und `imported` bleiben gültige Werte in `waypoints`; beim Laden wird nichts umgerechnet.
- **Importierte Routen** (`waypoints` null) bekommen beim Öffnen Stützpunkte aus `RouteWaypointDeriver` (Douglas-Peucker in Metern mit Vorrangschlange, 30 m, gibt Indizes zurück). **Abgeleitet werden höchstens 150** (`DERIVED_WAYPOINTS`), nicht die 250, die eine Route haben darf: An der Grenze nimmt der Editor keinen Punkt mehr an, und eine importierte Route soll sich verlängern lassen. Gespeichert werden sie erst mit dem Formular; `source` ändert das Bearbeiten nicht.
- **Abschnitte rechnen:** `POST /aktivitaeten/routen/abschnitt` (`PlannedRouteSegmentController`), JSON `{"profile": "trekking", "preference": "flat", "segments": [{"from": [lat, lon], "to": [lat, lon]}]}`, CSRF `planned_route_segment` in der Kopfzeile `X-CSRF-Token`. `preference` darf fehlen (dann `balanced`, damit ein älterer offener Editor weiterrechnet); ein unbekannter Wert oder falscher Typ ist 400. Höchstens `RoutingPreference::maxSegments()` Abschnitte je Aufruf — 8, bei „Viele Höhenmeter“ **einer** — und 50 km Luftlinie je Abschnitt (`SegmentRequestParser`). Der Begrenzer `route_segment` zählt, was der erste Durchgang am Dienst höchstens rechnet: Abschnitte mal `RoutingPreference::alternatives()`, bei „Viele Höhenmeter“ also vier Marken je Abschnitt — auch wenn der Client Alternativen auslässt (siehe „Viele Höhenmeter“ unten). Den zweiten Versuch mit Treppen für `mtb` (siehe „Streckenführung“ unten) zählt er nicht — höchstens eine weitere Rechnung je Abschnitt. Antworten: 200 `{segments: [{polyline, elevations}|null|{failed: true}|{failed: true, timeout: true}]}` (`null` = kein Weg für diesen Abschnitt, `{failed: true}` = der Dienst ist nur für diesen Abschnitt ausgefallen, `RoutedSegment::unanswered()`, mit `timeout: true` = der Dienst hat die Rechnung nach seiner eigenen Frist abgebrochen, `RoutedSegment::timedOut()`), 400, 403, 429 mit `Retry-After` (Kontingent leer **oder** für das Konto wird schon gerechnet), 503 ohne Dienst oder wenn er für keinen Abschnitt antwortet. Keine Antwort und keine Ausnahme nennt eine Koordinate. **Je Konto rechnet nur ein Aufruf zugleich:** Sperre `route-segment-<Konto>` (`LockFactory`), höchstens eine Sekunde warten, sonst 429 mit `Retry-After: 1`; das Kontingent wird erst mit der Sperre gezählt. Ohne sie brächten zwei Editor-Fenster oder ein Neuladen während einer laufenden Rechnung mehr Verbindungen an den Dienst, als er Threads hat. Vor dem Warten und Rechnen gibt der Controller die Sitzung frei, sonst blockiert eine lange Rechnung jede andere Anfrage des Kontos. **Danach öffnet er sie selbst wieder und vergleicht die Nummer:** Symfony schreibt am Ende jeder Anfrage die Anmeldung in die Sitzung zurück; hat sich das Konto inzwischen abgemeldet, vergäbe PHP eine neue Sitzung, und die Anmeldung landete darin. Bei anderer Nummer deshalb Token verwerfen und 403. Wer das Muster (`save()` mitten in der Anfrage) woanders übernimmt, braucht dieselbe Prüfung; `HiddenPhotoController` hat sie noch nicht.
- **Gerechnet wird von BRouter**, siehe „Routing über BRouter“ unten. Ohne `ROUTING_URL` (Standard, auch im Test) antwortet der Endpunkt 503, der Editor legt neue Abschnitte als `straight` an und blendet Profilwahl und Streckenführung aus.
- **Ortssuche mit Vorschlägen beim Tippen:** Das Feld „Ort“ (`search` im `PlannedRouteType`, wird nie gelesen) sucht auf Enter und Knopf weiter über Nominatim (`geocoding_controller.js`). Zusätzlich klappt ab drei Zeichen eine Liste auf (`place_suggest_controller.js`, ARIA-Combobox; Logik ohne DOM in `assets/lib/place_suggest.js`: 250 ms entprellen, laufende Anfrage abbrechen, veraltete Antwort verwerfen, nach 429 warten, nach drei Ausfällen in Folge eine Minute ruhen, dann ein Versuch). **Die Vorschläge kommen von Photon, nicht von Nominatim** — Nominatim verbietet Autovervollständigen. Der Browser fragt nur `POST /aktivitaeten/routen/orte` (`PlannedRoutePlaceController`, JSON `{"q", "lat"?, "lon"?}`, CSRF `planned_route_places` in `X-CSRF-Token`; **POST, damit der Suchbegriff in keinem Zugriffslog steht**); Photon fragt der Server (`Criticalmass/PlaceSuggest/PhotonPlaceSuggester`, derselbe HTTP-Client ohne Logger wie das Routing, Frist 3 s, keine Umleitungen, geloggt werden nur Fehlerklasse und Dauer). `q` hat 3–100 Zeichen; die Kartenmitte geht nur auf zwei Nachkommastellen gerundet hinaus (`PlaceQuery`). Antwort: 200 `{places: [{label, detail, lat, lon, bounds?}]}` mit höchstens fünf Einträgen (`bounds` = `[Süd, Nord, West, Ost]` wie Nominatims `boundingbox`; es fehlt bei Flächen über die Datumsgrenze, die Photon als −180 bis 180 meldet, also bei allem über 180 Längengraden Breite), 400, 403, 429 mit `Retry-After` (Begrenzer `place_suggest`, 60 je Minute und Konto), 503 ohne Dienst oder bei Ausfall — auf alles außer 200 bleibt die Liste zu, ohne Meldung. **Während Photon gefragt wird, ist die Sitzung frei** (wie beim Abschnitts-Endpunkt, mit derselben Prüfung der Sitzungsnummer danach, sonst 403): Der Browser bricht beim Weitertippen ab, PHP rechnet aber zu Ende, und mit gesperrter Sitzung warteten die Anfragen des Kontos hintereinander. Gleiche Treffer (derselbe OSM-Gegenstand oder gleiche zwei Zeilen) fallen zusammen, deshalb werden zehn erfragt. Pool `cache.place_suggest` merkt sich Antworten zehn Minuten unter einem HMAC-Schlüssel. **Die Treffer stehen verschlüsselt im Eintrag** (AES-256-GCM, Schlüssel aus Suchtext, gerundeter Mitte und `kernel.secret`, nirgends gespeichert): Sie verraten, wonach gesucht wurde, und eine abgelaufene Datei bleibt liegen, bis jemand räumt. Geräumt wird nach jeder neuen Anfrage (`prune()`), nach der letzten Suche also erst mit der nächsten oder mit `cache:pool:prune`; lesbar ist bis dahin nichts. Scheitert das Verschlüsseln, wird nichts gemerkt. **`PLACE_SUGGEST_URL`** ist die ganze Adresse (`https://photon.komoot.io/api/`); **leer ist der Standard, auch im Test** — dann fehlen Controller, Liste und Token im Template, und das Feld verhält sich wie zuvor. Eine Auswahl löst dasselbe `geocoding-result` aus wie die Suche; Enter auf einem **mit den Pfeiltasten** markierten Eintrag hält die Suche per `stopImmediatePropagation()` auf (ein Eintrag unter der Maus ist nur hervorgehoben, und Weitertippen hebt die Markierung auf — Enter sucht dann den getippten Text), **deshalb muss `keydown->place-suggest#key` im `data-action` vor `keydown.enter->geocoding#search` stehen**. Die Kartenmitte holt sich der Controller über das Ereignis `place-suggest-context` am `document` (der Editor trägt `lat`/`lon` in `event.detail` ein) — keine direkte Kopplung, der Controller ist auch woanders einsetzbar. Die Logik in `place_suggest.js` prüft `tests/js/place_suggest.test.mjs` (siehe „JS-Tests“ unten). **Jeder Treffer steht als vorläufiger Punkt auf der Karte** (weißer Kreis mit Plus, `title`/`aria-label` „Als Routenpunkt übernehmen“), für den gewählten Vorschlag wie für die Suche auf Enter und Knopf: Ein Klick oder Enter darauf hängt genau den Ort des Treffers an die Route (`model.append`), nicht die Stelle unter dem Zeiger. Er gehört weder zum Modell noch zum Entwurf noch zu „Rückgängig“ und verschwindet mit der nächsten Änderung, die durch `change()` läuft (auch Profil, Streckenführung, „Rückgängig“); die nächste Suche versetzt ihn, eine von selbst ankommende Rechnung lässt ihn stehen. Das Ereignis liest `assets/lib/route_search_hit.js` (`searchHit()`, ohne Leaflet, getestet): kein Treffer ohne endliche Koordinaten, außerhalb der Erde oder auf 0/0. Der Marker gibt `click` nicht an die Karte weiter (`bubblingMouseEvents: false`), `preclick` erreicht sie aber — er setzt `closingPopup` deshalb selbst zurück. Nach dem Übernehmen sind Klicks 400 ms gesperrt (`clicksPausedUntil`), sonst öffnete der zweite Klick eines Doppelklicks das Popup des neuen Stützpunkts; aus demselben Grund öffnet ein Stützpunkt sein Popup nur außerhalb dieser Sperre. Der Knopf „Route einpassen“ führt bei leerer Route nicht zum Suchtreffer, sondern zum Ausgangsausschnitt. Die Karte wird auf jeden Treffer **eingepasst** (`hitFrame()` in derselben Datei: die Grenzen bis Zoom 16, ohne Grenzen der Ort selbst mit mindestens Zoom 15), immer mit `padding()` — nur zentriert läge der Punkt auf schmalen Schirmen unter dem Bedienfeld.
- **Frontend:** `route_editor_controller.js` zeichnet und bedient nur. Was die Route ist, steht in `assets/lib/route_model.js` (ohne DOM und Leaflet, unveränderliche Abschnitte, Rückgängig über 50 Schritte; „Umkehren“ dreht die vorhandene Geometrie und routet nicht neu), das Nachholen offener Abschnitte in `assets/lib/route_segment_queue.js` (siehe „Rückmeldung beim Routing“). Beide prüft `npm test` (siehe „JS-Tests“ unten). Längen jenseits von ±180 (Klick auf eine Kopie der Welt) faltet das Modell zurück; die Punktgrenze gilt auch für gerechnete Abschnitte (eine zu große Antwort verfällt, der Abschnitt bleibt gestrichelt). **Rechtsklick auf einen Stützpunkt löscht ihn sofort, nur mit der Maus:** Die Zeigerart merkt ein eigener `pointerdown`-Listener an der Karte (Fangphase); bei Touch und Stift tut `contextmenu` nichts, weil langes Drücken der Anfang des Ziehens ist — dort bleibt das Popup „Löschen“ (am echten Telefon ungeprüft). Das Löschen läuft durch `change()` wie das Popup, „Rückgängig“ holt den Punkt zurück.
- **JS-Tests:** `tests/js/*.test.mjs`, Aufruf `npm test` (`node --test`, Node 22.7 oder neuer, geprüft mit 24; mit dem Node 12 im PATH scheitert es an der Syntax). Die Tests laden nur Module aus `assets/lib/`, die außer `polyline-encoded` nichts brauchen: kein Leaflet, kein Chart.js, kein Dokument. Logik, die geprüft werden soll, gehört deshalb in ein solches Modul, nicht in den Stimulus-Controller. Importe sind relativ (`../../assets/lib/<datei>.js`), und **jeder Import zwischen diesen Modulen nennt die Datei mit `.js`** — Node rät keine Endung, webpack schon. `route_style.js` importiert Leaflet und ist deshalb nie Ziel eines Tests (was daran zu prüfen ist, steht in `route_look.js`). `package.json` hat bewusst kein `"type": "module"` (`webpack.config.js` ist CommonJS); die Warnung dazu schaltet das Skript ab. **In der CI** (Job `js-tests` in `ci.yml`) läuft kein `npm ci`, weil Font Awesome Pro aus einer Registry mit Zugangsdaten kommt: Der Job installiert nur `polyline-encoded` in der Version aus `package-lock.json`, vergleicht die Prüfsumme und verlinkt das Verzeichnis als `node_modules`. Ein Test, der ein anderes Paket braucht, läuft lokal dank des vollen `node_modules` und fällt erst dort auf.
- **Rückmeldung beim Routing:** Die Warteschlange kennt vier Phasen (`SegmentQueue.status()`, `onChange` meldet Wechsel): `idle`, `working`, `failed`, `expired`. Jeder Aufruf hat im Browser eine Frist von 15 s (`REQUEST_TIMEOUT_MILLISECONDS`, knapp über `BRouterClient::DEADLINE_SECONDS`; **wer die eine ändert, ändert die andere**), danach wird er abgebrochen. Netzfehler, 503 und 5xx: höchstens zwei weitere Versuche nach 1,5 s und 4 s, dann `failed`; nach abgelaufener Frist und bei 400 sofort. In `failed` fragt die Seite nicht von selbst weiter — jede Änderung an der Route und „Erneut versuchen“ lösen genau einen Versuch aus, bis wieder einer gelingt. 429 wartet bis `Retry-After` (höchstens 120 s) und gilt als `working`. 401/403 und eine Umleitung auf die Anmeldeseite sind `expired`: Es wird nicht mehr gefragt, „Neu laden“ lädt die Seite, der Entwurf im `sessionStorage` bleibt. Abschnitte, die dann noch fehlen, sind **offen** (dunkel gestrichelt, stehend), nicht ausgefallen — der Dienst hat nicht versagt. **„Kein Weg“ (200 mit `null`) ist kein Fehler**, sondern ein Zustand des Abschnitts, gemerkt je Strecke, Profil und Streckenführung (nicht je Abschnittsnummer) bis zum nächsten `retry()`; dasselbe zeigt ein Abschnitt über 50 km und einer, dessen Antwort die Punktgrenze sprengt. Fällt der Dienst nur für einen Teil eines Aufrufs aus, liefert der Server dafür `{failed: true}` (im Browser `UNANSWERED`): Die übrigen Abschnitte sind gerechnet, für die ausgefallenen gilt dasselbe wie für einen gescheiterten Aufruf (zwei Versuche mit Abstand, dann `failed` mit „Erneut versuchen“). **Abgelaufene Rechenzeit des Dienstes** (`{failed: true, timeout: true}`, im Browser `OUT_OF_TIME`) **wird geparkt, nicht wiederholt:** gemerkt wie „kein Weg“ je Strecke, Profil und Streckenführung (`SegmentQueue.outOfTime`), gezeigt aber als Ausfall (gestrichelt, „Routing antwortet nicht“ + „Erneut versuchen“; `status()` meldet dafür `failed`, auch wenn `queue.phase` selbst `idle` ist). Weder die Wiederholungen noch eine Änderung an anderer Stelle der Route fragen den Abschnitt erneut, die übrigen werden weitergerechnet; erst `retry()` (der Knopf oder das Speichern) fragt ihn genau einmal. Sonst liefe eine aussichtslose Rechnung dreimal je 10 s. `timedOut` heißt in der Warteschlange dagegen: die Frist des **Browsers** ist abgelaufen. Den Aufruf selbst baut `assets/lib/route_segment_request.js`; **das Abbruchsignal der Warteschlange muss bis zu `fetch` reichen**, sonst läuft eine Anfrage nach Frist oder `stop()` weiter, und die nächste bekommt wegen der Kontosperre 429. Anzeige (`assets/lib/route_routing_notice.js`, Targets `busy`, `busyText`, `status`, `statusText`, `retry`, `reload`): Laufzeichen mit „Route wird berechnet“ (`role="status"`, in der obersten Zeile vor „Speichern“ — neben den Zahlen brächte es die Werkzeugzeile zum Umbrechen), sonst „Routing antwortet nicht“ + „Erneut versuchen“, „Sitzung abgelaufen“ + „Neu laden“ oder „Kein Weg gefunden“ ohne Knopf. Auf der Karte (`assets/lib/route_look.js`, `segmentLook()`): **jeder Zustand mit hellem Rand**, sonst geht die Linie in der Heatmap unter. Rechnend und offen dunkel gestrichelt (`DASH` `8 8`, stumpfes Linienende — ein rundes schlösse die Lücken), rechnend dazu laufend (`route-editor__line--working`, steht bei `prefers-reduced-motion`; die Animation in `_route_editor.scss` läuft über genau eine Periode des Musters); Ausfall gestrichelt, ohne Weg durchgezogen, beide in `ROUTE_WARNING` `#0c8599`. Das Cyan liegt außerhalb der Farben der Heatmap (Blau über Rot bis Gelb, dazu das Grün des Startpunkts); in der Helligkeit unterscheidet es sich von deren Rot und Blau aber kaum, deshalb trägt der Rand. Die Meldung im Bedienfeld bleibt rot. **Speichern** wartet bis zu 20 s auf laufende Rechnungen und versucht Offenes einmal neu; bleibt etwas offen, speichert es nicht, der Knopf heißt dann „Trotzdem speichern“, und erst der zweite Druck speichert (offene Abschnitte als Gerade bzw. alter Verlauf mit `pending: true`). Jede Änderung an der Route setzt das zurück, ebenso wenn die Warteschlange danach doch noch alles rechnet (`saveButton()`). **Während des Wartens bleibt die Route bearbeitbar; wer in der Zeit etwas ändert, schickt nichts ab** (`saveOutcome()` in `route_routing_notice.js`: nach dem Warten `send`, `hold` oder `stay`). Sonst ginge ein geleerter oder halb bearbeiteter Stand von selbst hinaus, sobald die Warteschlange fertig ist; der Knopf ist danach wieder frei, und der nächste Druck speichert.
- **Knopf „Route einpassen“** (unten rechts direkt über den Zoom-Knöpfen, `iconControl()`, Klasse `map-fit`): passt die Karte neben dem Bedienfeld auf die Route ein (höchstens Zoom 16). **Ohne Route führt er zum Ausgangsausschnitt** (höchstens Zoom 13): dem Kern der Heatmap, sobald deren erste Linien da sind (`onFirstLines` merkt die Grenzen immer, eingepasst wird von selbst nur, solange niemand die Karte angefasst hat), sonst der Gegend der zuletzt geänderten eigenen Route. Deren Grenzen gibt der Server **nur für die neue Route** als `fallbackBounds` mit (`PlannedRouteRepository::findLatestWithCourse()`, `RouteGeometry::bounds()`: auf drei Nachkommastellen nach außen gerundet, rund 100 m — im HTML der privaten Seite steht kein genauer Punkt, und sie gehen in kein Log). Gibt es keins von beiden, ist der Knopf grau (`map-fit--off`, `aria-disabled`) und tut nichts. Eine leere Route ohne nutzbare Heatmap (keine Aktivitäten oder Schalter aus) öffnet gleich auf diesen Grenzen statt auf Zoom 6; mit eingeschalteter Heatmap bleibt es beim Einpassen auf deren Kern. Der Knopf muss vor dem ersten `render()` und vor Heatmap und Standort angelegt werden: `updateToolbar()` schaltet ihn, und in Leaflets unteren Ecken steht der zuletzt angelegte Knopf oben.
- **Wächst das Bedienfeld nach dem Einpassen** (Meldungszeile, Höhenprofil), verdeckt es auf schmalen Schirmen die Route. Ein `ResizeObserver` am Feld passt dann noch einmal ein (`onPanelResize()`, Regel in `assets/lib/route_panel.js`, getestet): nur wenn die Route vorher ganz im freien Teil lag und jetzt nicht mehr, nie näher heran als bisher, nicht während des Ziehens. Wer selbst herangezoomt hat, behält seinen Ausschnitt. Die Liste der Ortsvorschläge zählt nicht zur Höhe des Feldes. Nur in einem auf 536 × 579 verengten Editor am Rechner geprüft, an keinem Telefon. Nicht gelöst: Auf sehr niedrigen Schirmen reicht das Feld mit Meldung und Profil bis über den Standortknopf.
- **Standortknopf** (`assets/lib/map_locate_control.js`, über dem Heatmap-Schalter unten rechts): `map.locate` ohne `setView`, eingepasst wird selbst neben dem Bedienfeld (höchstens Zoom 14). Punkt und Kreis sind `interactive: false`, ein Klick darauf setzt also einen Routenpunkt an der Stelle; der Knopf selbst nicht. Die Frist des Browsers (10 s) läuft erst nach erteilter Erlaubnis, deshalb endet der Beschäftigt-Zustand spätestens nach 20 s von selbst. Die Position wird weder gespeichert noch gesendet noch geloggt. `Permissions-Policy: geolocation=(self)` setzt der `SecurityHeadersEventSubscriber` für jede Antwort.
- **Kodiert wird mit `polyline-encoded`, aber erst nach dem Runden auf fünf Stellen.** Die Bibliothek rundet beim Kodieren die Abstände von Punkt zu Punkt statt der Punkte; bei ungerundeten Koordinaten läuft der Verlauf weg (nachgemessen 160 m nach 20.000 Punkten). Beim Lesen einer abgebrochenen Zeichenkette liefert sie eine halbe Koordinate, die `route_model.js` verwirft.
- **Entwurf** (`assets/lib/route_draft.js`): der ungespeicherte Stand im `sessionStorage` (endet mit dem Tab). Der Schlüssel kommt vom Server (`PlannedRouteController::draftKey()`): `<Konto>-neu` oder `<Konto>-<Route>-<updatedAt>`; Entwürfe anderer Konten räumt der Editor beim Öffnen weg. **Beim Abschicken bleibt der Entwurf stehen.** Erst nach dem Speichern merkt sich der Controller den Schlüssel in der Sitzung (`planned_route_saved_draft_<id>`), die Routenansicht gibt ihn einmal als `savedDraft` aus, und `planned_route_map_controller.js` löscht ihn. So übersteht die gezeichnete Route Fehlerseite, Wartungsseite und abgelaufene Anmeldung. **Wann geschrieben und wann verworfen wird, entscheidet der `DraftKeeper`** (dieselbe Datei, ohne Dokument, getestet): 400 ms nach jeder Änderung, und sofort bei `beforeunload`, `pagehide` und wenn die Seite verdeckt wird (`visibilitychange`) — ein Neuladen gleich nach einer Änderung verliert sie nicht. **Verworfen wird nur über den Zurück-Pfeil des Editors** (`data-action="click->…#discard"`, weiter ein gewöhnlicher Link, die Rückfrage stellt der Browser): gelöscht wird bei `pagehide`, wenn nach dem Klick genau ein `beforeunload` kam. Ob die Rückfrage abgelehnt wurde, meldet kein Ereignis; deshalb hebt jede Bedienung der Seite (`pointerdown`, `keydown` am `document`, Fangphase), jede weitere Änderung und ein zweites `beforeunload` das Verwerfen auf. Ein Klick mit Zusatztaste (neuer Tab) und einer während des Speicherns (`submitting`, dann fragt der Browser nicht) verwerfen nichts. **Ohne Rückfrage wird nie verworfen:** Der Editor meldet dem `DraftKeeper` bei `beforeunload`, ob der Browser wirklich fragt (`asking(prompts)`, nur mit ungespeichertem Stand). Kommt das Formular abgelehnt zurück (Drossel, Formularfehler), gleichen die Felder dem Entwurf, und `restoreDraft()` sähe keinen Unterschied — deshalb sagt das Template dem Editor über `data-…-unsaved-value` (`form.vars.submitted`), dass der Stand nicht gespeichert ist; die Rückfrage kommt dann auch dort. Browser-Zurück, anderer Link, Neuladen und Tab schließen behalten den Entwurf. Ein Browser ohne `beforeunload` (iPhone, am Gerät ungeprüft) verwirft deshalb nie — dort kommt der Entwurf nach dem Zurück-Pfeil weiter zurück. Ein Abschnitt, der von selbst gerechnet ankommt, wird über `record()` geschrieben und hebt kein Verwerfen auf — **aber nur, wenn der Stand schon ungespeichert ist** (`DraftKeeper.touched`: nach einer Änderung, einem übernommenen Entwurf oder einem abgelehnten Formular). Eine nur geöffnete Route, deren offene Abschnitte nachgerechnet wurden, hinterlässt keinen Entwurf; sonst gälte sie nach dem Neuladen als ungespeichert, und der Browser fragte beim Verlassen nach. Kommt die Seite nach dem Speichern aus dem Verlaufsspeicher zurück (`pageshow` mit `persisted`), lädt sie neu, statt den Entwurf wieder zu schreiben — nur als Unit-Test der Regel geprüft.
- **Die Drossel beim Speichern ist ein Formularfehler** (429 mit `Retry-After`, Formular mit dem abgeschickten Stand), keine Ausnahme: `AbstractController::secondsUntilAccepted()` statt `throttle()`.
- **Heatmap unter der Route** (Editor und Ansicht): `assets/lib/activity_heat_underlay.js` legt den `HeatLineLayer` (`counting`) in eine eigene Pane `activityHeat` (z-index 250, zwischen Kacheln und Linien) und lädt die Jahre von `/aktivitaeten/heatmap/{jahr}` nacheinander, das jüngste zuerst, erst nach dem Aufbau der Karte. **Die Deckkraft sinkt mit dem Zoom** (`assets/lib/heat_opacity.js`, gesetzt bei `zoomend`): bis Zoom 13 0,55, danach je Stufe 0,08 weniger, nicht unter 0,25 (ab Zoom 17) — von nahem soll die Karte darunter lesbar bleiben. **Gezeichnet wird nur zweimal** (`assets/lib/heat_load.js`, `HeatLoad`): mit den ersten Linien (dem jüngsten Jahr mit Linien, danach `onFirstLines`) und einmal am Ende, auch nach einem Ladefehler mit dem, was bis dahin da ist — jede Zeichnung zeichnet den ganzen Bestand neu. Der Knopf auf der Karte schaltet sie ab (im Editor unten rechts, weil das Bedienfeld auf dem Telefon die obere Kante belegt); gemerkt in `localStorage` unter `criticalmass.route.heatmap`, abgeschaltet wird gar nichts geholt. **Abschalten bricht ein laufendes Laden ab:** Jeder Lauf hat seinen eigenen `AbortController` und sammelt seine Linien für sich, eine späte Antwort des alten Laufs wird verworfen; Einschalten beginnt von vorn, außer es war schon alles geladen. Was der Layer bis dahin gezeichnet hat (nach einem Abbruch meist nur das erste Jahr), behält er, bis der neue Lauf es ersetzt. Ladefehler bleiben still. Beides ohne Leaflet und getestet (`tests/js/heat_opacity.test.mjs`, `heat_load.test.mjs`); die Heatmap-Seiten selbst (`user_heatmap_controller.js`) zeichnen weiter Jahr für Jahr mit voller Deckkraft. Laden und Projizieren teilt sie sich über `assets/lib/activity_heat_source.js` mit `user_heatmap_controller.js`, den Knopf und den Einpass-Rand neben einem schwebenden Feld über `assets/lib/map_helpers.js` (`iconControl()`, `freePadding()`). Die Adressen bildet der Controller (`heatUrls`) aus `ActivityRepository::findYearsNewestFirst()`. Die Route ist dunkel mit hellem Rand, weil die Heatmap alle Farben von Blau bis Gelb belegt; die Farben stehen in `assets/lib/route_look.js` (ohne Leaflet, getestet), `route_style.js` reicht sie an den Karten-Code weiter.

#### Routing über BRouter (Einrasten aufs Wegenetz, Profile, Höhenprofil)

- **`BRouterClient`** (`Criticalmass/PlannedRoute/Routing/`) ist der `SegmentRouterInterface` hinter dem Abschnitts-Endpunkt. Er fragt einen **eigenen** BRouter (https://github.com/abrensch/brouter, geprüft an 1.7.11): `GET <ROUTING_URL>/brouter?lonlats=<Länge>,<Breite>|<Länge>,<Breite>&profile=<Name>&alternativeidx=0&format=geojson`, dahinter je nach Streckenführung `profile:<Variable>=<Wert>` (siehe „Streckenführung“ unten; „Ausgewogen“ fragt Byte für Byte so wie hier). Der Verlauf steht in `features[0].geometry.coordinates` als `[Länge, Breite, Höhe]`; die Höhe fehlt, wo der Dienst keine kennt. Aus den Antworten kommen `elevations`, den Anstieg rechnet weiter der Server beim Speichern (`RouteGeometry::elevationGain()`), nicht BRouters `filtered ascend` — sonst hätten gerechnete und importierte Routen zwei Maße.
- **Fehlerbild des Dienstes:** 400 mit einem Satz als Text heißt meist „kein Weg“ (kein Weg in der Nähe, Insel) → der Abschnitt ist `null`, kein Log. **BRouter meldet aber jede Ausnahme seiner Rechnung mit 400.** Der Client liest deshalb die ersten 200 Bytes der Absage und führt fünf Fälle als Ausfall, je unter einem festen Kennwort (`BRouterClient::OPERATIONAL_REFUSALS`): vom Dienst abgebrochene Rechnung („thread-priority-watchdog“, mehr Verbindungen als Threads → `service-killed`), Speichergrenze (`service-memory`), Kartendatei fehlt, ist unlesbar oder passt nicht zur `lookups.dat` (`service-data`), Rechenzeit `maxRunningTime` überschritten („timeout after“ → `service-timeout`). **Die Rechenzeit ist ein Ausfall des Abschnitts, aber keiner des Dienstes:** Der Abschnitt kommt als `RoutedSegment::timedOut()` zurück und zählt als beantwortet — auch wenn es jedem Abschnitt eines Aufrufs so geht, gibt es keine Ausnahme und kein 503 (das löste im Editor die automatische Wiederholung aus). Geloggt wird das auf `error`, damit es in Prod ankommt; wie oft es dort vorkommt, ist ungemessen. Der Text selbst (er nennt Dateien) kommt in kein Log. „…-position not mapped in existing datafile“ ist dagegen die gewöhnliche Auskunft „kein Weg am Ort“. **Nicht zu unterscheiden:** Ein Klick in eine Gegend ohne Kartendatei (außerhalb Europas) meldet BRouter mit demselben „datafile … not found“ wie eine nach dem Kartentausch fehlende Datei — beides ist hier ein Ausfall (`service-data`), damit ein Dienst mit kaputten Karten nicht aussieht wie eine Gegend ohne Wege. 500, anderer Status, Transportfehler, Frist, kaputtes JSON, kein `LineString`, ein Punkt auf 0/0 oder außerhalb der Erde, mehr als 20.000 Punkte, mehr als 4 MB → ebenfalls Ausfall dieses Abschnitts. Die 4 MB zählen nur, weil der Client `Accept-Encoding: identity` schickt: Sonst bäte Symfonys HTTP-Client um gzip, BRouter packte, und gezählt würden die gepackten Bytes. Fällt **jeder** Abschnitt aus (die abgelaufene Rechenzeit zählt dabei nicht als ausgefallen), wirft der Client `SegmentRoutingException` (503) und loggt `error`; sonst gibt er zurück, was da ist, und loggt `warning` — mit `service-timeout` unter den Fehlern `error`. Prod schreibt erst ab `error` ins Log (`fingers_crossed`).
- **Nie ein Ort im Log oder in einer Meldung.** Die Punkte reisen als GET-Parameter, jede Ausnahme des HTTP-Clients nennt die Adresse. Der Client fängt deshalb jedes `\Throwable`, reicht nichts als `previous` weiter und loggt nur Fehlerklassen, Anzahl und Dauer. Er bekommt außerdem einen **eigenen HTTP-Client ohne Logger** (`app.routing_http_client`, `autoconfigure: false`): Der gemeinsame `http_client` schreibt jede Adresse ins Log, und die Autokonfiguration hängte jedem `LoggerAwareInterface` den Logger an. Beides prüfen Tests.
- **Gleichzeitig, aber höchstens vier.** Die Abschnitte eines Aufrufs gehen in Schüben zu `BRouterClient::PARALLEL` (4) hinaus — erst alle Anfragen eines Schubs, dann lesen. Mehr dürfen es nicht sein: BRouter bricht bei mehr Verbindungen als Threads nach zwei Sekunden die älteste Rechnung ab (kommt als 400 „thread-priority-watchdog“, hier `service-killed`). Der Client begrenzt nur innerhalb eines Aufrufs; dass ein Konto nicht zwei Aufrufe zugleich rechnen lässt, regelt die Sperre im Endpunkt. **Über Konten hinweg begrenzt nichts:** Rechnen mehrere zugleich, braucht der Dienst je Konto vier Threads. Heute hat ein Konto `ROLE_ACTIVITIES`; bevor der Planer für mehr öffnet, Threads erhöhen oder die Sperre global machen. Die Frist gilt für den ganzen Aufruf (`DEADLINE_SECONDS` 12, als `max_duration` je Anfrage nur noch der Rest; `timeout` allein wäre die Leerlaufzeit) und liegt bewusst über dem `maxRunningTime=10` des Dienstes, damit dessen eigene Absage (400) ankommt (für Alternativen reicht das nicht, siehe „Viele Höhenmeter“). **Wer Threads oder `maxRunningTime` am Dienst ändert, ändert die beiden Konstanten mit.**
- **Ein Weg, der nicht am Ort ankommt, ist „kein Weg“.** BRouter zieht jeden Punkt auf den nächsten Weg, den er findet — nicht nur 250 m weit: Ein Punkt 4,5 km draußen in der Elbmündung bekam 200 und eine Route bis zum Deich, einer in der offenen Nordsee eine über 153 km. Liegt Anfang oder Ende der Antwort weiter als `BRouterClient::MAX_SNAP_METERS` (500 m) vom gefragten Punkt, ist der Abschnitt `null` (`reaches()`), ohne Alternativen, ohne zweiten Versuch und ohne Log; der Editor zeigt „Kein Weg gefunden“. Vorher hängte `RouteModel.anchored()` den Stützpunkt als kilometerlange Gerade an. Bis 500 m bleibt es beim Anhängen (Punkt im Park, am Ufer).
- **Was der Endpunkt nicht annähme, geht nicht hinaus:** `SegmentRequest::isRoutable()` (kein 0/0, auf der Erde, 1 m bis 50 km Luftlinie) — solche Abschnitte sind ohne Anfrage `null`.
- **Profile:** `RoutingProfile` (Enum) ist die einzige Liste — Parser, Client, Formular und Ansicht lesen sie. Angeboten werden nur Profile, die BRouter mitliefert (`misc/profiles2`) und die fürs Rad gedacht sind: `trekking` (Tourenrad, Standard), `fastbike` (Rennrad), `fastbike-verylowtraffic`, `gravel`, `mtb`. Ein neuer Name muss auf dem Dienst als `<name>.brf` liegen, sonst antwortet er 500. `planned_route.profile` wird nur gesetzt, wenn mindestens ein Abschnitt `routed` ist; ein Name in der Zeile, den es nicht mehr gibt, wird im Editor zum Standard und in der Ansicht weggelassen.
- **Streckenführung:** `RoutingPreference` (Enum, `Criticalmass/PlannedRoute/Routing/`) ist die einzige Liste und die einzige Stelle, an der steht, was an BRouter geht — nie ein Text aus einer Anfrage. Gespeichert in `planned_route.preference` (`VARCHAR(16)`, nullable, Migration `Version20261228120000`), wie `profile` nur bei mindestens einem `routed`-Abschnitt; `NULL` und unbekannte Werte gelten als `balanced`. Die Ansicht zeigt die Kachel „Streckenführung“ nur bei einem anderen Wert als „Ausgewogen“ und bei „Kürzeste Strecke“ keine Kachel „Profil“.

  | Streckenführung | `trekking` | `fastbike` | `fastbike-verylowtraffic` | `gravel` | `mtb` |
  |---|---|---|---|---|---|
  | `balanced` Ausgewogen | – | – | – | – | – |
  | `shortest` Kürzeste Strecke | Profil `shortest` statt des Radprofils | ebenso | ebenso | ebenso | ebenso |
  | `comfortable` Angenehmste Strecke | `avoid_unsafe=1`, `consider_traffic=1`, `consider_noise=1` | `consider_traffic=1`, `consider_noise=1` | `consider_noise=1` | `prefer_cycle_routes=1`, `consider_traffic_estimate=1`, `avoid_noise=1` | `avoid_unsafe=1`, `cycleroutes_pref=1` |
  | `flat` Wenig Höhenmeter | `uphillcost=200`, `downhillcost=200`, `uphillcutoff=0.5`, `downhillcutoff=0.5` | wie `trekking` | wie `trekking` | nur `consider_elevation=1` | `uphillcost=200`, `downhillcost=200` |
  | `hilly` Viele Höhenmeter | keine Variablen, `alternativeidx` 0–3 | ebenso | ebenso | ebenso | ebenso |

  **Zweiter Versuch für `mtb`:** `mtb.brf` verbietet Treppen (`allow_steps 0`) und findet deshalb an manchen Stellen keinen Weg, wo die anderen Profile rechnen (nachgemessen Blankenese → Wedel: ohne 400 „no track found“, mit `allow_steps=1` ein Weg). Meldet die Basis (`alternativeidx` 0) echtes „kein Weg“, fragt der Client genau einmal neu, mit denselben Variablen und `profile:allow_steps=1` am Ende (`RoutingPreference::fallbackParameters()`). Nur für `mtb`, nicht bei „Kürzeste Strecke“, nie nach einem Ausfall oder abgelaufener Rechenzeit. `trekking` und die `fastbike`-Profile erlauben Treppen schon, `gravel` und `shortest` kennen die Variable nicht. Die zweiten Versuche laufen als eigene Schübe nach allen ersten, mit dem Rest derselben Frist und höchstens `PARALLEL` zugleich. Scheitert der zweite Versuch (Frist, Dienst), ist der Abschnitt **ausgefallen**, nicht „ohne Weg“; ist er der einzige des Aufrufs, heißt das 503. Am echten Dienst braucht er warm rund 0,6 s, in einer lange nicht gerechneten Gegend bis zu 8 s — wie oft er dort an der Frist scheitert, ist ungemessen. Der erste Versuch bleibt ohne `allow_steps`, Routen, die es schon gab, ändern sich nicht. Angezeigt wird nicht, dass eine Route Treppen enthält.

  Jede Variable geht als `profile:<name>=<wert>` hinaus, der Doppelpunkt unkodiert, Wahrheitswerte nur als `1`. **BRouter beantwortet eine Variable, die das Profil nicht kennt, still mit der Standardroute und eine mit falschem Typ mit 500** — bei `gravel` darf `uphillcost` deshalb nie mitgehen. `shortest.brf` liefert BRouter mit, es steht bewusst nicht in `RoutingProfile`. Die ganze Tabelle steht als fester Vergleich in `RoutingPreferenceTest`; nach einem BRouter-Update je Profil × Streckenführung eine Proberoute gegen den echten Dienst rechnen.
- **„Viele Höhenmeter“ ist eine Näherung:** BRouter kann Anstieg nicht bevorzugen. Der Client fragt je Abschnitt `alternativeidx` 0 bis 3 (bis zu vier Anfragen, deshalb ein Abschnitt je Aufruf) — **erst die Basis, dann die Alternativen**: Für `alternativeidx=n` rechnet BRouter alle Wege von 0 bis n hintereinander, und `maxRunningTime` gilt je Weg, nicht je Anfrage. Auf einem langen Bergabschnitt (45 km Luftlinie) antwortete Alternative 3 erst nach 14 s, also nach der Frist, und der Dienst rechnete weiter. Der Client misst deshalb die Basis und fragt Alternative n nur, wenn n × `BRouterClient::ALTERNATIVE_COST` (3) × Basiszeit in den Rest der Frist passt; was nicht passt, geht nicht hinaus und steht als `deadline` in der Warnung „Alternativen nicht gerechnet“. Gemessen am echten Dienst: 10 km Flachland alle vier in 1,4 s; 45 km Alpen mit `mtb` nur die Basis (3,2 s), mit `trekking` Basis und Alternative 1 (9,1 s). Ohne Weg oder ohne Antwort für die Basis wird keine Alternative gefragt. Er nimmt unter den Alternativen 1–3 mit höchstens `BRouterClient::MAX_DETOUR_FACTOR` (1,5) facher Länge der Alternative 0 die mit dem größten Anstieg (`RouteGeometry::elevationGain()`), wenn er über dem der Alternative 0 liegt; bei Gleichstand den kleineren Index, sonst Alternative 0. Alternative 0 ist Pflicht: „kein Weg“ dort ist `null`, ihr Ausfall ein Ausfall des Abschnitts. Ausgefallene Alternativen 1–3 sind nur eine Warnung im Log (Fehlerklassen und Zahl). Mit `mtb` und dem zweiten Versuch (oben) gilt dessen Ergebnis allein: die Basis mit Treppen, **ohne** Auswahl nach Anstieg — Alternativen bekommt so ein Abschnitt nicht, denn sie wären ohne Treppen gerechnet.
- **Streckenführung im Editor:** `RouteModel.setPreference()` arbeitet wie `setProfile()` (ein Schritt im Verlauf, alle `routed`-Abschnitte wieder offen, alter Verlauf bleibt bis zur Antwort). Die Warteschlange schickt `preference` mit, liest die Stapelgröße je Durchlauf (1 bei `hilly`, sonst 8) und merkt sich Antworten je Streckenführung und Profil (bei `shortest` ohne Profil). **Bei „Kürzeste Strecke“ ist das Profil-Select gesperrt** und wird vor dem Absenden wieder frei: Ein gesperrtes Feld reist nicht mit, und `empty_data` überschriebe das gespeicherte Profil sonst mit `trekking`.
- **Profilwechsel im Editor** ist ein Schritt im Verlauf (`RouteModel.setProfile()`): Alle `routed`-Abschnitte werden wieder offen, **behalten aber ihren alten Verlauf**, bis der neue da ist; die Warteschlange liest das Profil vor jedem Aufruf und merkt sich Antworten je Profil. Wer speichert, bevor alles nachgerechnet ist (Dienst weg), speichert den alten Verlauf unter dem neuen Profilnamen — **mit `pending: true` am Stützpunkt**. `RouteModel.toSaved()` schreibt die Marke, `fromSaved()` liest sie, `PlannedRouteEditor` übernimmt sie in `waypoints`; so bleibt der Abschnitt über Entwurf, Neuladen und Speichern hinweg offen und wird beim nächsten Öffnen erneut gefragt. Ohne die Marke galt der alte Verlauf danach als gerechnet.
- **Höhenprofil:** `assets/lib/series_chart.js` ist die Kurve, die vorher in `track_analysis_controller.js` steckte (Chart.js, wird nachgeladen). Die Längsachse beschriftet `assets/lib/axis_ticks.js`: so viele Nachkommastellen, wie die Schrittweite der Marken braucht (höchstens drei, deutsch mit Komma, auf der ganzen Achse gleich viele) — bei ganzen Schritten Zeichen für Zeichen wie zuvor. Das gilt auch für kurze Aufzeichnungen und die öffentliche Track-Seite, die dieselbe Kurve nutzen. Scheitert das Nachladen im Editor, vergisst er das Versprechen (`chartModule`) und versucht es beim nächsten Zeichnen erneut; Schalter und `localStorage` bleiben unberührt, eine Meldung gibt es nicht. Die Ansicht einer Route gibt `RouteGeometry::profileSeries()` an denselben `track-analysis`-Controller wie eine Aufzeichnung; der meldet die Stelle unter dem Zeiger als `track-analysis:hover` (`detail.kilometers`) bzw. `track-analysis:leave`, und `planned_route_map_controller.js` setzt dort einen Punkt auf die Karte. **In der Ansicht zoomt das Mausrad erst, nachdem die Karte mit der Maus angefasst wurde** (Leaflets `mousedown`, also nicht die Kartenknöpfe), und dann bis zum Verlassen der Seite; vorher bewegt es die Seite, weil die Karte mitten darin steht. Zoom-Knöpfe, Tastatur und Touch-Gesten sind unverändert; die Spreizgeste am Trackpad vergrößert vor dem ersten Klick die Seite. Der Editor füllt die Seite und sperrt nichts. Die Einteilung in gleich lange Stücke (höchstens 400, Mittelwert je Stück) steht einmal in `TrackAnalysis\DistanceSeries`, für `TrackAnalyzer` und `RouteGeometry::profileSeries()`; `SensorAnalyzer` teilt nach Zeit und hat seine eigene. Im Editor rechnet `assets/lib/route_profile.js` Anstieg (dieselbe 3-m-Schwelle wie `ElevationGain`) und Kurve aus dem Modell — **als Stichprobe** (jeder n-te Punkt, höchstens 300), nicht als Mittelwert, weil jede Stelle der Kurve ein Ort sein muss, den die Karte zeigen kann. Dieselbe Route sieht im Editor deshalb etwas kantiger aus als in der Ansicht. **Die Kurve lässt sich im Editor ein- und ausblenden:** Icon-Knopf in der Werkzeugleiste (Target `profileToggle`, `aria-pressed`, gesperrt ohne Höhen), gemerkt in `localStorage` unter `criticalmass.route.profile`; ohne gemerkten Wert ist sie ab 576 px an und auf dem Telefon aus (dort 72 statt 96 px hoch). Ausgeblendet wird sie nicht gezeichnet und Chart.js nicht geladen. Anstieg `↑` und Abstieg `↓` (nur im Browser gerechnet, Spiegelbild des Anstiegs mit derselben Schwelle) stehen unabhängig vom Knopf da. Der Punkt auf der Karte entsteht erst mit dem ersten Zeigen am echten Ort (`placeProfileMarker()` in `assets/lib/route_style.js`), nie auf 0/0; die Zeile „Höhe“ der Kurve ist `ELEVATION_ROW` in `series_chart.js`. Die Höhengrenzen (−500 bis 9.000 m) stehen einmal an `RoutePoint`. **Kurze Höhenlücken werden nur bei der Ausgabe gefüllt:** Ein Stützpunkt, den BRouter aufs Wegenetz zieht (bis 500 m, siehe `MAX_SNAP_METERS` oben), steht ohne Höhe neben dem gerechneten Verlauf (`RouteModel.anchored()`), und so wird er auch gespeichert. `RouteGeometry::fillElevationGaps()` (GPX-Schreiber, `profileSeries()`) und `fillHeightGaps()` in `route_profile.js` (Kurve des Editors) füllen eine Folge ohne Höhe nur als Ganzes und nur bis 500 m Weg von bekannter zu bekannter Höhe (`MAX_ELEVATION_GAP_METERS` / `MAX_HEIGHT_GAP_METERS`, **wer die eine ändert, ändert die andere**): dazwischen linear nach Wegstrecke, am Anfang und Ende der Route mit dem Wert des Nachbarn. Längere Lücken (gerade gezeichnete oder importierte Strecken) bleiben leer. **Anstieg und Abstieg rechnen weiter mit den gespeicherten Werten**, nie mit den gefüllten: Die Summe überspringt fehlende Höhen ohnehin, ein eingefügter Zwischenwert kann die 3-m-Schwelle aber früher auslösen (100, 102, Lücke, 104: gespeichert 4 m, gefüllt 3 m) — der gespeicherte Anstieg einer Route änderte sich sonst beim nächsten Speichern ohne Änderung am Verlauf. `planned_route.elevations` und `ride_route.elevations` bleiben, wie sie sind.
- **Betrieb** (eingerichtet auf server2, nicht Teil des Repos): BRouter läuft als Container nur auf `127.0.0.1:17777`, **ohne Anfrage-Log** (`--log-driver none` — in den Anfragen stehen die Koordinaten), mit mindestens vier Threads (je gleichzeitig rechnendem Konto, siehe oben) und `maxRunningTime=10`. In die `.env.local` gehört `ROUTING_URL=http://127.0.0.1:17777` (Adresse ohne Pfad), danach `cache:clear`. Der Port braucht einen Eintrag im nftables-Schutz der lokalen Dienste (`/etc/nftables-lokale-dienste.nft`, nur der Nutzer der App und root) — sonst erreicht ihn jede Website des Servers. Die Kartendaten (`segments4/*.rd5`) veralten: `/opt/brouter/aktualisieren.sh` holt sie wöchentlich und tauscht nur nach bestandener Proberoute; `/opt/brouter/probe.sh [profil]` rechnet eine Proberoute und gehört nach jedem Neustart des Servers und nach jeder Änderung an Profilen ausgeführt. Eigene Profile sind nicht nötig.
- **Im Log:** `Routing-Dienst antwortet nicht.` (`error`) mit `errors` als Liste aus Fehlerklassen und Kennwörtern. `service-data` heißt: Karten prüfen (`/opt/brouter/probe.sh`), `service-killed`: mehr Verbindungen als Threads, `service-memory`: Speicher des Containers. `Routing-Dienst: Abschnitte nicht gerechnet.` auf `error` mit `service-timeout`: Eine Rechnung hat länger gedauert als `maxRunningTime`; der Dienst läuft, der Abschnitt ist im Editor geparkt.
- **Tests:** `BRouterClientTest` stellt den Dienst mit `MockHttpClient` nach (auch: keine Koordinate in Meldung und Log). `MockHttpClient` packt nicht und liest jede Antwort ganz — dass nur der Anfang einer Absage geholt wird und die Größengrenze bei ungepackten Antworten greift, zeigt nur ein echter HTTP-Lauf. Funktionstests setzen einen eigenen Router per `static::getContainer()->set(SegmentRouterInterface::class, …)`. Gegen einen echten BRouter läuft kein Test.

### Datenexport (`/profile/export`)

`UserDataExporter` packt alles zu einem Konto in ein ZIP; der Kommentar der Klasse nennt, was enthalten ist und was
bewusst fehlt (private Aktivitäten, Bearbeiter von Städten und Touren, Zugangsgeheimnisse). Kommt eine Entity mit
Nutzerbezug dazu, gehört sie auch dort hinein, in die Dateiliste von `Profile/export.html.twig` und in
`UserDataExporterTest`.

### Konto löschen (`/profile/delete`, #1711)

- `AccountDeleter` löscht Persönliches und lässt öffentliche Beiträge ohne Konto stehen; Dateien löscht der
  `AccountFileRemover` **erst nach dem Commit**. **Jede neue Tabelle mit Verweis auf `app_user` gehört in
  `AccountDeleter::ANONYMIZED` oder `::DELETED`** (`AccountDeleterTest` vergleicht mit der Datenbank), personenbezogene
  Spalten ohne Verweis in `clearPersonalFields()`, Dateien in den `AccountFileRemover`.
- Von sichtbaren Tracks bleiben Polylines, Länge und Zeiten; die GPX-Datei fällt weg, weil sie auch die abgeschnittenen
  Enden enthält. Ausgeblendetes und Gelöschtes wird sofort geleert.
- **`track.user`, `photo.user`, `post.user` usw. können null sein** — in Templates `|default('Anonym')`, im Code `?->`.
  `ContributionsWithoutAccountTest` ruft die Seiten beider Ansichten so auf.
- `photo.blurred_without_owner` hält fest, dass das Konto seine Bilder vor Gästen verschwimmen ließ; immer
  `Photo::isBlurredForGuests()` fragen, nie `user.blurGalleries`.

### Entfernte Tracks und Fotos nach vier Wochen löschen (#1713)

- `criticalmass:removed-content:purge [--dry-run]` (täglicher Cron) löscht Dateien, Fassungen, Verlauf, Ort und EXIF
  von allem, dessen `removed_at` älter als 28 Tage ist, und setzt `purged_at`. Die Zeile bleibt.
- **`removed_at` entsteht nur** durch `setDeleted(true)`; `setDeleted(false)` leert es. Nur Ausgeblendetes
  (`setEnabled(false)`) behält seine Dateien ohne Frist (so entschieden am 30.12.2026). Wer Inhalte per SQL löscht,
  setzt `removed_at` mit.
- Dateien, deren Namen eine andere, nicht gelöschte Zeile trägt, bleiben liegen.

### Sitzung während langer Arbeit freigeben

Nur über `Security/Session/SessionPause::during()`: Es öffnet die Sitzung danach wieder und bricht mit 403 ab, wenn sie
inzwischen beendet wurde. Ein bloßes `$session->save()` meldete das Konto mit der Antwort in einer neuen Sitzung wieder an.

### Sitzungscookie nur bei Bedarf

Ein `createView()` auf ein Formular mit CSRF-Schutz startet eine Sitzung, auch wenn das Template das Formular gar
nicht ausgibt. Öffentliche Seiten erzeugen solche Formulare deshalb nur für Angemeldete (`RideController`,
`RideTabsController`), sonst bekommt jeder Gast und jeder Bot ein Cookie samt Sitzungsdatei.
`RideControllerTest::testGuestsGetNoSessionCookieOnTheRidePage()` prüft das für die Tourseite.

### Zählerstände der Drosseln

Der Pool `cache.rate_limiter` (`config/services.yaml`) liegt in `var/rate_limiter/<env>`, nicht unter `var/cache`:
`cache:clear` und der Verzeichnistausch beim Deploy lassen ihn stehen. Abgelaufene Einträge entfernt nur
`cache:pool:prune`. Der Befehl **muss** täglich per crontab laufen: Die Dateien enthalten den Schlüssel der Drossel,
oft eine IP-Adresse, und die Datenschutzerklärung nennt dafür höchstens sieben Tage. Zurückgesetzt wird mit `cache:pool:clear cache.rate_limiter`.
Im Test liegt er weiter unter `var/cache/test`.

### Suchmaschinen

`public/robots.txt` sperrt `/api/`, `/profile/` und `/login_check`. Seiten zu einzelnen Nutzern (`/forum/user/…`,
`/beitraege/…`) tragen `X-Robots-Tag: noindex` und stehen deshalb **nicht** in der `robots.txt` — gesperrte Seiten
liest kein Crawler, also auch nicht das `noindex`.

**Sitemap:** `/sitemap.xml` (Index) und `/sitemap.<abschnitt>.xml` mit den Abschnitten `pages` (Übersichtsseiten),
`city` und `ride`; `robots.txt` nennt sie. Die Routen stehen am `SitemapController` und tragen die Namen des
PrestaSitemapBundle, weil dessen Generator die Abschnittsadressen darüber erzeugt — die Routendatei des Bundles
**nicht** wieder einbinden: Ohne Priorität fängt `/{citySlug}` beide Adressen ab. Einträge kommen allein aus dem
`SitemapEventSubscriber`, als schlanke Zeilen (`findSitemapRows()` in `CityRepository`/`RideRepository`), nicht über
Entitäten und den ObjectRouter; `SitemapUrlEquivalenceTest` hält fest, dass beide Wege dieselben Adressen ergeben.
Aufgenommen sind sichtbare, nicht gesperrte Städte und deren aktive Touren mit Datum; Touren, deren Slug die
Tourseite als Datum liest (`JJJJ-MM`, `JJJJ-MM-TT`) oder der auf `-` endet, fehlen. Der Index nennt je Abschnitt das
jüngste `lastmod` seiner Einträge, nicht den Zeitpunkt des Aufbaus. `SitemapCache` hält die fertigen
Dateien im Pool `cache.sitemap` (Dauer `presta_sitemap.timetolive`, leeren mit `cache:pool:clear cache.sitemap`);
das Bundle selbst merkt sich nichts. Alle Adressen tragen die feste Basis `SITEMAP_BASE_URL` (Vorgabe
`https://criticalmass.in`, lokal und im Test leer = Host der Anfrage). `presta:sitemaps:dump` nicht ausführen: Der
Befehl schriebe Dateien nach `public/`, die dann statt der Route ausgeliefert würden.

### Sichtbarkeit von Fotos und der Liip-Cache

nginx liefert `public/media/cache/<filter>/<name>` direkt aus, ohne die App zu fragen. Deshalb gilt:

- **Nur öffentliche Fotos** (`Photo::isPubliclyVisible()`: aktiv, nicht gelöscht, Tour ohne
  `restrictedPhotoAccess`, Stadt nicht abgeschaltet) haben Fassungen unter `public/media/cache`; nur sie rendert der Liip-Loader.
- **Verschwimmt ein Foto vor Gästen, ist nur `gallery_photo_blurred` öffentlich.** Welche Fassung öffentlich liegen darf,
  entscheidet allein `Photo::isRenditionPublic($filter)` (als SQL: `PublicPhotoImages`); Cache, Listener, Resolver, Liip und
  der Befehl fragen dort. `photo_image_url()` liefert Gästen die verschwommene Fassung und Angemeldeten die private Route,
  Templates treffen keine eigene Auswahl. Bei HTML, das für alle gemeinsam im Cache liegt (Timeline), drittes Argument
  `true`. Ohne Original entsteht die verschwommene Fassung aus der größten vorhandenen (`PhotoRenditionFallbackLoader`).
- Fotos in Templates immer über **`photo_image_url(photo, filter)`** einbinden, nie über
  `vich_uploader_asset(photo)|imagine_filter(...)`. Für nicht öffentliche Fotos zeigt die Adresse auf
  `/photo/{id}/image/{filter}` (prüft `PhotoViewAccess`, rendert nach `var/photos-hidden/media/cache`).
- `PhotoVisibilityListener` verschiebt bei jedem Flush, der ein Foto ausblendet, alle Fassungen nach
  `var/photos-hidden` und beim Einblenden zurück. **Nie löschen** — für ~1.000 Fotos ist die Fassung die
  einzige Kopie. Aufräumen des Bestands: `criticalmass:photos:conceal-renditions [--dry-run]`.
- Endgültig gelöscht werden Dateien nur über `PhotoFilePurger` (Moderation, Ablauf der Frist) und beim Löschen eines
  Kontos (siehe oben) — nie die eines sichtbaren Fotos.
- `enabled`/`deleted` nur über `PhotoVisibilityChanger` ändern: Was die Moderation ausgeblendet hat
  (`hiddenByModeration`), hebt nur die Moderation wieder auf. Blendet sie ein Foto aus, das schon ausgeblendet ist,
  gilt es ab dann ebenfalls als ihre Entscheidung.
- **Sichtbarkeit und Dateinamen eines Fotos nur über `LockedPhotoUpdater::update()` ändern:** Es sperrt die Zeile, lädt das
  Foto neu und speichert; alle Änderungen gehören in den Aufruf (das Neuladen verwirft andere). `PhotoStorage::save()` und
  `PhotoFilePurger::purge()` laufen darüber: Wurde das Foto während des Drehens oder Zensierens gelöscht oder ersetzt, wird
  nichts gespeichert (409). `HiddenPhotoCache` fragt nach dem Verschieben noch einmal die Datenbank.
- Beim Zusammenführen von Touren übernimmt die Zieltour `restrictedPhotoAccess` einer Quelltour, die Fotos hat.
- Rendert Liip eine Fassung, während das Foto gerade ausgeblendet wird, prüft
  `PhotoVisibilityCacheResolver` nach dem Ablegen per DBAL nach und verschiebt sie sofort.
- Fehlende Fassungen berechnet die Resolve-Route nur in engen Grenzen (`RenditionGate`: 4 rechnen, 6 warten,
  6 je Client-Netz, davon 3 rechnend — zusammen höchstens die Hälfte des FPM-Pools), sonst 503. Private Fassungen zählen
  dort für Netz und Konto, dazu je 1.000 am Stück und 120 je Minute (`PrivateRenditionQuota`, nur was wirklich gerechnet
  wird); ist gerade kein Platz, kommt eine andere vorhandene Fassung. Die Vorschaubilder eines Uploads
  berechnet deshalb der `UploadedPhotoThumbnailListener` nach der Antwort.
- **Wege ohne Doctrine sieht der Listener nicht.** `ride.restrictedphotoaccess` lässt sich nur per SQL setzen
  (kein Formular, keine API), ebenso `app_user.blurgalleries` — danach, wie nach jedem rohen SQL an `photo.enabled`/`deleted`, immer
  `criticalmass:photos:conceal-renditions` laufen lassen.
- `/api/photo` und MCP `list_photos` filtern eingeschränkte Touren in der Abfrage (`PublicPhotoQuery`), nicht
  danach — sonst stimmen `size` und das Blättern nicht.

### Metadaten in Bildfassungen

- **Keine Fassung trägt Metadaten der Quelle.** Nach jedem Filter läuft `StripMetadataPostProcessor` (`default_filter_set_settings` in
  `liip_imagine.yaml`, gilt auch für neue Filter und die privaten Fassungen). Originale behalten ihre Metadaten.
- `MetadataStripper` zerlegt JPEG, PNG, WebP und GIF und übernimmt nur bekannte Abschnitte, ohne neu zu kodieren. Es bleiben
  die Drehkennung (einziger EXIF-Eintrag, `ExifBlock`, auch beim Zensieren) und das Farbprofil: Unverkleinerte Fassungen
  liegen ungedreht und im Farbraum der Quelle vor.
- **Bestand:** `criticalmass:renditions:strip-metadata [--dry-run] [--filter=…]` geht durch `public/media/cache` und
  `var/photos-hidden/media/cache`. Ersetzt wird je Datei per Temp-Datei und `rename()`; gelöscht wird nichts, eine
  beschädigte Datei bleibt unverändert, steht in der Ausgabe und führt zu Exit-Code 1, ebenso ein unlesbares Verzeichnis. Ein
  unbekannter Name hinter `--filter` bricht ab. Wiederholbar. Als Benutzer der
  Anwendung ausführen, nach dem Deploy, sonst entstehen währenddessen neue Fassungen nach altem Stand. Für Fotos ohne
  Original sind die Metadaten danach endgültig weg — vorher sichern.
- Was Browser oder Proxys schon geladen haben, erreicht der Befehl nicht; es verfällt mit deren Cache-Dauer.

### Foto-Werkzeuge: Zensieren, Verorten, Fotos einer Tour verorten

Drei Seiten im `PhotoManagementController`, alle im alten Rahmen (v2-Fassungen fehlen), erreichbar aus „Fotos
bearbeiten“ (`/{stadt}/{tour}/managephotos`) und von der Fotoseite. Berechtigt ist, wer das Foto bearbeiten darf
(`PhotoVoter`: Eigentümer oder `ROLE_ADMIN`); die Sammelseite zeigt und ändert **nur eigene** Fotos, auch für Admins.

- **Gemeinsames Muster:** ein FormType mit versteckten Feldern, die ein Stimulus-Controller füllt; normaler POST. Das
  CSRF-Token wird **vor** `handleRequest()` geprüft (`denyUnlessFormTokenValid()`), damit ein fehlendes Token 403 ergibt
  und kein Formularfehler; kaputte Eingaben sind 422. Kennungen: `photo_censor_<Foto>`, `photo_place_<Foto>`,
  `photo_relocate_<Tour>`. Kein FormType hat eine `data_class` — geschrieben wird erst, wenn `parse()` alles angenommen hat.
- **Zensieren** (`/photo/{id}/censor`, `PhotoCensorType`, `photo_censor_controller.js`, Logik in
  `assets/lib/censor_areas.js`): Flächen in Bildpunkten der gezeigten Fassung plus deren Breite. `PhotoManipulator::censor()`
  legt je Fläche ein deckendes Mosaik aus höchstens 5 × 5 einfarbigen Kacheln und entfernt die Metadaten (`strip()`, sonst
  bliebe das EXIF-Vorschaubild unzensiert); nur die Drehkennung kommt als einziger EXIF-Eintrag zurück, weil kleine
  Originale unverkleinert samt Kennung ausgeliefert werden. Das Editorbild trägt `image-orientation: none`, weil der Server
  in rohen Bildpunkten rechnet. Umgerechnet wird über die Breite; eine Fläche bis an den unteren Rand der Fassung wird bis
  zur letzten Bildzeile gezogen. Das Kreuz entfernt nur beim Antippen (ein Ziehen dort verschiebt). Begrenzer `photo_censor`.
- **`PhotoStorage::save()` vergibt bei jedem Speichern einen neuen Dateinamen** (gilt auch fürs Drehen), sonst lieferte
  nginx die alte Fassung weiter aus. Die abgelöste Datei wird zur Sicherung, wenn es noch keine gibt, **unter einem neuen
  zufälligen Namen**: Der alte stand in öffentlichen Adressen. Die Datei unter dem alten Namen wird samt
  Fassungen entfernt, außer ein anderer Datensatz trägt den Namen. Die Sicherung des Originals bleibt immer.
  Die Fassungen des alten Namens werden **vor** dem Flush entfernt (scheitert das, wird nichts gespeichert) und danach
  noch zweimal ohne Ausnahme (`removeStaleRenditions()`: je Filter einzeln, der Rest wandert ins private Verzeichnis).
- **Eine Bearbeitung je Foto zur Zeit:** `open()` sperrt das Foto (`photo-edit-<id>`, wartet höchstens 10 s, sonst 503) und
  lädt es neu, `save()` oder `close()` gibt es frei. Wer nach `open()` nicht speichert, ruft `close()`. Wurde das Bild
  zwischen Anzeige und Absenden ersetzt (Feld `image`), wendet die Zensurseite die Flächen nicht an (422).
- **Positionen aus Tracks:** Fotos ohne GPS-Angabe bekommen beim Hochladen die Stelle des nächsten Trackpunkts. Beim
  Beschneiden, Ausblenden und Löschen eines Tracks entfernt `TrackPhotoPositionSubscriber` die Positionen, die exakt auf
  einem nicht mehr sichtbaren Punkt liegen (`TrackPositionWithdrawal`); andere Orte bleiben. Zeigt ein anderer
  sichtbarer Track desselben Kontos zur Tour die Stelle (bis 25 m), wechselt das Foto auf dessen nächsten Punkt. Einblenden stellt nichts wieder
  her. Bestand: `criticalmass:photos:withdraw-track-positions [--dry-run]`; Tracks ohne lesbare Datei bleiben außen vor.
- **Verorten** (`/photo/{id}/place`, `PhotoCoordType`, `map/photo_place_controller.js`) und **Fotos einer Tour verorten**
  (`/{stadt}/{tour}/relocatephotos`, `PhotoPositionsType` mit **einem** JSON-Feld der geänderten Fotos,
  `PhotoPositionList`, `map/photo_relocate_controller.js`). Eine Liste, die ein Foto nennt, das nicht auf der Seite steht
  (fremd, andere Tour, gelöscht), wird ganz abgelehnt. `PlacementMap` liefert die Linien: nur, was die Tourseite ohnehin
  zeigt. **Exakt 0 in Breite oder Länge gilt überall als „keine Position“** (wie `Photo::punktNachfuehren()`), im PHP
  wie in `assets/lib/photo_positions.js`; die Karte schreibt deshalb nie eine 0. Positionen werden nicht geloggt.
- **Tests ohne Bilddateien:** Funktionstests ersetzen `PhotoStorageInterface` durch `FakePhotoStorage` und den
  Manipulator durch `RecordingPhotoManipulator` (`tests/Controller/Photo/Double/`); kein Test schreibt nach
  `public/photos` oder `public/media/cache`. Die JS-Logik hat Tests unter `tests/js/*.test.mjs` (`node --test`).

### Abgeschaltete Städte, Touren, Zyklen und Profile

- **Stadt** (`City::enabled = false`) **und Forum** (`Board::enabled = false`): Mit ihnen ist alles geschlossen, was an
  ihnen hängt (Touren, Mini-Masses, Fotos, Beiträge, Themen, Tracks, Profile …). **Eine Regel, eine Stelle:**
  `App\Criticalmass\Visibility\ContentPlace` — `isOpen($objekt)` für Objekte, `openCondition(Klasse::class, 'alias')`
  für Abfragen. Neue Listen, Statistiken und Timeline-Abfragen setzen `->andWhere(ContentPlace::openCondition(…))`, statt
  `c.enabled` selbst zu prüfen; DataQuery-Listen filtert `OpenPlaceQuery`.
- **Wer darf trotzdem?** `ContentVisibility::isAccessible()`: Administration und eigene Dienste alles, ein Konto seine eigenen
  Fotos, Tracks, Beiträge, Teilnahmen und Schätzungen. Eigene Listen, Datenexport und Kontolöschung filtern deshalb nicht.
  Übersichten lassen Geschlossenes für alle weg.
- **Aktionen brauchen keine eigene Prüfung:** `ContentVisibilityListener` prüft jedes Objekt in den Argumenten der Aktion
  (sonst 404). Ausnahmen stehen als `#[HandlesClosedPlace]` an der Aktion. Wer Objekte selbst nachlädt (MCP über
  `EntityResolver`), ruft `ContentVisibility` auf.
- **Gesperrte Stadt** (`BlockedCity`): Stadt- und Tourseite zeigen den Hinweis, alles andere ist 404.
- **Umschalten verschiebt Bildfassungen** (`PhotoVisibilityListener`): Fotos, das Titelbild der Stadt und die Bilder
  ihrer Touren (`ClosedPlaceImages`, auch wenn eine Tour die Stadt wechselt). Gelöscht wird nichts. Nach dem Umschalten
  per SQL `criticalmass:photos:conceal-renditions` laufen lassen. Bei einer nur gesperrten Stadt bleiben die Bilder.
- **Antworten im Forum** schreibt `OpenThreadTransaction`: Sie sperrt die Zeile des Themas und liest neu, ob es offen ist.
  Ein zurückgezogenes Thema zeigt keine Übersicht als letztes, und Abonnements nennen seinen Titel nicht
  (`ForumSubscription::getLabel()`, auch im Datenexport).
- **Tour** (`Ride::enabled = false`): abgesagt, bleibt sichtbar, markiert und kommentierbar.
- **`disabledByModeration`** an Tour und Zyklus: von der Administration (oder einem eigenen Dienst) abgesagt oder
  beendet; das hebt nur sie wieder auf (`RideVoter`, `CityCycleVoter`). Bei einem künftigen Enddatum ist bis dahin nur
  das Datum gesperrt. Alles andere ändert jedes Konto.
- **Social-Media-Profile** legt, ändert und schaltet nur `SocialNetwork/ProfileWriter` ab, für Webseite, API und MCP:
  Adressprüfung (`IdentifierPolicy`, nur neue und geänderte Kennungen, ohne DNS-Abfrage), 10 neue und 30 geänderte
  Profile je Konto und Tag, Sperre je Profil, Ab- und Anmelden bei feeds. Die aufgelöste Zieladresse prüft feeds.
  Das Profil eines Kontos (`user` gesetzt, keine Stadt, Tour oder Mini-Mass) ändern nur dieses, die Administration und die
  eigenen Dienste (`mayChange()`).
- **Beiträge aus feeds** werden einzeln gelesen, ein unlesbarer fällt allein weg. Einen Ausfall merkt sich
  `FeedItemProvider` nur zwei Minuten.
- **Critical Maps** (`CriticalMapsTraceClient`): höchstens 8 s je Anfrage; antwortet der Dienst nicht, ruht der Abruf eine
  Minute für alle Städte. Eine abgelehnte Anfrage (4xx) wird zehn Minuten gemerkt.
- **Social-Media-Profil**: Scheitert das Lösen bei feeds, behält es seine Feeds-ID;
  `criticalmass:social-network:release-from-feeds` holt es nach. Beiträge ohne aktives Profil zeigt die Timeline nicht.
  Scheitert das Anmelden, entsteht das Profil trotzdem: `PUT /api/{citySlug}/socialnetwork-profiles` und das
  MCP-Werkzeug melden es als `feeds_sync` (`ok`/`failed`), `criticalmass:social-network:migrate-to-feeds` holt es nach.
- **`Track::hiddenByModeration`**: von der Administration ausgeblendet; das Konto blendet ihn nicht wieder ein (Recht `toggle`
  im `TrackVoter`), selbst Ausgeblendetes schon. Die Administration findet ihn dafür in der Trackliste der Stadt.
- **Routen-Overlay** (`/{stadt}/routen/daten`): `private, no-cache` mit ETag; nur die Anwendung hält die Linien vor.
- **Track**: Wird er ausgeblendet, gelöscht oder beschnitten, entfernt `TrackMapImageListener` sein Kartenbild bei
  maps.jetzt; 15 Minuten lang wird es nicht neu bestellt (länger als die Timeline im Cache liegt).

**Absage, Enddatum und `disabledByModeration` schreibt nur `Moderation\LockedChange`** (Webseite, API, MCP): Es sperrt die
Zeile und lädt sie neu; Rechte prüfen und Formular bauen gehört in die übergebene Funktion, nicht davor.

**Beenden eines Zyklus** (`disable`) darf jedes Konto, außer die Administration hat das Enddatum gesetzt, auch ein künftiges.

### Zahlen einer Tour

- **Eine Teilnehmerschätzung je Konto und Tour:** Webseite, API und MCP speichern über `ParticipantEstimateWriter` (Sperre auf
  der Kontozeile). Kein Unique-Index: Der Bestand hat Doppelte und bleibt. Im Mittel zählt je Konto nur der jüngste
  Wert (`RideEstimateCalculator`), das gilt auch für Strecke und Dauer aus mehreren Tracks. Gäste zählen einzeln.
- **Rahmen:** Strecke bis 1.000 km, Dauer bis 240 h, Datum von 1990 bis in zehn Jahren (Konstanten in `Ride`). Strecke und
  Dauer prüft nur, wer sie setzt (`Ride::ESTIMATE_VALIDATION_GROUP` in API und MCP), nicht die Formulare.
- Nur sichtbare, nicht gelöschte Tracks liefern Schätzungen (`RideEstimateConverter`). Gelöschte Tracks sind für das
  Konto noch lesbar, aber nicht änderbar (`TrackVoter`).
- **Berechnete Werte** (`estimatedParticipants`, `estimatedDistance`, `estimatedDuration`) und der Slug einer Tour sind für
  API-Tokens von Konten gesperrt (403, `RideController::denyRideServiceFields()`); eigene Dienste und MCP setzen sie.
- **Gastschätzungen** je Tour und Tag: 3 je Anschluss, 20 je größerem Netz (`ClientNetwork::wide()`), 200 insgesamt.
- **Eine Tour braucht ein Datum** (`NotNull` an `Ride::$dateTime`, der Konstruktor setzt keines vor). API und MCP nehmen beim
  Anlegen das Datum aus der Adresse, wenn die Daten keines nennen (`Util\RideIdentifier`). Die Spalte bleibt nullable, der
  Bestand kann Touren ohne Datum haben: Listen und Statistik lassen sie in der Abfrage weg (`dateTime IS NOT NULL`), Seiten
  zu einer Tour zeigen einen Strich (`RideWithoutDateTest`).
- Ändert sich, was `TrackAnalyzer` berechnet: `TrackAnalysisProvider::VERSION` erhöhen.

### Bearbeiten wie in einem Wiki

Städte, Touren, Mini-Masses, Zyklen, Routenverläufe und Social-Media-Profile darf **jedes angemeldete Konto** anlegen
und ändern, auch fremde. Das ist so gewollt (#1404) und steht in der Datenschutzerklärung. `#[IsGranted('ROLE_USER')]`
ohne Prüfung des Eigentümers ist an diesen Aktionen deshalb kein Fehler; keine Voter für Eigentümer oder Maintainer
nachrüsten. Ausgenommen ist nur, was die Administration gesperrt hat (`disabledByModeration`, abgeschaltete Städte).
Persönliches (Fotos, Tracks, Schätzungen, Teilnahmen, Beiträge) gehört dem Konto und braucht einen Voter.

Weil jedes Konto alles ändern darf, schreibt eine Aktion **nur per POST mit gültigem CSRF-Token** (FormType oder
`isCsrfTokenValid()`). `WikiEditProtectionTest` prüft das für Städte, Touren, Mini-Masses und Zyklen gegen die Tabellen;
neue schreibende Aktionen dort eintragen.

**`RideChangeLimit`**: 200 Änderungen an Touren je Konto und Tag (bearbeiten, Vorschaubild, absagen, einschalten;
Webseite und API zusammen). Administratoren und Dienste sind ausgenommen.

### Teilnahmen

Je Konto und Tour gibt es eine Zeile (`participation_user_ride_unique`); `ParticipationManager` lässt gleichzeitige
Anfragen eines Kontos nacheinander laufen. Die Zähler an der Tour bildet `RideParticipationCalculator` unter einer Sperre
auf die Tour neu. Zusagen und „vielleicht“ gehen nur, wenn `Ride::acceptsParticipation()`
wahr ist: Tour nicht abgesagt und höchstens `Ride::PARTICIPATION_DAYS_AFTER_RIDE` (14) Tage her. Absagen und Löschen
geht immer. Ausgenommen ist die Zusage, die beim Hochladen eines Tracks entsteht. Bestehende Teilnahmen bleiben.

### Neuigkeiten höchstens ein Jahr alt

`NewsPeriod` (365 Tage) begrenzt den Reiter „Neuigkeiten“ einer Stadt (Abfrage bei feeds mit `dateTime[after]`), die
Statusbeiträge auf der Stadtseite und `/beitraege`. Gelöscht wird nichts: `/beitraege/<name>` und die Monatsseiten der
Timeline zeigen auch Älteres. Die Startseite zeigt ohnehin nur den letzten Monat.

### Doctrine ORM bleibt auf 3.7

Mit ORM 3.8.0 speichert Vich beim Ersetzen eines Bildes den neuen Dateinamen nicht (`ProfilePhotoControllerTest`,
geprüft am 30.12.2026). Deshalb steht in der `composer.json` `~3.7.5`; erst anheben, wenn dieser Test mit der neuen
Fassung grün ist.

### Regionen neuer Städte

Eine Stadt liegt in der untersten Ebene des Verzeichnisses: in einem Bundesland oder, wenn ein Land dort keine
Unterregionen hat, im Land selbst (`NewCityCheck::acceptsCities()`; als Abfrage für das Formular in
`RegionRepository::createCityRegionQueryBuilder()`, beide zusammen ändern). Die Regel gilt für Webseite, API und MCP.
Bekommt ein Land später Regionen, bleiben seine Städte am Land, bis jemand sie umhängt; das Formular bietet die
bisherige Region weiter an. Den Link zum Formular baut
`object_path(region, 'caldera_criticalmass_city_add')` für jede Tiefe.
Auf der Seite einer unbekannten Stadt (`/{citySlug}/add`) sucht die `NominatimCityBridge` die Region aus der Adresse
(`RegionRepository::findForAddress()`, nur innerhalb des genannten Landes). Passt keine, etwa weil Nominatim für Portugal
nur Distrikte nennt, kommt das Formular ohne Vorauswahl, und die Region ist Pflicht. Heißt ein Land im Verzeichnis anders als
in der englischen Länderliste, gehört es in `NominatimCityBridge::COUNTRY_NAMES`.
Einige Regions-Slugs sind doppelt vergeben: Auf der Webseite entscheidet der Elternteil in der Adresse, API und MCP
kennen nur den Slug und nehmen die Region mit der kleinsten ID.

### Anlegen: Slugs und Mengen

- **Neue Städte speichert nur `CityCreator`** (Webseite, API, MCP). Jeder Slug gehört genau einer Stadt (Unique-Index
  `cityslug_slug_unique`), ist nie leer und höchstens 50 Zeichen lang; sonst kommt eine `CitySlugException`.
- **Slugs von Touren** vergibt nur die Administration (Webseite, MCP) oder ein eigener Dienst; ein neuer oder geänderter Slug ist
  je Stadt eindeutig (`UniqueRideSlug`). Kein Unique-Index: Der Bestand kann Doppelte haben und bleibt bearbeitbar, die
  Adresse gehört dann der Tour mit der kleinsten ID.
- **`CreationLimit`** zählt neue Städte (50), Zyklen (100), Touren (300) und Mini-Masses (300) je Konto und Tag, auf der
  Webseite und mit API-Token zusammen. Administratoren und Dienste mit Dienst-Token (ride-generator) sind ausgenommen.
  Beim Kopieren zählt jede Mini-Mass; Touren aus einem Zyklus zählt weiter `cycle_execute`.

### Freie Texte ausgeben und suchen

- **Suche per `LIKE`:** Suchtext immer über `Util\LikePattern` (Kleinschreibung, `%` und `_` maskiert, höchstens 100 Zeichen).
- **Konsole:** gespeicherte Texte nur über `Util\ConsoleText`: `plain()` für success/error/warning/note/info von
  `SymfonyStyle`, `escaped()` für alles andere (`writeln`, `listing`, Tabellen, Rückfragen). `ConsoleTextUsageTest` prüft das.
- **Dateinamen in Kopfzeilen:** `Util\AttachmentDisposition`. **Markdown zum Kopieren:** `Embed\MarkdownText`.
- **Bilder in Texten** bleiben nur Bilder, wenn die eigene Adresse auf eine Bilddatei endet; der Rest wird zum Link.
- **MCP:** Nur `McpToolException` trägt Text für den Client. Alles andere fängt `McpServer` ab, auch das Log bekommt die
  Meldung nicht.
- **Terminbild und Jahresbild** gehen über `RenderedImageCache` (eine Stunde gemerkt, gezeichnet wird je Netz begrenzt).
- Forensuche und Suche nach Städten und Touren teilen sich eine Drossel je Client-Netz (`site_search`: 120 auf einmal,
  60 je Minute; `SearchRateLimitSubscriber`). Neue Textsuchen dort eintragen.

### Meldungen entscheiden

Beide Formulare in `/moderation/reports` schicken `version` (Hash des Textes) mit, „Beitrag bleibt stehen“ auch
`lastReport`. Passt die Fassung nicht mehr, wird nicht entschieden; neuere Meldungen bleiben beim Verwerfen offen.

### Ride generation from city cycles

Rides are not entered by hand — they are generated from `CityCycle` recurrence patterns by
the **separate `ride-generator` app** (`POST /api/preview`, URL in
`CRITICALMASS_RIDE_GENERATOR_URL`; `CRITICALMASS_RIDE_GENERATOR_TOKEN` is sent as `X-API-Token`
when set and has to match `API_AUTH_TOKEN` there). The generated period runs out every few months and has
to be refilled; on 2026-08-29 rides ended after August 2026 and Sept–Dec 2026 were generated
(952 rides / ~240 cities).

- **Bulk:** `bin/console criticalmass:cycles:generate-rides --from=YYYY-MM --until=YYYY-MM
  [--city=slug] [--dry-run]` (`src/Command/Cycles/GenerateRidesCommand.php`) — iterates all
  cities with an active cycle. **Idempotent**: the `SingleRideForDay` validator queries the
  DB, so already-covered cities are skipped. The command therefore flushes **per city**;
  don't batch the flush or the validator goes blind.
- **Single cycle:** `CityCycleExecuteController` (`/{citySlug}/cycles/{id}/execute`) — the
  admin UI, one cycle at a time.

Two traps in the generator, both of which the UI still has:

- **It returns one month too many.** `ApiController::preview` walks whole months and, depending
  on the timezone offset of `fromDate`, hands back a ride of the month *after* `untilDate`
  (`+02:00` leaks, `+00:00` does not). The command builds its dates in UTC **and** filters the
  response to the requested range — keep both.
- **`CycleExecutable::$cityCycle` is `#[Ignore]`**, so it is never serialized. The generator
  only ever sees `citySlug` and fetches *all* cycles of that city (`validNow=true`); the
  controller then stamps the one clicked cycle onto every result. The command instead maps each
  ride back via `cycle.id` from the response.

### Anmeldung: passwortlos, drei Wege

Die App kennt **kein Passwort**, es gibt kein Passwortfeld in der Datenbank.
`User::getPassword()` liefert den **Sicherheitsstempel** (`app_user.security_stamp`, sonst `''`):
Symfony vergleicht ihn beim Auffrischen der Sitzung, und er steckt über
`User::getRememberMeFingerprint()` in der Signatur der Remember-me-Cookies. `OtherDevicesSignOut`
erneuert ihn (Mailwechsel, Passkey gelöscht, OAuth getrennt, Knopf „Auf allen anderen Geräten
abmelden“) — danach enden alle anderen Sitzungen und Cookies, das eigene Cookie wird neu ausgestellt, und
verbundene Apps (OAuth2) verlieren den Zugriff, offene Anmeldelinks enden (`User::getLoginLinkFingerprint()`); API-Tokens und
Passkeys bleiben. Neue Konten bekommen den Stempel im Konstruktor, bestehende ohne Stempel bleiben angemeldet. **Abmelden** und eine
neue Anmeldung im selben Browser beenden nur die Remember-me-Cookies der einen Anmeldung samt ihrer Erneuerungen (`RevocableRememberMeHandler`,
`RememberMeFamilies`, Pool `cache.remember_me` in `var/remember_me/<env>` — wie `var/login_link` nicht leeren), dazu alle
Sitzungen, die über eines dieser Cookies entstanden sind.
Alles, was einen dauerhaften Zugang schafft oder die Anmeldewege ändert, verlangt
`IS_AUTHENTICATED_FULLY` (ein Remember-me-Cookie allein reicht nicht): neue Mailadresse beantragen,
Passkey anlegen (`/passkey/register`), API-Token beantragen (POST auf `/profile/api-tokens`),
Passkey löschen, OAuth trennen, andere Geräte abmelden, dazu Datenexport und Benutzername. Ansehen,
Passkey umbenennen, Token widerrufen und den Mailwechsel **bestätigen** gehen mit Remember-me. Der letzte
Passkey lässt sich nur löschen, wenn das Konto eine Mailadresse oder eine Facebook-/Strava-Verknüpfung hat. Statt des Formulars zeigen die Seiten dann einen Link auf
`/profile/reauthenticate/{passkeys|api-tokens|profile}` (GET, führt über `/login` und zurück; ein
POST hinterließe kein Sprungziel).

**Konto sperren:** `criticalmass:user:block <Kontonummer|Adresse> [--unblock]` setzt `app_user.blocked_at`. Der
`BlockedAccountChecker` prüft es bei jeder Anmeldung, in laufenden Sitzungen (`user_checker_on_refresh`), bei
API-Tokens und MCP; einen Anmeldelink bekommt das Konto nicht, Mails an die Admins auch nicht. Der Befehl widerruft verbundene Apps. Inhalte bleiben sichtbar. **`enabled` ist keine
Sperre**, jede Anmeldung schaltet es ein. Konsolenbefehle suchen Konten über den `AccountFinder`: Passen mehrere,
brechen sie ab und nennen die Kontonummern; `"#123"` meint immer die Kontonummer (ein Benutzername kann aus Ziffern bestehen).

**Grenzen für Anmeldemails:** `login_email_new_address_global` deckelt nur Adressen ohne Konto (500 am Tag, je
Client-Netz 20, je größerem Netz 60, dieselbe Antwort); bestehende Konten zählen dort nie mit. **Vor dieser gemeinsamen
Grenze und vor `oauth2_register_global` steht eine je Netz (`ClientNetwork::of()`, IPv6 /64) und eine je größerem Netz
(`ClientNetwork::wide()`, IPv6 /48, IPv4 /24).** Mailwechsel: je Konto 5 in der Stunde und 10 am Tag, je Zieladresse 40 am
Tag (`email_change_address`). Entscheidungen über Meldungen: ein Gast-Postfach bekommt je Beitrag eine Mail und höchstens
20 am Tag (`report_decision`). `report_receipt_global` deckelt
Eingangsbestätigungen an Gäste, `post_report_mail` die Mails an die Admins (danach eine Sammelmail je Stunde). Ist eine
gemeinsame Grenze erreicht, steht das als `error` im Log: In prod verwirft `fingers_crossed` Anfragen, die nur warnen.

**`APP_SECRET`** liest `%env(app_secret:APP_SECRET)%` (`AppSecretEnvVarProcessor`): Außerhalb von dev und test brechen
Konsole und Webseite mit einer Meldung ab, wenn der Wert leer, der Platzhalter aus `.env.dist` oder ein früher im Repo
veröffentlichter ist. Für `OAUTH_ENCRYPTION_KEY` gilt dasselbe, betroffen sind dort nur `/token` und `/authorize`.

**Vollständige Adressen** (Anmeldelink, Links in Mails) tragen in prod immer https (`SecureUrlSubscriber`), unabhängig von
`TRUSTED_PROXIES`.

**Benutzernamen** werden unter `UserRepository::lockUsernames()` geprüft und gespeichert (Profil und OAuth-Konten); einen
eindeutigen Index gibt es nicht, weil auch ähnlich aussehende Namen als vergeben gelten und der Bestand Dubletten enthält. Pflicht,
Länge (255) und „keine Url“ stehen in `UsernameType`, nicht an der Entity: Ein alter Name darf die übrigen Formulare des
Profils nicht sperren. Unsichtbare und Richtungszeichen lehnt `UsernameGuard::hasInvisibleCharacters()` ab (Verbinder in Emoji,
Persisch und indischen Schriften bleiben erlaubt), auch bei Namen von Facebook. Grenze: `username_change`, 20 Versuche in der Stunde.

**Anmeldelink:** Der Link aus der Mail öffnet nur eine Bestätigungsseite (GET, `LoginController::check()`);
angemeldet wird erst per POST mit CSRF-Token `login_link` (`login_link.check_post_only`,
`LoginLinkCsrfSubscriber`). Er gilt 10 Minuten und **genau einmal** (`max_uses: 1`, Pool `cache.login_link` in
`config/services.yaml`, Verzeichnis `var/login_link/<env>` — bewusst nicht unter `var/cache`, das jeder Deploy
austauscht). Ein abgelaufener Link führt gleich zurück auf `/login`.
Zwei Links derselben Sekunde für dasselbe Konto sind identisch und werden zusammen verbraucht — Tests
leeren deshalb `cache.login_link` im `setUp()`. **Abmelden** nur per POST mit CSRF-Token (`logout`,
Menüeintrag als Formular). **OAuth** prüft den `state` (`csrf: true` in `hwi_oauth.yaml`).
Strava stellt seine API zum 01.06.2027 auf `https://www.api-v3.strava.com` um: dann `STRAVA_API_BASE_URL` in der
`.env.local` setzen. Der Knopf auf `/login` ist Stravas offizielle Schaltfläche (Markenrichtlinien, 48 px hoch); kein
nachgezeichnetes Logo und kein Font-Awesome-Zeichen verwenden.

Angemeldet wird über **Magic Link** (`login_link`, Konten entstehen erst beim Einlösen im
`AccountCreatingLoginLinkHandler`, einen `/register`-Endpunkt gibt es nicht), über **OAuth** (Facebook/Strava, HWIOAuthBundle) oder über einen
**Passkey**.

**Der Anmeldelink per Mail bleibt für jedes Konto verfügbar.** Passkeys kommen additiv
dazu, sie ersetzen den Rückfallweg nicht — ein Opt-out („Konten mit genug Passkeys dürfen
den Mail-Login abschalten") ist ausdrücklich **nicht** gewollt und soll auch nicht
vorgeschlagen werden. Die bewusst akzeptierte Folge: Die Sicherheitsuntergrenze eines
Kontos ist dauerhaft die Mailbox. Der Gegenwert ist, dass niemand sich aussperren kann.

**Facebook/Strava laufen aus (seit #1661, 21.12.2026):** Der Mitgliederbereich fordert OAuth-Konten auf, einen
Passkey einzurichten bzw. eine Mailadresse zu hinterlegen (57 der 69 Strava-Konten hatten keine) und dann die
Verbindung zu trennen (`OauthDisconnectController`, POST + CSRF `oauth_disconnect_<dienst>`). Getrennt wird nur,
wenn `User::hasMailLogin()` oder ein Passkey bleibt — sonst sperrt sich das Konto aus. Die Login-Buttons gibt es
noch; sie zu entfernen ist ein eigener Schritt (#1390).

**OAuth2-Server für MCP** (`league/oauth2-server-bundle`, Doku `docs/mcp-server.md`): Die Consent-Zustimmung ist an die
angezeigte Anfrage gebunden (`App\OAuth2\AuthorizationConsent`, CSRF `oauth2_consent_<request_id>`), Rücksprung nie an eine
Adresse aus dem Request. Schreib-Scopes kommen nur ins Token, wenn ein Admin sie einzeln ankreuzt
(`OAuth2ScopeResolveListener`, gebunden an die `code_challenge` der Anfrage); ein Token ohne Scopes entsteht nie, weil
league beim Refresh sonst auf alle Client-Scopes zurückfiele (`RefreshScopeGuard`). `redirect_uris` prüft
`RedirectUriPolicy` bei Registrierung **und** `/authorize` (auch Altclients). Zur Adresse eines Clients leitet `/authorize` nur nach
einer Entscheidung auf der Consent-Seite weiter, sonst zeigt es die `AuthorizationErrorPage`. Widerruf unter `/profile/connected-apps`. Als Kennung
tragen die Tokens `user:<webauthnUserHandle>`, nie die Mailadresse (`App\OAuth2\TokenSubject`, eigener Provider
`token_subjects` nur für die Firewall `mcp`). Tokens von vor 12/2026 nennen noch die Adresse: Sie gelten weiter und
bekommen beim Erneuern die neue Kennung; wer Tokens eines Kontos sucht, nimmt `TokenSubject::allOf()`. Konten ohne
Adresse bekommen keine Tokens. **Über Facebook/Strava entstehen weiter neue Konten** (F37; #1673 hatte das kurz
abgeschaltet, auf Entscheidung des Nutzers vom 21.12.2026 zurückgenommen). `UserProvider::createUser()` übernimmt die
Adresse **nur von Facebook**, normalisiert wie `EmailNormalizer`,
nur wenn sie gültig ist (`Mime\Address`) und kein anderes Konto sie in irgendeiner Schreibweise trägt
(`UserRepository::isEmailTaken()`). Sonst — und bei Strava immer — entsteht das Konto ohne Adresse mit der Kennung
`account:<webauthnUserHandle>`; der Handle wird vor der Anmeldung gespeichert. Der Nickname des Anbieters wird nur
Benutzername, wenn `UsernameGuard` ihn erlaubt (nicht reserviert, nicht verwechselbar, nicht vergeben), sonst
`User::DEFAULT_USERNAME`. Ein OAuth-Login landet nie in einem fremden Konto, nur in dem mit derselben Anbieter-ID.
**Annahme, nicht belegt:** dass Facebooks `email` bestätigt ist. Meta sagt nur, das Feld fehle ohne *gültige* Adresse;
„bestätigt“ ist gängige Praxis, keine Zusage. Wäre eine unbestätigte Adresse dabei, ginge die Vorab-Übernahme einer noch
freien Adresse wieder (bestehende Konten sind nie betroffen). Der Nutzer hat am 21.12.2026 mit diesem Restrisiko entschieden.
Im Test läuft die OAuth2-Persistenz wie in Prod über Doctrine.

**Kennung der Konten (`User::getUserIdentifier()`):** die Mailadresse, bei Konten ohne Adresse (kein `@`,
`hasMailLogin()` falsch) `account:<webauthnUserHandle>`. Vorher war sie dort leer, und Symfony 8 ließ diese Konten
nicht mehr hinein („Empty user identifier“). Aufgelöst wird über `UserRepository::findOneByUserIdentifier()` im
Provider `users` (`AccountUserProvider`) und im WebAuthn-`UserEntityRepository`; die Ersatzkennung gilt nur, solange
das Konto keine Adresse hat. Für sie entsteht **nie** ein Anmeldelink (`AccountCreatingLoginLinkHandler`). Die
Kennung ist vertraulich (Adresse bzw. Handle) und gehört in keine Ausgabe.

**Passkeys (WebAuthn)** laufen über `web-auth/webauthn-symfony-bundle`. Was daran nicht
selbsterklärend ist:

- **RP ID ist `criticalmass.one`.** `criticalmass.in`, `www.criticalmass.in` und
  `criticalmass.one` liefern dieselbe App ohne Redirect aus, sind aber teils
  verschiedene registrierbare Domains. Die `.in`-Domains sind über **Related Origin
  Requests** abgedeckt: `webauthn.allowed_origins` wird unter `/.well-known/webauthn`
  ausgeliefert. **Eine Änderung der RP ID entwertet jeden registrierten Passkey.**
- `allowed_origins` **muss literal** in der Config stehen (deshalb Produktionswerte in
  `config/packages/prod/webauthn.yaml`, dev/test in `config/packages/webauthn.yaml`).
  Der Compiler-Pass liest die Liste zur Container-Bauzeit und legt die
  `/.well-known/webauthn`-Route nur an, wenn er ein echtes Array sieht — ein `%env()%`
  wäre dort noch ein String. Aus demselben Grund lässt sich die Liste nicht per
  `when@dev` leeren: Config-Merge ergänzt Listen, er ersetzt sie nicht.
- Der Loader-Eintrag `type: webauthn` in `config/routes.yaml` ist Pflicht, sonst
  existieren weder `/.well-known/webauthn` noch die vier `/passkey/`-Endpunkte.
- **Alle vier Endpunkte sind auf `/passkey/…` umgebogen.** Die Vorgaben des Bundles wären
  `/login/options`, `POST /login`, `/register/options`, `POST /register` — und `POST /login`
  gehört bereits `login_perform`.
- **Sicherheitsrelevant:** Über die Firewall läuft nur die *Anmeldung*. Deren
  Registrierung ist der Sign-up-Ablauf für neue Konten (lehnt jeden bestehenden Namen ab)
  und nimmt den Benutzernamen aus dem Request-Body. Passkeys an ein bestehendes Konto
  hängen stattdessen die Controller aus `webauthn.controllers.creation` mit dem
  sitzungsbasierten `CurrentUserEntityGuesser`, zusätzlich verlangt `access_control`
  `IS_AUTHENTICATED_FULLY` auf `/passkey/register`. **Keins von beidem lockern**, sonst kann sich jeder
  einen Passkey auf ein fremdes Konto legen.
- Die Anmeldung läuft per `fetch()`, eine Server-Umleitung käme nie im Fenster an.
  `PasskeyLoginSuccessHandler` antwortet deshalb mit `redirectUrl` (dem Target Path der
  Firewall), und „Eingeloggt bleiben“ reist als `?_remember_me=1` in der URL mit —
  Symfonys Remember-me liest keinen JSON-Body. Der Stimulus-Controller liest dafür die
  Checkbox des Mail-Formulars (`data-passkey-remember-me-field-value`).
- Der **User-Handle** ist `User::$webauthnUserHandle` (UUID, lazy erzeugt), bewusst **nicht**
  die E-Mail: die lässt sich im Profil ohne Re-Verifikation ändern, und mit ihr als Handle
  wären danach alle Passkeys des Kontos tot.
- **Ein neuer Passkey löst eine Mail an das Konto aus** (`PasskeyMailer`, aufgerufen vom `WebauthnCredentialRepository`).
- `App\Entity\WebauthnCredential` erbt von der Mapped Superclass `Webauthn\CredentialRecord`,
  deren XML-Zuordnung aus dem Bundle als eigenes Doctrine-Mapping eingebunden ist. Die
  Credential-ID liegt **base64-kodiert** in der Datenbank (`findOneByCredentialId()` muss
  selbst kodieren) und ist ein `LONGTEXT`, ihr UNIQUE-Index braucht deshalb eine
  Präfixlänge.
- **Neue Passkeys verlangen PIN, Fingerabdruck oder Gesicht** (`creation_profiles`, `user_verification: required`). Bei der
  Anmeldung bleibt es bei `preferred`, sonst kämen Schlüssel ohne diese Prüfung nicht mehr hinein.
- **Voter lesen `ROLE_ADMIN` aus dem Token, nie vom Konto** (`AbstractVoter`, dritter Parameter `$isAdmin`): Ein API-Token
  trägt nur `ROLE_API_TOKEN` und damit nie Adminrechte.
- `WebauthnCredentialVoter` hat bewusst **keine `ROLE_ADMIN`-Ausnahme**, anders als
  `TrackVoter`/`PhotoVoter`: Wer fremde Passkeys löschen könnte, sperrt Nutzer aus ihren
  Konten aus.

### Frontend (`assets/`)

Zwei Webpack-Encore-Entries: `app` (`assets/app.js`, bisheriges Design) und `app-v2`
(`assets/app-v2.js`, neue Ansicht, siehe unten). Beide laden dieselben Stimulus controllers in `assets/controllers/` — maps (Leaflet + MapLibre GL), charts (Chart.js), datatables, search, geocoding, ride date checking.

`passkey_controller.js` ist bewusst **ohne** `@simplewebauthn/browser` geschrieben: Die
base64url-Umrechnung können die Browser über `parseCreationOptionsFromJSON()` / `toJSON()`
inzwischen selbst, und eine neue Frontend-Dependency würde die eingefrorene
`package-lock.json` neu auflösen (siehe Frontend note oben). Die Conditional UI hängt an
`autocomplete="username webauthn"` in `LoginType` und ist über
`data-passkey-conditional-value` nur auf der Login-Seite aktiv.

**Content-Security-Policy** (`docs/content-security-policy.md`): `CSP_ENFORCE=1` setzt sie durch, sonst melden
Browser Verstöße nur an `/csp-report` (`var/log/csp-<Datum>.log`). Umschalten in der `.env.local` des Servers, zurück mit `0`;
beides wirkt ab dem nächsten Request ohne `cache:clear`, die Vorgabe im Repo bleibt `0`. Deshalb keine Inline-Skripte, keine `on…=`-Attribute, keine
Skripte fremder Hosts und kein Handlebars (erzeugt Code im Browser) — Vorlagen im `<template>` füllt
`assets/lib/mini_template.js`. Neue fremde Dienste in `App\Security\ContentSecurityPolicy` eintragen.
`public/js/captcha-widget.js` und `matomo.js` sind Kopien, die von Hand erneuert werden. Erlaubte Hostnamen stehen
in `TRUSTED_HOSTS` (Vorgabe in `framework.yaml`).

### Neue Ansicht (`templates/v2/`)

Die neue Gestaltung ist ein **freiwilliger Test**, den Nutzer selbst einschalten. Ohne
`FEATURE_DESIGN_V2=true` (Flagception-Flag `design_v2`) ändert sich für niemanden etwas.

- **Wer was sieht:** `App\Design\DesignChoice`. Angemeldet zählt `app_user.design_v2`
  (nullable), sonst – und bei `null` – das Cookie `cm_design` (`v1`/`v2`). Das Kontofeld
  schlägt das Cookie; wer beim Testen angemeldet auf „bisherige Ansicht“ schaltet, setzt
  `design_v2 = false` und sieht danach trotz Cookie das alte Design.
- **Umschalten:** `POST /ansicht` (`DesignController`), CSRF zustandslos über
  `framework.csrf_protection.stateless_token_ids`, damit Gäste dafür keine Sitzung bekommen.
- **Template-Auflösung:** `App\Twig\Loader\DesignAwareLoader` steht in der Loader-Kette
  vor dem Dateisystem und liefert `templates/v2/<name>`, wenn die Datei existiert. Eine Seite
  wird neu, indem man zu dem Template, das ihr Controller rendert, eine Datei mit
  **demselben Pfad** unter `templates/v2/` anlegt. Controller bleiben unverändert.
- **Regeln, die `V2TemplateRulesTest` prüft:** v2-Seiten erben nur von `v2/Layout/…`;
  `Template/MasterTemplate|StandardTemplate|FullscreenTemplate` und `email/*` bekommen nie
  eine v2-Fassung. So landet eine noch alte Seite nie halb im neuen Rahmen.
- **Kein Partial mit v2-Fassung, das eine alte Seite noch einbindet** – sie bekäme sonst
  neues Markup mit altem Stylesheet. Deshalb bleibt `Template/Includes/_alerts.html.twig`
  (über `AlertController` auch von alten Seiten gerendert) bewusst alt.
- **`CachedTimeline`** hält fertiges HTML für alle Besucher; die Ansicht steht im
  Cache-Schlüssel. Wer anderswo gerendertes HTML cacht, muss das ebenso tun.
- **Stylesheet:** `assets/scss/v2/` – Bootstrap 5.3 ohne die BS3-Kompatibilitätsschicht,
  Bausteine mit Präfix `cm-` (die Namen `.card`, `.btn` … gehören Bootstrap). Ein Akzent
  (`--cm-accent`), Radien nur `--cm-r` (12 px) und `--cm-r-s` (6 px), keine
  Großbuchstaben-Zeilen, keine Pillen, keine bunten Etiketten. Archivo liegt als woff2 in
  `assets/fonts/archivo/` (OFL) – nicht als npm-Paket, `package-lock.json` ist eingefroren.
- **Beide Fassungen im Gleichschritt:** Wer ein altes Template ändert, zieht die v2-Fassung nach.
  `V2TemplateParityTest` verlangt denselben leeren Block `analytics` und dasselbe `noindex`,
  `LegalTextsTest` denselben Wortlaut in Impressum und Datenschutzerklärung, `V2/LayoutTest`, dass
  jeder Link aus Menü und Fußzeile auch in der neuen Ansicht erreichbar ist.
- **Menü:** Hauptpunkte in `_nav_items`, Kontopunkte in `_account_items` (Klappmenü links, auf
  schmalen Bildschirmen `_menu`). Neue Menüpunkte dort eintragen, nie nur an einer Stelle.
- **Kartenbilder von Tracks** (`static_map_polyline`) mit `track.user.color` bestellen. Jedes Bild steht mit
  dem Hash der Strecke in `static_map_image` (`StaticMapImageRegistry`); zieht `TrackMapImageListener` einen Track
  zurück, gehen die Bilder in allen Farben weg. Was scheitert, bleibt vorgemerkt und wird von
  `criticalmass:tracks:remove-withdrawn-map-images` (stündlich per crontab) nachgeholt.
- **Texte:** keine Erklär- oder Hinweistexte, keine Untertitel, die nur beschreiben, was
  zu sehen ist. Beschriftungen, Leerzustände und Inhalte der alten Seite bleiben.
- **Formulare** immer über die FormTypes der Controller rendern, nie Felder oder Tokens von
  Hand nachbauen. Kommentarformulare kommen weiter über
  `render(controller('…PostController::write…Action'))`; `v2/Post/write.html.twig` zeigt sie
  bei Themen inline, sonst im Dialog `#modal-add-post`.
- **Zeitzonen:** `Ride.dateTime` ist UTC → mit `ride.city.timezone` formatieren;
  `CityCycle.time` ist Ortszeit, als UTC gespeichert → `|date('H:i', 'UTC')`;
  `Subride.dateTime` enthält gemischte Daten (#1569) → unverändert `.format('H:i')`.
- **Twig-Falle:** Einen gerenderten Ausschnitt nicht als `include()`-Wert weiterreichen
  (wird doppelt escapt), sondern `{% set x %}{% include … %}{% endset %}`.
- **Fehlerseiten:** Bundle-Vorlagen (`@Twig/Exception/…`) kennt der Loader nicht. Deshalb erbt
  `templates/bundles/TwigBundle/Exception/error404.html.twig` (und error403 ebenso) nur von
  `Exception/error404.html.twig`, und erst dieser Name wählt zwischen `templates/Exception/` und
  `templates/v2/Exception/`. 404 und 403 stehen im jeweiligen Rahmen und setzen `noindex` über den
  Block `additionalHeaderElements`; alle anderen Codes rendert `error.html.twig` ohne Rahmen, Assets
  und Datenbank, mit einem deutschen Kurztext je Statuscode. Scheitert eine Fehlervorlage selbst,
  rendert Symfony über `terminateWithException` eine zweite Runde für die neue Ausnahme (500 → die
  eigenständige `error.html.twig`, der ursprüngliche Status geht verloren); erst wenn auch die
  scheitert, kommt Symfonys Standardseite. Vorschau in dev und test unter `/_error/{code}`
  (`config/routes/framework.yaml`). Unter PHPUnit hält sich der Kernel für eine Kommandozeile und
  nimmt den CLI-Renderer – `ErrorPagesTest` setzt darum `APP_RUNTIME_MODE=web=1`.
- **Tests der v2-Seiten** (`tests/Controller/V2/`) setzen `$_ENV['FEATURE_DESIGN_V2']`
  und das Cookie selbst und dürfen nicht von gebauten Assets abhängen: Die CI baut keine,
  ohne `entrypoints.json` gibt Encore keine `<link>`-Tags aus.

### Tests (`tests/`)

Mirror `src/` structure. Controller tests extend `AbstractControllerTestCase`. Domain tests cover entities, serializers, validators, ride namer, geo, participation, statistics, etc. PHPUnit 11, `APP_ENV=test`.

Im dev-Modus meldet `/dev/login/{email}` (`DevLoginController`) ohne Mail an – praktisch, um angemeldete
Seiten im Browser oder per headless Chrome anzusehen.

## Git-Workflow

- **Niemals direkt auf `main` committen** — immer einen passenden Feature-/Bugfix-Branch erstellen (z.B. `feature/add-xyz`, `fix/broken-abc`, `security/fix-xyz`)
- **Kein Squash Commit und kein Squash Merge** — alle Commits bleiben einzeln erhalten

## Pull Requests

### Labels
Bei jedem neuen PR automatisch passende Labels setzen:

- **`AI-generated`** — Immer setzen bei von Claude erstellten PRs
- **`PHP`** — Bei Änderungen an PHP-Dateien
- **`Twig`** — Bei Änderungen an Twig-Templates
- **`javascript`** — Bei Änderungen an JavaScript-Dateien
- **`bug`** — Bei Bugfixes
- **`enhancement`** — Bei neuen Features oder Verbesserungen
- **`dependencies`** — Bei Änderungen an composer.json, package.json, yarn.lock

### PR-Erstellung
- Titel kurz und prägnant (unter 70 Zeichen)
- Body mit Summary (Bullet Points) und Test Plan
- Am Ende: `🤖 Generated with [Claude Code](https://claude.com/claude-code)`

## Code Style

- PHP: Symfony conventions, `declare(strict_types=1)`
- Templates: Twig with Bootstrap 5 form theme
- Entity mapping: PHP attributes (not annotations)
- Validation: PHP attributes (`#[Attribute]`, not `@Annotation`)

## CI/CD

- PHPStan and PHPUnit must pass
- Bei PHPStan-Fehlern: `phpstan-baseline.neon` aktualisieren
