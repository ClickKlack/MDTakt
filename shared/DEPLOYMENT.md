# DEPLOYMENT.md — MD-Takt in Betrieb nehmen

> **Stand: 19.08.2026.** Checkliste für den Live-Betrieb von **Engine** (Server) und **Collector** (NAS).
> Deckt ROADMAP **I-10** (Deployment-Checkliste) ab. Viewer und Matching sind dafür **nicht** nötig.

---

## Warum jetzt schon live gehen?

Der GTFS-Feed ist ein **rollierendes Zeitfenster** (aktuell 23 Tage) und wird **wöchentlich** aktualisiert.
Der Import **ersetzt** den Bestand. Ein vollständiger Fahrplan mit allen Änderungen — Baustellen,
Ersatzverkehre, Fahrplanwechsel — entsteht deshalb **nur durch Beobachtung über viele Wochen**.

**Jede nicht importierte Woche ist endgültig verloren.** Das ist der einzige Teil des Projekts, der sich
nicht nachholen lässt: Sichtungen, Matching und Viewer können jederzeit später entstehen, Fahrplan-Historie
nicht. Deshalb lohnt der Live-Betrieb, sobald Backup und Archiv stehen — unabhängig vom Rest des Systems.

---

> **Konvention:** Dieses Dokument beschreibt das Vorgehen, **nicht die konkrete Umgebung.**
> Hostnamen, IP-Adressen, Verzeichnispfade, Anbieter und Anschlussarten gehören nicht ins
> Repository — sie stehen in den `.env`-Dateien (gitignored) und in der Betriebsdokumentation
> außerhalb dieses Repos. Platzhalter wie `<COLLECTOR_VERZEICHNIS>` sind entsprechend zu ersetzen.

## 1. Voraussetzungen

| | Version / Anmerkung |
|---|---|
| PHP | 8.3+ (Engine und Collector) |
| PostgreSQL | 14+ |
| Composer | 2.x |
| Node | nur für den Admin-Build (`npm run build`), nicht zur Laufzeit |
| Speicherplatz Archiv | ~260 MB je Lauf → **~13 GB/Jahr** bei wöchentlichem Takt |

---

### 1a. Composer löst gegen die *lokale* PHP-Version auf

`composer update` wählt Paketversionen passend zu dem PHP, das auf dem ausführenden Rechner
läuft — nicht zu dem des Zielsystems. Ist der Entwicklungsrechner neuer als der Server, landen
Pakete in der `composer.lock`, die dort nicht installierbar sind. Das fällt erst beim Deployment
auf, mitten im `composer install` auf dem Server.

Beide PHP-Projekte legen die Zielplattform deshalb in `composer.json` fest:

| Projekt | `config.platform.php` | Warum dieser Wert |
|---|---|---|
| `engine` | `8.4.24` | PHP-Version des Hosting-Pakets, gemessen am 19.08.2026 |
| `collector` | `8.4.0` | läuft im Container auf `php:8.4-cli-alpine` — ein **gleitender** Tag; der Rebuild kann jeden Patchstand der 8.4er-Linie ziehen, also gilt der Branch-Boden |

Damit löst `composer update` überall so auf, wie das Zielsystem es installieren kann. Der Wert ist
eine reine Auflösungsvorgabe — lokal darf ruhig ein neueres PHP laufen.

**Der Pin ist eine Untergrenze, kein Sollwert.** Er muss dem Server nicht patchgenau folgen: Ein
Host, der inzwischen neuer ist als der Pin, installiert die aufgelösten Pakete problemlos. Der
Preflight meldete am 21.09.2026 bereits `8.4.25`, während der Pin auf `8.4.24` steht — das ist die
unbedenkliche Richtung. Nachziehen lohnt erst beim Sprung auf eine neue Minor-Version, sonst
bleiben Pakete unnötig alt.

Die tatsächliche Version zeigt `ssh <ziel> 'php -v'` oder der Preflight von `deploy.sh`; ob eine
Lockfile zu einer Version passt, beantwortet `composer why-not php <version>`.

