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

**Die Baseline taugt nur fuer MySQL.** Sie enthaelt `ENGINE`, `AUTO_INCREMENT` und
`LONGTEXT`; auf der Produktion ist sie als erledigt eingetragen, aber eine frische
Installation gegen PostgreSQL scheitert daran. Entweder bekommt sie eine
Plattformweiche, oder frische Installationen laufen ausdruecklich ueber
`doctrine:schema:create`. Offener Punkt.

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
docker-compose up -d      # MariaDB (port 8002), Redis, Memcached, Mailcatcher (port 1080)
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
- **`Criticalmass/`** — Domain logic (~30 sub-namespaces): `Image/` (photo processing), `Geo/` (GPS/coordinates), `DataQuery/` (API filtering), `Participation/`, `Statistic/`, `Strava/` (import), `Timeline/`, `RideNamer/`, `Router/` (custom entity routing), etc.
- **`Repository/`** — One Doctrine repository per entity
- **`Command/`** — Console commands: `Cycles/`, `Photo/`, `Track/`, `Statistic/`, `SocialNetwork/`
- **`EventSubscriber/`** — Domain event subscribers for Photo, Track, Participation, RideEstimate, etc.
- **`ValueResolver/`** — Symfony argument resolvers for `City`, `Region`, `Ride`, `Thread` (resolved from route slugs)
- **`Twig/Extension/`** — 9 custom extensions (Router, DateTime, Seo, SocialNetwork, etc.)

### Custom Entity Router

Notable pattern: entities are annotated with `#[Routing\DefaultRoute]` and `#[Routing\RouteParameter]` attributes. The `DelegatedRouterManager` in `src/Criticalmass/Router/` generates canonical URLs for any entity by introspecting these attributes. Used extensively in Twig via `RouterTwigExtension`.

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

Users upload GPX/FIT **tracks and photos through one form** at `/upload` (`UnifiedUploadController`, Uppy dashboard, one POST per file to `/upload/file`). The Strava data-import path is being retired: the API Agreement's retention/deletion rules (Policy §6.2/§6.3/§7.4) forbid permanently and publicly archiving API-sourced data (epic #1388). `UploadDispatcher` (`Criticalmass/Upload/`) routes each file by extension to a handler that parses it into a **candidate** and either matches it to a ride or parks it for review:

- **Tracks** (`.gpx`, `.fit`) → `TrackUploadHandler` → `UploadedTrackCandidateFactory` → `TrackImportCandidate` → `TrackDecider` (voters in `Criticalmass/MassTrackImport/Voter/`, threshold 0.75, wired via `TrackVoterPass`) → `FileTrackImporter` turns a confirmed candidate into a `Track`. FIT is normalised to GPX on ingest (`Geo/FitService/FitToGpxConverter`), so everything downstream stays GPX-only. Sensor data survives the conversion (`Geo/GpxService/TrackPointSensors`): heart rate, cadence, temperature and speed (m/s) go into the Garmin `gpxtpx:TrackPointExtension`, power into a plain `<power>` element like Strava's GPX export. phpGPX writes prefixed unknown extensions (e.g. `pwr:PowerInWatts`) back without a namespace declaration, so uploads are normalised to `<power>` first. The original upload file is not kept — what a converter drops is gone for good.
- **Images** (`.jpg/.jpeg/.png/.webp/.gif/.heic/.heif`) → `PhotoUploadHandler` → `PhotoCandidateFactory` → `PhotoImportCandidate` (staged **outside the web root** in `var/photo-candidates`, #1395) → `PhotoDecider` (date + GPS proximity) → `PhotoCandidateImporter` turns a confirmed gallery into `Photo`s via the normal `PhotoUploadedEvent` enrichment. HEIC/HEIF are normalised to JPEG on ingest (`PhotoImport/Normalizer/ImagickPhotoNormalizer`, EXIF preserved for date/GPS matching).

The photo pipeline in `Criticalmass/PhotoImport/` deliberately mirrors the track pipeline in `Criticalmass/MassTrackImport/` (`PhotoImportCandidate`↔`TrackImportCandidate`, factory/decider/importer, HEIC→JPEG ↔ FIT→GPX). Both candidate entities are source-agnostic (`source`/`fileHash`/`originalName`).

Everything is confirmed on **one review page** at `/upload/review` (`UnifiedReviewController`): **photos are reviewed per whole gallery** (grouped by capture date via `UploadReviewAssembler`, never per single photo) — confirm to the suggested ride, reassign to another ride **on the same date**, or reject the whole gallery; tracks are confirmed/rejected or reassigned to a same-date ride. The old `/trackupload/bulk` (Dropzone) and `/trackupload/review` routes redirect here. Housekeeping: `criticalmass:photos:purge-import-candidates` (mirrors the track variant, #1387). Per-ride single uploads still exist: `TrackUploadController` (`/{city}/{ride}/addtrack`) and `PhotoUploadController` (`/{city}/{ride}/addphoto`).

**Frontend note:** the uploader is **Uppy** (`assets/controllers/unified_upload_controller.js`), no Compressor plugin so image EXIF survives. The `@uppy/*` packages are declared in `package.json`, but `package-lock.json` is **frozen** — `webpack`/`@babel/core` are not declared deps and survive only via the committed lock, so any re-resolution (`npm install`/`yarn install`) breaks the tree; use `npm ci`, and regenerate the lock deliberately when adding frontend deps. Frontend assets are **not** built in CI.

### Aktivitäten (private Aufzeichnungen, später caldera.cc)

Seit 12/2026 können Nutzer **alle** eigenen Aufzeichnungen ablegen, nicht nur die einer Critical Mass — als Ersatz für das, was Strava über seine API nicht mehr hergibt. Der Bereich soll später unter dem Namen **caldera.cc** laufen (selbe App, selbe Konten, zweite Adresse mit eigenem Rahmen; Entscheidung des Nutzers vom 16.12.2026). **Vorerst nur für Konten mit `ROLE_ACTIVITIES`** (`bin/console criticalmass:user:role <konto> ROLE_ACTIVITIES`).

- **`Activity` ist eine eigene Tabelle und bewusst kein Track ohne Tour.** Aktivitäten beginnen an der Haustür. Alles, was Tracks liest (Statistik, API, Stadtseiten, Timeline, Datenexport), kennt die Tabelle nicht — so kann nichts durchsickern. Wer hier etwas „wiederverwendet“ und Aktivitäten in `track` schreibt, macht sie öffentlich.
- **Nur der Besitzer sieht eine Aktivität**, auch Admins nicht; fremde Nummern ergeben 404 (`ActivityController`, `/aktivitaeten`, `/aktivitaeten/{id}`).
- **Import:** `ActivityImporter` (`Criticalmass/Activity/`) nimmt GPX, FIT, TCX, auch `.gz` (`TrackFileNormalizer`), rechnet die Kennzahlen mit dem `TrackAnalyzer` und schreibt sie fertig in die Zeile — Listen, Summen und später Kalender brauchen die Datei nicht. Dieselbe Datei (SHA-1 des Originals je Nutzer) wird nur einmal angenommen. Der Importer flusht nicht.
- **Dateien** liegen gepackt als `var/activities/<user>/<hh>/<hash>.gpx.gz` (`ActivityFileStorage`, Flysystem `flysystem_activity`), **außerhalb des Web-Verzeichnisses**. `var/activities` ist kein Cache: bei Deploy und Serverumzug mitnehmen, nie mit `var/` aufräumen.
- **Strava-Export einlesen:** `bin/console criticalmass:activities:import-strava-export <konto> <verzeichnis> [--timezone=Europe/Berlin] [--limit=N] [--dry-run]` liest den entpackten Kontoexport (`activities.csv` + `activities/`). Wiederholbar, ein abgebrochener Lauf setzt fort. `StravaExportReader` verlässt sich auf die Reihenfolge der ersten Spalten (Nummer, Datum, Name, Art) und erkennt die Dateispalte am Inhalt — Strava übersetzt die Spaltenköpfe in die Kontosprache. Zeilen ohne Datei (Krafttraining, von Hand eingetragen) werden gezählt und ausgelassen.
- **Zeit:** `startedAt` ist UTC, `timezone` nennt die Zone, in der der Tag zählt. Der Jahresfilter der Liste schneidet vorerst an UTC-Jahresgrenzen.
- **Kalender:** `/aktivitaeten/kalender/{jahr}` (Monatskacheln, Balken je Tag und Woche) und `/aktivitaeten/kalender/{jahr}/{monat}` (Wochenraster). `ActivityCalendarBuilder` ordnet nach dem **Ortstag** der Aktivität, nicht nach dem UTC-Tag, und lädt deshalb mit einem Tag Rand. Balken sind reines CSS, kein Skript.
- **Noch nicht gebaut:** Feed mit Kartenbildern, eigene Heatmap, Leistungskurve, Fitness/Form, Upload im Browser, Löschen/Bearbeiten, Aufnahme in den Datenexport (`/profile/export`), der Rahmen für caldera.cc.

### Ride generation from city cycles

Rides are not entered by hand — they are generated from `CityCycle` recurrence patterns by
the **separate `ride-generator` app** (`POST /api/preview`, URL in
`CRITICALMASS_RIDE_GENERATOR_URL`). The generated period runs out every few months and has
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

Die App kennt **kein Passwort** — `User::getPassword()` gibt fest `''` zurück, es gibt kein
Passwortfeld in der Datenbank. Angemeldet wird über **Magic Link** (`login_link`, Konten
entstehen dabei implizit in `LoginController::createNewUser()`, einen `/register`-Endpunkt
gibt es nicht), über **OAuth** (Facebook/Strava, HWIOAuthBundle) oder über einen
**Passkey**.

**Der Anmeldelink per Mail bleibt für jedes Konto verfügbar.** Passkeys kommen additiv
dazu, sie ersetzen den Rückfallweg nicht — ein Opt-out („Konten mit genug Passkeys dürfen
den Mail-Login abschalten") ist ausdrücklich **nicht** gewollt und soll auch nicht
vorgeschlagen werden. Die bewusst akzeptierte Folge: Die Sicherheitsuntergrenze eines
Kontos ist dauerhaft die Mailbox. Der Gegenwert ist, dass niemand sich aussperren kann.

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
  `ROLE_USER` auf `/passkey/register`. **Keins von beidem lockern**, sonst kann sich jeder
  einen Passkey auf ein fremdes Konto legen.
- Die Anmeldung läuft per `fetch()`, eine Server-Umleitung käme nie im Fenster an.
  `PasskeyLoginSuccessHandler` antwortet deshalb mit `redirectUrl` (dem Target Path der
  Firewall), und „Eingeloggt bleiben“ reist als `?_remember_me=1` in der URL mit —
  Symfonys Remember-me liest keinen JSON-Body. Der Stimulus-Controller liest dafür die
  Checkbox des Mail-Formulars (`data-passkey-remember-me-field-value`).
- Der **User-Handle** ist `User::$webauthnUserHandle` (UUID, lazy erzeugt), bewusst **nicht**
  die E-Mail: die lässt sich im Profil ohne Re-Verifikation ändern, und mit ihr als Handle
  wären danach alle Passkeys des Kontos tot.
- `App\Entity\WebauthnCredential` erbt von der Mapped Superclass `Webauthn\CredentialRecord`,
  deren XML-Zuordnung aus dem Bundle als eigenes Doctrine-Mapping eingebunden ist. Die
  Credential-ID liegt **base64-kodiert** in der Datenbank (`findOneByCredentialId()` muss
  selbst kodieren) und ist ein `LONGTEXT`, ihr UNIQUE-Index braucht deshalb eine
  Präfixlänge.
- `WebauthnCredentialVoter` hat bewusst **keine `ROLE_ADMIN`-Ausnahme**, anders als
  `TrackVoter`/`PhotoVoter`: Wer fremde Passkeys löschen könnte, sperrt Nutzer aus ihren
  Konten aus.

### Frontend (`assets/`)

Single Webpack Encore entry point (`assets/app.js`). Stimulus controllers in `assets/controllers/` — maps (Leaflet + MapLibre GL), charts (Chart.js), datatables, search, geocoding, ride date checking.

`passkey_controller.js` ist bewusst **ohne** `@simplewebauthn/browser` geschrieben: Die
base64url-Umrechnung können die Browser über `parseCreationOptionsFromJSON()` / `toJSON()`
inzwischen selbst, und eine neue Frontend-Dependency würde die eingefrorene
`package-lock.json` neu auflösen (siehe Frontend note oben). Die Conditional UI hängt an
`autocomplete="username webauthn"` in `LoginType` und ist über
`data-passkey-conditional-value` nur auf der Login-Seite aktiv.

### Tests (`tests/`)

Mirror `src/` structure. Controller tests extend `AbstractControllerTestCase`. Domain tests cover entities, serializers, validators, ride namer, geo, participation, statistics, etc. PHPUnit 11, `APP_ENV=test`.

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