> Sauberer wäre beim Collector ein exakter Patch-Tag im `Dockerfile` statt `php:8.4-cli-alpine`.
> Dann wäre der Rebuild reproduzierbar und der Pin könnte dem Image exakt folgen.

---

## 2. Engine

```bash
cd engine
composer install --no-dev --optimize-autoloader
cp .env.example .env
php artisan key:generate
```

`.env` anpassen:

| Variable | Wert | Warum |
|---|---|---|
| `APP_ENV` | `production` | |
| `APP_DEBUG` | `false` | sonst Stacktraces nach außen |
| `APP_TIMEZONE` / `DB_TIMEZONE` | `UTC` | Projektregel: intern UTC, Formatierung nur im Frontend |
| `SESSION_DRIVER` | `file` | **Stolperfalle:** Der Migrations-Satz enthält keine `sessions`-Tabelle. Mit `database` schlägt jeder Aufruf von `/` fehl |
| `CACHE_STORE` | `file` | **Gleiche Stolperfalle:** keine `cache`-Tabelle im Migrations-Satz. Das Rate-Limit der Collector-Endpunkte liegt im Cache — mit `database` scheitert jeder Import-Request |
| `DB_*` | Zugangsdaten | |
| `COLLECTOR_API_TOKEN` | langes Zufallstoken | muss identisch zum Collector sein |
| `ADMIN_EMAIL` / `ADMIN_PASSWORD` | Admin-Zugang | wird einmalig geseedet |

```bash
php artisan migrate --force
php artisan db:seed --class=AdminSeeder --force
php artisan config:cache && php artisan route:cache
```

Webserver auf `engine/public` zeigen lassen, HTTPS terminieren. Health-Check: `GET /up`.

**Admin-Frontend** (optional, aber empfohlen — sonst ist der Import-Stand nur per API einsehbar):

```bash
cd admin && npm ci && npm run build   # Ergebnis: admin/dist/ statisch ausliefern
```

---

## 2b. Absicherung der Import-Endpunkte

Die Collector-Endpunkte (`/api/v1/collector/*`) sind durch **einen statischen Bearer-Token**
geschützt — `COLLECTOR_API_TOKEN`, identisch in Engine und Collector. Fehlt der Token in der
Engine-Konfiguration, ist der Endpunkt gesperrt (Fail-Closed), nicht offen.

Der Token ist damit die einzige echte Verteidigung. Erzeuge ihn mit echter Entropie:

```bash
openssl rand -base64 32
```

Zusätzlich greift ein **Rate-Limit von 120 Requests/Minute je IP** vor der Token-Prüfung, damit
eine Flut weder Token-Vergleiche noch gzip-Dekompression auslöst. Ein realer Lauf sendet rund
19 Requests (Start, ~17 stop_times-Chunks bei ~164.000 MVB-Zeilen, Abschluss) und das wöchentlich —
der Puffer ist bewusst groß, weil ein am Limit gescheiterter Lauf eine unwiederbringliche Woche kostet.

**Bewusst nicht umgesetzt:** eine IP-Allowlist. Sie setzt eine feste Absender-IP voraus; ist die
nicht garantiert, sperrt eine veraltete Allowlist genau den Lauf aus, der sich nicht nachholen
lässt. Das Risiko der Maßnahme wäre größer als das Risiko, gegen das sie schützt.

Die Verbindungsrichtung hilft dabei: Der Collector ist **Client** und verbindet ausgehend zur
Engine. Auf der Collector-Seite muss deshalb kein Port erreichbar sein.

---

## 3. Collector

Der Collector ist ein **einmalig laufender Batch-Job**, kein Dienst: Er lädt den Feed, schickt ihn
an die Engine und beendet sich. Empfohlen wird deshalb ein **ephemerer Container** — er startet je
Lauf und wird danach verworfen. Ein dauerhaft laufender Container mit interner Cron würde 7 Tage
für 4 Minuten Arbeit im Speicher stehen, bräuchte eigene Log-Rotation und müsste Neustarts
überleben.

### 3a. Docker (empfohlen)

```bash
cd collector
cp .env.example .env          # ENGINE_BASE_URL, COLLECTOR_API_TOKEN, COLLECTOR_DATA eintragen
docker compose build
docker compose run --rm collector                              # regulärer Lauf
docker compose run --rm collector collector:import-gtfs --force # Import erzwingen
```

**Was persistent bleiben muss.** Der Container hält nichts; alles Veränderliche liegt im Volume
unter `/data`:

| Pfad | Ohne ihn passiert |
|---|---|
| `/data/archive` | Die GTFS-ZIPs fehlen — Fahrplan-Inhalte vergangener Wochen sind unwiederbringlich verloren |
| `/data/state` | Jeder Lauf importiert erneut, statt unveränderte Feeds zu überspringen |
| `/data/logs` | Keine Nachvollziehbarkeit bei Fehlern |

Das Zielverzeichnis wird über `COLLECTOR_DATA` gesetzt. Schreibt der Container als `root`, gehören
die Dateien danach root — auf einem NAS meist unerwünscht; dann `COLLECTOR_UID`/`COLLECTOR_GID`
auf den eigenen Nutzer setzen.

Das Image bringt PHP 8.4 und `ext-zip` mit; auf dem Host wird kein PHP gebraucht. **Auf dem
Zielsystem bauen** (`docker compose build`), damit die Architektur passt — ein auf einem
Entwicklungsrechner gebautes arm64-Image läuft nicht auf einem x86-NAS und umgekehrt.

**Aktualisieren.** `scripts/deploy-collector.sh` überträgt den Quellstand und erkennt, ob das
Image dazu noch passt:

```bash
cp scripts/deploy-collector.local.env.example scripts/deploy-collector.local.env  # einmalig

./scripts/deploy-collector.sh            # übertragen, bei Bedarf zum Rebuild auffordern
./scripts/deploy-collector.sh --build    # ohne Rückfrage neu bauen
./scripts/deploy-collector.sh --no-build # nur übertragen
./scripts/deploy-collector.sh --dry-run  # nur zeigen, was übertragen würde
```

Ob ein Rebuild nötig ist, entscheidet ein Hash über die Pfade, die tatsächlich ins Image gehen
(`Dockerfile`, `.dockerignore`, `composer.json`, `composer.lock`, `src/`, `bin/`). Er wird nach
jedem erfolgreichen Bau als `.build-stamp` im Zielverzeichnis hinterlegt und beim nächsten Deploy
verglichen. Eine Änderung an Dokumentation oder `docker-compose.yml` löst damit **keinen** Neubau
aus, eine Änderung am Quelltext dagegen schon. Der Stempel wird erst **nach** erfolgreichem Bau
geschrieben — ein gescheiterter Lauf gilt nicht als erledigt.

`.env` und `storage/` gehören dem Zielhost und werden nie überschrieben.

> **Kein rsync für den Transfer.** Auf Synology ist `/usr/bin/rsync` setuid root und verlangt beim
> Aufruf über SSH eine zusätzliche Authentifizierung — der Transfer bleibt an einer Passwortabfrage
> hängen, obwohl der SSH-Login per Schlüssel längst erfolgreich war. Das Skript nutzt deshalb `tar`
> über SSH; bei rund 300 KB Quelltext ist der Verzicht auf inkrementelle Übertragung belanglos.

### 3b. Ohne Docker

```bash
cd collector
composer install --no-dev --optimize-autoloader
cp .env.example .env
```

| Variable | Wert |
|---|---|
| `ENGINE_BASE_URL` | `https://…` der Engine |
| `COLLECTOR_API_TOKEN` | identisch zur Engine |
| `GTFS_AGENCY_FILTER` | `Magdeburger Verkehrsbetriebe` |
| `GTFS_ARCHIVE_PATH` | Pfad mit reichlich Platz; leer = `collector/storage/archive` |
| `COLLECTOR_LOG_PATH` | Pfad der rotierenden Logdatei; leer = `collector/storage/logs/` |
| `ENGINE_TIMEOUT_SECONDS` | `300` — je Chunk-Request; auf langsamer Leitung höher setzen |

Erster Lauf von Hand, um Token und Erreichbarkeit zu prüfen:

```bash
php bin/collector collector:import-gtfs
```

---

## 4. Cron (auf dem Collector-Host, nicht auf dem Engine-Server)

Der Import wird vom **Collector** ausgelöst; der Cron gehört deshalb auf dessen Rechner. Auf dem
Engine-Server ist dafür kein Cronjob nötig — die Konsolidierung läuft im Anschluss an den Import
innerhalb desselben Requests.

Die Quelle wird **wöchentlich** aktualisiert; der Feed erscheint samstags. Geplant sind deshalb
**zwei** Läufe: Sonntags holt der erste den neuen Stand, montags folgt ein zweiter als freier
Wiederholungsversuch. Der zweite kostet fast nichts — der Collector überspringt unveränderte Feeds
per ETag/sha256 und ist dann nach rund fünf Sekunden durch. Noch häufiger zu laufen bringt nichts.

Der zweite Termin ist kein Luxus: Ein einzelner Wochentermin hat keinen Puffer, und ein
ausgefallener Lauf kostet im ungünstigen Fall Fahrplan-Historie, die sich nicht nachholen lässt.

Für die Docker-Variante liegt `collector/run-import.sh` bereit — der Planer bekommt dann nur einen
Pfad statt einer Befehlszeile:

```cron
# GTFS-Import, sonntags 03:00 — holt den neuen Feed
0 3 * * 0 <COLLECTOR_VERZEICHNIS>/run-import.sh

# Wiederholungsversuch, montags 03:00 — überspringt, wenn der Sonntag erfolgreich war
0 3 * * 1 <COLLECTOR_VERZEICHNIS>/run-import.sh

# ohne Docker
0 3 * * 0,1 cd <COLLECTOR_VERZEICHNIS> && php bin/collector collector:import-gtfs >> <LOGPFAD>/cron.log 2>&1
```

Das Skript setzt Arbeitsverzeichnis und `docker`-Pfad selbst — beides ist in Planer-Umgebungen
unzuverlässig —, schreibt nach `storage/logs/cron.log` mit einfacher Rotation, verhindert per
`flock` überlappende Läufe und reicht den Exit-Code durch. Es prüft vorab, dass `.env` und die
`docker`-Binary vorhanden sind, damit ein Fehlstart als solcher erkennbar ist statt als
rätselhafter Compose-Fehler.

### Grafische Aufgabenplaner (z. B. Synology DSM)

| Feld | Wert |
|---|---|
| Benutzer | `root` |
| Zeitplan | wöchentlich, sonntags **und** montags 03:00 — zwei Aufgaben mit identischem Befehl |
| Befehl | `<COLLECTOR_VERZEICHNIS>/run-import.sh` |
| Benachrichtigung | E-Mail, **nur bei ungewöhnlicher Beendigung** |

> **Zur Benachrichtigung:** Der Container Manager von DSM meldet *jeden* Container-Stopp als
> „unerwartet beendet" — auch bei Exit-Code 0, denn ein einmalig laufender Container beendet sich
> naturgemäß. Eine Filterung je Container gibt es nicht. Die aussagekräftige Quelle ist deshalb der
> Aufgabenplaner selbst: Er kennt den Exit-Code und meldet nur echte Fehlschläge.

Der Exit-Code des Containers ist der des Imports — ein Aufgabenplaner, der Fehlschläge meldet,
erkennt einen misslungenen Lauf daran.

Ein ausgefallener Lauf ist **nicht** sofort kritisch: Bei 23 Tagen Fenster überlappen
aufeinanderfolgende Wochenstände um gut zwei Wochen, und der zweite Termin derselben Woche fängt
einen Einzelausfall ohnehin auf. Kritisch wird es erst, wenn **beide** Läufe einer Woche scheitern
und das in den Folgewochen so bleibt.

---

## 5. Backup — der wichtigste Punkt

Der GTFS-Feed ist jederzeit neu ladbar. **Das Konsolidat ist es nicht.** Es ist das einzige
unwiederbringliche Datum im System.

Dafür liegt `scripts/backup-db.sh` bereit. Es zieht den Dump **vom Collector-Host aus**, sodass
die Sicherung von vornherein außerhalb des Hostings liegt, prüft ihn anschließend und räumt alte
Stände auf.

```bash
cp scripts/backup.local.env.example scripts/backup.local.env   # Zugangsdaten eintragen
./scripts/backup-db.sh                # Dump + Prüfung + Aufräumen
./scripts/backup-db.sh --verify-only  # nur den letzten Dump prüfen
```

```cron
# Taeglich 04:00
0 4 * * * <PFAD>/backup-db.sh >> <LOGPFAD>/backup.log 2>&1
```

> **`pg_dump` muss mindestens so neu sein wie der Server** — ältere Clients verweigern den Dump.
> Das Skript ruft deshalb einen Client im Container auf (`postgres:17-alpine`) statt sich auf das
> zu verlassen, was auf dem Host zufällig installiert ist. Im konkreten Fall lagen dort 11 und 15
> vor, während der Server auf 17 läuft — beide hätten abgelehnt.

**Ein Dump, der sich nicht lesen lässt, ist kein Backup.** Das Skript prüft jeden Dump direkt nach
dem Schreiben mit `pg_restore -l` und bricht ab, wenn keine Tabellendaten enthalten sind. Ersetzt
aber nicht den gelegentlichen echten Restore-Test auf eine Wegwerf-Datenbank.

Ebenfalls sichern: **das Feed-Archiv** (`GTFS_ARCHIVE_PATH`). Solange FAHRPLANPERIODEN Phase C fehlt,
speichert die Datenbank nur, *dass* sich ein Fahrplan geändert hat — die Fahrten selbst liegen
ausschließlich in den archivierten ZIPs. Aus ihnen lässt sich das Konsolidat später rückwirkend aufbauen.

> Backup **vor** dem ersten produktiven Import einrichten, nicht danach.

---

## 6. Überwachung

Ein still gescheiterter Cron kostet eine Woche Fahrplan-Historie. Mindestens eines davon einrichten:

- **Manuell:** Admin-Ansicht „Imports" — Status, Zeiten, Counts, Fehlermeldung je Lauf.
- **Automatisch:** `GET /api/v1/admin/imports` (Sanctum) prüfen, ob der letzte Lauf `success` ist und
  jünger als 8 Tage. Bei `failed` oder Überalterung benachrichtigen.
- **Wrapper-Log:** `storage/logs/cron.log` auf dem Collector-Host — Start- und Endmarke, Dauer und
  Exit-Code je Lauf, dazu die gesamte Ausgabe des Containers. Die einzige Quelle, die auch
  Fehlschläge **vor** dem Containerstart zeigt.
- **Collector-Log:** `COLLECTOR_LOG_PATH`, 14 Tage Rotation.

Nach dem Import prüfen lässt sich der Konsolidierungsstand in der Admin-Ansicht „Versionen":
konsolidierter Zeitraum sowie gesicherte gegenüber offenen Grenzen.

> **Auf `running` achten, nicht nur auf `failed`.** Bricht die Verbindung während der
> `stop_times`-Übertragung ab, bleibt der Lauf dauerhaft im Status `running` — die Engine erfährt
> nie, dass der Client weg ist. Die Prüfregel „letzter Lauf ist `success` und jünger als 8 Tage"
> deckt beide Fälle ab; eine reine `failed`-Prüfung nicht.

> **Die Engine-Sicht allein hat eine Lücke.** Scheitert ein Lauf, **bevor** der Container startet —
> weil `.env` fehlt, die `docker`-Binary nicht gefunden wird oder der Aufruf keine Rechte auf den
> Docker-Socket hat —, erfährt die Engine davon nichts. In der Admin-Ansicht steht dann unverändert
> der letzte erfolgreiche Lauf, und die 8-Tage-Regel schlägt erst mit Verzögerung an. Solche
> Fehlschläge stehen **ausschließlich** im Wrapper-Log. Ein von Hand angestoßener Lauf meldet
> zudem gar nichts ins Postfach — die Benachrichtigung hängt am Aufgabenplaner, nicht am Skript.
>
> Harmloser, aber dieselbe Mechanik: Ein 304-Skip erreicht die Engine nie und legt dort keinen
> Datensatz an. Zwischen zwei echten Importen altert der jüngste Engine-Datensatz deshalb
> planmäßig um bis zu eine Woche — dafür ist die Grenze auf 8 Tage gesetzt und nicht enger.

### Zustand nach einem abgebrochenen Lauf

Getestet am 19.08.2026 (abgebrochene `stop_times`-Übertragung):

| | |
|---|---|
| `line_versions` / Intervalle | **unversehrt** — die Konsolidierung läuft erst im `finish` |
| `trips`, `calendar` | vollständig ersetzt (eigene Transaktion) |
| `stop_times` | **unvollständig** |
| `trip_signatures` | **leer** — mit den alten Trips kaskadiert gelöscht, mangels `finish` nicht neu gebaut |

Die Fahrplan-Historie übersteht einen Abbruch also, der Roh-Bestand nicht. Bis zum nächsten
erfolgreichen Lauf liefert die API unvollständige Fahrten.

### Wiederherstellung aus dem Archiv

Der nächste reguläre Lauf repariert den Zustand — schneller geht es ohne erneuten Download direkt
aus der archivierten ZIP:

```bash
php bin/collector collector:import-gtfs --zip=/pfad/zum/archiv/gtfs-2026-08-19-963faf95a7da.zip
```

Der Import-State bleibt dabei unangetastet, denn die ZIP kann ein älterer Archivstand sein — sonst
hielte der Collector ihn fälschlich für den zuletzt geladenen Feed. Derselbe Weg dient später der
**rückwirkenden Konsolidierung** aus dem Archiv (FAHRPLANPERIODEN Phase C).

---

## 7. Was der Live-Betrieb noch nicht kann

| | Status |
|---|---|
| GTFS-Import, Audit, Konsolidierung (Versionen/Intervalle) | ✅ produktiv nutzbar |
| Admin: Imports, Linien, Kalender, Versionen | ✅ |
| Fahrplan-**Inhalte** historisch (Phase C) | ✅ — Konsolidat trägt Halte, Fahrten und Haltzeiten dauerhaft; `GET /api/v1/trips` beantwortet jedes beobachtete Datum |
| Sichtungen, Matching, Umläufe (I-04 – I-06) | ⬜ |
| Öffentlicher Viewer (I-07/I-08) | ⬜ |
| Perioden-CRUD, Periodenwechsel-Vorschlag | ✅ — Admin „Perioden"; der erste Lauf legt weiterhin automatisch eine `bootstrap`-Periode an |

**Offene Entscheidung:** Subdomain-Zuschnitt (z. B. `api.` und `admin.strassenbahn-magdeburg.de`) — siehe
ROADMAP, offene Punkte.

---

## 7b. Deployment-Skript

`scripts/deploy.sh` überträgt Engine und Admin-Frontend. Umgebungsabhängige Werte liegen in
`scripts/deploy.local.env` (gitignored, Vorlage: `deploy.local.env.example`) — SSH-Ziel,
Serverpfad, PHP-Binary, API-URL.

```bash
cp scripts/deploy.local.env.example scripts/deploy.local.env   # einmalig, Werte eintragen

./scripts/deploy.sh preflight          # nur prüfen: SSH, PHP-Version, Zielverzeichnisse
./scripts/deploy.sh engine --dry-run   # zeigt, was übertragen würde
./scripts/deploy.sh engine             # Laravel-API
./scripts/deploy.sh admin              # Admin-Frontend
./scripts/deploy.sh all                # beides
```

**Was das Skript tut**

| Schritt | Anmerkung |
|---|---|
| `rsync` der Engine | **ohne** `.env`, `vendor/`, `storage/`, `tests/` — die drei erstgenannten bleiben auf dem Server unberührt |
| `composer install --no-dev` **auf dem Server** | statt `vendor/` zu übertragen — so passt es zur dortigen PHP-Plattform |
| `artisan key:generate --force` | nur wenn `APP_KEY` in der Server-`.env` noch leer ist |
| `artisan migrate --force` | |
| `artisan db:seed --class=AdminSeeder --force` | idempotent; die `.env` ist die Quelle der Wahrheit für den Single-Admin. Bei leeren `ADMIN_*`-Werten überspringt der Seeder sich selbst |
| `artisan schedule:consolidate` | schreibt das Konsolidat aus dem vorhandenen Roh-Bestand fort. **Nötig**, weil die öffentlichen Endpunkte per Vorgabe aus dem Konsolidat antworten: Nach einem Deployment, das die Konsolidat-Tabellen neu anlegt, sähen sie sonst bis zum nächsten Import leer aus. Idempotent; über die CLI greift kein `max_execution_time` |
| `artisan optimize` | Config-, Route- und View-Cache |
| Admin-Build | `VITE_API_BASE_URL` wird ins Bundle kompiliert, danach `rsync` von `dist/` |
| Abschlussprüfung | `/up` muss 200 liefern, `/.env` darf **nicht** abrufbar sein |

Das Skript bricht ab, wenn der Working Tree nicht sauber ist (`--allow-dirty` überstimmt das),
wenn die PHP-Version älter als 8.3 ist oder wenn auf dem Server keine `.env` liegt.

## 7b-bis. Einmalige Bereinigung nach dem Deployment (21.09.2026)

Mit den korrigierten Regeln zur Perioden-Erkennung (FAHRPLANPERIODEN §4.3, §10) entstehen zwei Arten von
Artefakten nicht mehr — **die Daten davor tragen sie aber weiter**: Beobachtungen vom halb gesehenen letzten
Fenstertag und Periodenwechsel-Vorschläge, die darauf oder auf einer Eintagsabweichung ruhen.

`schedule:repair-artifacts` räumt das nach. **Bewusst nicht im Deployment-Skript** — eine Bereinigung, die Daten
löscht, gehört nicht in einen Vorgang, der wöchentlich läuft.

```bash
php artisan schedule:repair-artifacts --dry-run    # erst ansehen, schreibt nichts
php artisan schedule:repair-artifacts              # dann anwenden
```

| Option | Bedeutung |
|---|---|
| `--dry-run` | führt den Lauf aus und verwirft ihn; der Bericht zeigt, was ein echter Lauf täte |
| `--day=JJJJ-MM-TT` | der halb beobachtete Tag. Vorgabe: letzter Tag des **aktuellen** Feed-Fensters. Ausdrücklich nötig, wenn seit dem fehlerhaften Lauf schon ein neuer Feed importiert wurde — der alte Fensterrand liegt dann im Inneren und ist von außen nicht mehr erkennbar |

Der Lauf ist idempotent; ein zweiter Aufruf meldet „Nichts zu tun". **Kurse und Anschlüsse sind nicht betroffen:**
Gelöscht wird nur eine Version, die danach keine Gültigkeit mehr trägt — an einer solchen hängt kein gepflegter
Tag. Im Dev-Bestand waren es 16 Versionen mit 1522 Fahrten und null Kurszuordnungen.

> Der naheliegende Alternativweg — Konsolidat aus dem Feed-Archiv neu aufbauen (§10) — **kostet die gesamte
> Kurspflege**: `course_trips` und `trip_links` hängen per `cascadeOnDelete` an `consolidated_trips` und damit an
> den Linien-Versionen. Dafür ist er hier der falsche Weg.

## 7b-ter. Einmalige Bereinigung: umbenannte Halte (01.12.2026)

Vor der Umbenennungs-Regel (FAHRPLANPERIODEN §5.1, 01.12.2026) legte der Import für jeden umbenannten Halt eine
zweite Identität auf denselben Koordinaten an. `stops:merge-renamed` führt jedes solche Paar zusammen: Haltezeiten,
Fahrt-Enden, Verknüpfungen und Namens-Historie wandern an die ältere Identität, die jüngere wird gelöscht.
**Bewusst nicht im Deployment-Skript** — wie §7b-bis.

```bash
php artisan stops:merge-renamed                                  # Kandidaten auflisten, schreibt nichts
php artisan stops:merge-renamed --stop=190 --stop=552 --dry-run  # gewählte Paare probeweise
php artisan stops:merge-renamed --stop=190 --stop=552            # dann anwenden
```

**Zusammengeführt wird nur, was per `--stop` genannt ist** (alte oder neue Halt-Id des Paars). Nicht jede Namensfolge
auf demselben Punkt ist zweifelsfrei eine Umbenennung — `IKEA SEV` → `IKEA` kann auch ein Ersatzhalt sein, der dem
regulären Halt weicht. Freigegeben am 01.12.2026: AMO/Steubenallee → AMO/Gruson-Gewächshäuser (190, 552) und
Halberst. Str./Leipz. Str. → Landgericht (116). Die übrigen Kandidaten sind offen.

Kandidat ist ein Paar mit verschiedenem Namen, Ankern höchstens 12 m auseinander (Steig-Schwelle — bei mehreren Steigen
hing der neue Name oft an einem Nachbar-Steig, z. B. Landgericht) und **nacheinander** gesehen; Halte, die gleichzeitig im Feed standen, bleiben
getrennt. Die Fahrt-Signatur enthält keine Halte — Versionen, Fingerprints, Kurse und Anschlüsse bleiben unberührt.
Automatische Haltestellen-Zuordnungen folgen dem neuen Namen, von Hand gesetzte bleiben; eine leer zurückbleibende
Haltestelle verschwindet, sofern kein Betriebshof an ihr hängt. Idempotent: Ein zusammengeführtes Paar taucht in der Kandidatenliste nicht mehr auf.

## 7c. Erstmalige Einrichtung der `.env` auf dem Server

Die `.env` enthält Geheimnisse und wird **nie** vom Skript übertragen. Einmalig von Hand:

1. **Datenbank anlegen** (bei Managed Hosting im Panel), Zugangsdaten notieren.
2. Vorlage aus `engine/.env.example` ableiten und ausfüllen — mindestens `APP_ENV=production`,
   `APP_DEBUG=false`, `APP_URL`, die `DB_*`-Werte, ein zufälliges `COLLECTOR_API_TOKEN`
   (`openssl rand -base64 32`) sowie `ADMIN_EMAIL`/`ADMIN_PASSWORD`.
3. Datei als `<engine-verzeichnis>/.env` hochladen.
4. Fertig — `APP_KEY` und der Admin-Zugang entstehen beim ersten `deploy.sh engine` automatisch.

> Der Seeder legt **keinen** Admin an, wenn `ADMIN_EMAIL` oder `ADMIN_PASSWORD` leer sind — er
> überspringt still mit einer Warnung, statt einen Zugang mit schwachem Passwort zu erzeugen.

Dasselbe `COLLECTOR_API_TOKEN` muss anschließend in die `.env` des Collectors.

## 8. Erster produktiver Lauf — Reihenfolge

1. Datenbank anlegen, `.env` einrichten (§ 7c), `key:generate`.
2. `./scripts/deploy.sh engine` — erzeugt `APP_KEY`, migriert und legt den Admin an.
3. `./scripts/deploy.sh admin`, Login prüfen.
4. Backup-Job einrichten und **testen** (Restore auf eine Wegwerf-DB).
5. Collector konfigurieren (`ENGINE_BASE_URL`, gleiches Token), **einmal von Hand** laufen lassen.
6. Prüfen: Admin „Imports" zeigt `success`, „Versionen" zeigt eine Periode mit Intervallen,
   und im Archivverzeichnis liegt eine ZIP.
7. Cron auf dem Collector-Host aktivieren.
