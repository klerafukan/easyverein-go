# Easyverein Go

Easyverein Go ist ein WordPress-Plugin, das Mitglieder-, Gruppen-, Contact-Details- und Custom-Field-Daten aus der EasyVerein-API (v3.0) lokal in eigene Datenbanktabellen (`wp_evg_*`) spiegelt. Eingeloggte WordPress-Benutzer erhalten über einen Shortcode eine filterbare, sortierbare und exportierbare Mitgliedertabelle im Frontend. Der Admin-Bereich bietet vollständige Sync-Steuerung mit Fortschrittsbalken, Stop-Button und integriertem Log-Viewer.

---

## Voraussetzungen

| Komponente | Mindestversion |
|---|---|
| WordPress | 5.8 |
| PHP | 7.4 |
| EasyVerein | Account mit API-Key (v3.0) |

---

## Funktionsumfang

### API-Sync mit EasyVerein

Alle Stamm- und Zuordnungsdaten werden in sechs aufeinanderfolgenden Phasen heruntergeladen und lokal gespeichert:

1. `groups` – Gruppen-Definitionen
2. `custom_fields` – Custom-Field-Definitionen
3. `members_list` – Mitgliederliste (Basisdaten)
4. `details` – Detaildaten pro Mitglied (Contact-Details, Adresse usw.)
5. `member_cf` – Custom-Field-Werte pro Mitglied
6. `member_groups` – Gruppen-Zuordnungen pro Mitglied

Der Voll-Sync fragt **pro Mitglied** ab (~3 Aufrufe je Mitglied, ca. eine Stunde). Alle API-Aufrufe laufen über `evg_http_get()` mit zentraler Drosselung auf 90 Anfragen/Minute (Option `evg_api_requests_per_minute`, max. 100 = Limit der easyVerein-API). Bei HTTP 429 wird die von der API genannte Wartezeit abgewartet; bleibt es bei 429, versucht der Voll-Sync dasselbe Mitglied im nächsten Tick erneut, statt es zu überspringen. Die WP-Option `evg_last_sync_completed` wird nach jedem abgeschlossenen Lauf aktualisiert.

**Sync-Modi im Admin:**

- **Komplett synchronisieren** – vollständiger Lauf in die Live-Tabellen mit Fortschrittsbalken und Tick-by-Tick-Log; leert die Tabellen zu Beginn, jederzeit per Stop-Button abbrechbar
- **Nur Änderungen holen (Delta)** – Delta-Sync in die Live-Tabellen, 1–2 Minuten, ohne Unterbrechung
- **Quick-10-Test** – verarbeitet nur 10 Mitglieder, schreibt in das Nightly-Präfix, ohne Produktivdaten zu berühren
- **Stündlicher Delta-Sync** – WP-Cron `evg_delta_sync` jeweils zur halben Stunde (Checkbox, Standard an); fällt bei hoher Serverlast aus (1-Minuten-Load > 75 % der CPU-Kerne, Filter `evg_delta_max_load`)
- **Laufübersicht** im Sync-Kasten: letzter Komplett-Sync, letzter/nächster Delta-Sync und die letzten Einträge aus `delta-YYYYMM.log`
- **Nächtlicher Sync** – täglich ca. 03:00 Uhr (WP-Cron und/oder System-Cron `bin/nightly-sync.sh`); Modus einstellbar: **Delta** (Standard) oder **Voll** in die Nightly-Tabellen
- **Nightly-Sync manuell simulieren** – vollständiger Lauf in die Spiegel-Tabellen direkt aus dem Admin heraus

### Delta-Sync

Der Delta-Sync aktualisiert die Live-Tabellen (Präfix aus „Tabellen-Präfix (manuell)“, Standard `evg`) ohne sie vorher zu leeren und nutzt die Sammel-Endpunkte der API v3.0:

- geänderte Mitglieder, Kontaktdaten und Custom-Field-Werte über `updated_at__gte` (Kontaktdaten nur mit den benötigten Feldern, keine Bankdaten)
- schlanke ID-Listen (`query={id,…}`) für gelöschte Mitglieder, Gruppen-Zuordnungen und entfernte Custom-Field-Werte

Ein Lauf braucht rund 85 API-Aufrufe (ca. 1 Minute bei 90 Anfragen/Minute). Ausgangspunkt ist der Start des letzten erfolgreichen Delta-Laufs bzw. vollständigen Syncs (Option `evg_delta_since_<präfix>`, 10 Minuten Überlappung). Schlägt ein Schritt fehl oder liefert die API unplausibel wenige Datensätze, bricht der Lauf ohne Löschungen ab und wiederholt beim nächsten Mal denselben Zeitraum. Läuft gerade ein voller Sync in dieselben Tabellen, wird der Delta-Lauf übersprungen. Protokoll: `wp-content/easyverein-debug/delta-YYYYMM.log`.

### Automatische API-Token-Erneuerung

EasyVerein-API-Tokens sind 30 Tage gültig. Das Plugin erkennt den `tokenRefreshNeeded`-Response-Header und ruft automatisch `GET /api/v3.0/refresh-token` auf. Der erneuerte Token wird sofort gespeichert. Bei Erfolg und bei Fehler wird eine Benachrichtigungs-E-Mail an die hinterlegte Adresse gesendet. Im Admin-Bereich wird das Token-Alter farbcodiert angezeigt (grün / gelb / rot).

### Frontend-Tabelle für Mitglieder

Der Shortcode `[easyverein_table]` rendert synchronisierte Mitglieder als sortierbare, paginierte Tabelle (100 Einträge/Seite) mit:

- **Live-Suche** über alle sichtbaren Spalten
- **Gruppenfilter** – gefiltert nach der benutzerbezogenen Gruppenfreigabe
- **Custom-Field-Filter** – nur freigeschaltete Feld/Wert-Kombinationen werden angeboten
- **CSV-Export** des aktuell gefilterten Ergebnisses
- **Datenstand** – letzter Sync-Zeitstempel in Berliner Zeit, über der Tabelle angezeigt
- Responsives Kartenlayout auf kleinen Viewports
- Sichtbarkeit beschränkt auf eingeloggte WordPress-Benutzer

### Frontend-Kalender für Termine

Der Shortcode `[evg_calendar]` rendert einen interaktiven Monats-Kalender aus den synchronisierten EasyVerein-Terminen:

- **Read-Only** – Gäste sehen öffentliche Termine, angemeldete Mitglieder zusätzlich die für sie freigegebenen (siehe *Termin-Sync und Sichtbarkeit*)
- **Monat-Navigation** mit Prev/Next-Tasten
- **Zwei Ansichten:** Monat (Raster) und Liste; bei schmalem Container (Handy) startet die Liste. Die Wahl merkt sich der Browser.
- **Badges** pro Kalender (Farbe aus EasyVerein) blenden Kalender ein/aus; die Auswahl merkt sich der Browser
- **Farbige Event-Punkte** pro Tag, **mehrtägige Termine** als Balken über alle ihre Tage
- **Abgesagte Termine** bleiben sichtbar (Ring statt Punkt, durchgestrichen, Hinweis im Modal)
- **Tages-Popup** beim Klick auf einen Tag mit Terminen (Zeit + Termin-Name)
- **Detail-Modal** beim Klick auf einen Termin (Titel, Kalender, Uhrzeit, Ort, Beschreibung)
- Responsiv (mobile-gerecht), kein Login erforderlich

### Termin-Sync und Sichtbarkeit

Der Termin-Sync läuft alle 15 Minuten per WP-Cron und holt Kalender, Orte und **alle** Termine (30 Tage zurück bis 12 Monate voraus, ohne Raumreservierungen) – rund 9 API-Aufrufe pro Lauf. Termine, die easyVerein nicht mehr liefert, werden entfernt. Ein Delta über `updated_at` lohnt hier nicht, weil gelöschte Termine nur über die vollständige Liste erkennbar sind.

Wer welchen Termin sieht (Website-Kalender und App-Endpunkt `/events` gleichermaßen, `EVG_Events_Sync::visibility_sql()`):

| Termin | Sichtbar für |
|---|---|
| in easyVerein **öffentlich** | alle, auch Gäste |
| Kalender hat in easyVerein **„Sichtbar für Gruppen“** gesetzt | angemeldete Mitglieder in einer dieser Gruppen |
| sonst (nicht öffentlich, Kalender ohne Gruppen oder kein Kalender) | alle angemeldeten Mitglieder |
| alles | Administratoren |

„Angemeldetes Mitglied“ heißt: WP-Benutzer mit `evg_member_id` (Login über „Mein Verein“). Die Gruppen werden bei jedem Aufruf aus den synchronisierten Mitgliedsdaten gelesen, Änderungen in easyVerein greifen also nach dem nächsten Delta-Sync.

Im Backend (Manueller Sync) zeigt die Lauf-Übersicht den letzten Termin-Sync; „Termine jetzt holen“ startet ihn sofort. Läufe mit Fehlern, Änderungen oder manuellem Start landen in `wp-content/easyverein-debug/termine-JJJJMM.log`. Per CLI: `wp eval 'EVG_Plugin::get_instance()->run_events_sync_cli();'`.
- AJAX-basiertes Laden pro Monat mit clientseitigem Cache (kein erneutes Laden beim Navigieren)

### Benutzerbezogene Gruppenfreigabe

Admins legen im WordPress-Benutzerprofil fest, ob ein User alle EasyVerein-Gruppen oder nur eine definierte Teilmenge sieht. Die Einstellung wirkt sich auf den Gruppenfilter und die angezeigte Datenmenge im Frontend aus.

### Custom-Field-Filter pro Benutzer

Im WordPress-Benutzerprofil lassen sich alle synchronisierten Feld/Wert-Kombinationen freischalten. Die Auswahl bestimmt, welche Merkmalsfilter im Frontend für diesen User sichtbar und aktiv sind.

### Übungsleiter: Trainings und Abrechnungen

Übungsleiter erfassen in der App Trainings mit Anwesenheit und reichen sie quartalsweise je Abteilung ein; Abteilungsleiter genehmigen, der Kassier zahlt im Backend aus (Menü **Übungsleiter**). Details, Einrichtung und API: [TRAININGS.md](TRAININGS.md).

### Admin-Oberfläche

- Konfigurierbare API-Parameter (URL, Key) und Sync-Limits (Rate, Calls pro Tick, Seitenlimit)
- Separate Tabellen-Präfixe für manuellen und nächtlichen Sync
- Optionale E-Mail-Adresse für das Nachtlauf-Protokoll
- Debug-Modus schreibt API-Protokolle nach `wp-content/easyverein-debug/`
- **Nightly-Log-Viewer** direkt im Admin (liest `nightly-YYYYMMDD-HHMMSS.log`-Dateien)
- **Versionsnummer** als fester Eintrag in der WordPress-Admin-Bar (`EVG X.X.X`)

---

## Installation & Setup

1. Plugin-Ordner nach `wp-content/plugins/easyverein-go` kopieren oder das Repository dort klonen.
2. Plugin im WordPress-Backend unter **Plugins** aktivieren. Das Datenbankschema (`wp_evg_*`-Tabellen) wird automatisch via `dbDelta()` angelegt.
3. Unter **Einstellungen → Easyverein Go** den EasyVerein-API-Key sowie optional weitere Parameter (Rate-Limit, Seitenlimit, Tabellen-Präfixe, Log-E-Mail) eintragen und speichern.
4. Erstsync über **„Jetzt synchronisieren"** starten oder den nächtlichen Sync per Checkbox aktivieren.
5. Shortcode `[easyverein_table]` in eine Seite oder einen Beitrag einfügen – nur eingeloggte Nutzer sehen die Tabelle.
6. Optional: Im jeweiligen WordPress-Benutzerprofil Gruppenfreigabe und Custom-Field-Filter konfigurieren.

---

## Shortcode-Referenz

```
[easyverein_table]
[easyverein_table columns="first_name,family_name,email_private,phone,groups"]
```

### Parameter

| Parameter | Typ | Standard | Beschreibung |
|---|---|---|---|
| `columns` | string | *(Standardspalten aus `EVG_Frontend::DEFAULT_COLUMNS`)* | Kommagetrennte Liste der anzuzeigenden Spalten-Keys |

### Verfügbare Spalten-Keys

| Key | Bezeichnung |
|---|---|
| `full_name` | Name (Vor- und Nachname kombiniert) |
| `first_name` | Vorname |
| `family_name` | Nachname |
| `email_private` | E-Mail-Adresse |
| `date_of_birth` | Geburtsdatum |
| `age` | Alter |
| `birth_year` | Jahrgang |
| `gender` | Geschlecht |
| `phone` | Telefon |
| `zip` | Postleitzahl |
| `city` | Ort |
| `street` | Straße |
| `address_suffix` | Adresszusatz |
| `group_name` | Gruppe (erste/primäre Gruppe) |
| `groups` | Alle Gruppen (kommasepariert) |
| `custom_fields` | Merkmale (Custom Fields) |
| `member_number` | Mitgliedsnummer |
| `contact_details` | Kontakt-Details |
| `updated_at` | Stand (letztes Datenbank-Update) |

Wird `columns` weggelassen, werden die in `EVG_Frontend::DEFAULT_COLUMNS` hinterlegten Standardspalten verwendet.

---

## Kalender-Shortcode

```
[evg_calendar]
[evg_calendar title="Vereinstermine"]
[evg_calendar calendars="12,34"]
```

### Parameter

| Parameter | Typ | Standard | Beschreibung |
|---|---|---|---|
| `title` | string | *(leer)* | Überschrift über dem Kalender |
| `calendars` | string | *(alle)* | Kommagetrennte Kalender-IDs (aus EasyVerein) zur Filterung |
| `compact` | int | `0` | `1` = kompakte Monatsansicht ohne Rahmen (Footer) |
| `more` | string | *(leer)* | URL für den Link „Alle Termine →“ unter dem Kalender |
| `more_label` | string | `Alle Termine` | Linktext |

### Beispiele

```
[evg_calendar title="Termine im Mai"]
[evg_calendar calendars="5,12"]
[evg_calendar compact="1" more="/kalender/"]
```

`compact="1"` ergibt eine kleine, transparente Monatsansicht (erbt die Textfarbe, z. B. für den dunklen Footer); `more` setzt darunter den Link „Alle Termine →“ (`more_label` ändert den Text). Für Widget-Bereiche gibt es das Widget **„Termine (easyVerein)“** mit denselben Einstellungen – es ersetzt das WordPress-Kalender-Widget, das nur Beiträge zeigt.

Der Kalender kann auf beliebigen Seiten und Beiträgen eingebettet werden. Er benötigt keinen eingeloggten Benutzer; angemeldete Mitglieder sehen zusätzlich ihre freigegebenen Termine.

---

## WP-Cron & CLI

Der nächtliche Sync läuft als täglich geplantes WP-Cron-Event (`evg_nightly_sync`) um ca. 03:00 Uhr, sofern in den Einstellungen aktiviert.

**WP-CLI-Befehle:**

```bash
# Nightly-Sync sofort manuell auslösen
wp cron event run evg_nightly_sync

# Geplante Events prüfen
wp cron event list | grep evg_nightly_sync

# Delta-Sync sofort ausführen (ohne HTTP-Zeitlimit)
wp eval 'EVG_Plugin::get_instance()->run_delta_sync_cli();'
```

Über **Einstellungen → Easyverein Go → Tabellen-Präfix (nächtlich)** lässt sich steuern, ob der Cron-Lauf in Spiegel-Tabellen (`evg_nightly_*`) oder direkt in die produktiven Tabellen (`evg_*`) schreibt.

---

## Deployment (GitHub Actions)

Bei jedem Push auf `main` läuft der CI/CD-Workflow automatisch in zwei Schritten:

1. **Version-Bump** – Die Patch-Version in `easyverein-go.php` und `README.md` wird inkrementiert und als Commit zurück in den Branch geschrieben.
2. **rsync-Deploy** – Plugin-Dateien werden per SSH auf die **Testseite** (staging.tv-miesbach.de) übertragen.

Live (tv-miesbach.de) wird nur manuell deployt: GitHub → Actions → „Deploy to WordPress“ → „Run workflow“ → Ziel `live`. Dabei wird die Version nicht erhöht; live erhält exakt den Stand der Testseite.

Folgende GitHub-Secrets müssen im Repository hinterlegt sein:

| Secret | Beschreibung |
|---|---|
| `SSH_KEY` | Privater SSH-Schlüssel für den Deploy-User |
| `SSH_HOST` | Hostname / IP des Zielservers |
| `SSH_USER` | SSH-Benutzername |
| `SSH_PORT` | SSH-Port (Standard: 22) |
| `REMOTE_PATH` | Plugin-Verzeichnis der Live-Seite |
| `REMOTE_PATH_TEST` | Plugin-Verzeichnis der Testseite |

---

## Entwicklung

Gruppenanträge, mobile Freigaben und die Push-Warteschlange sind in
[GROUP_REQUESTS.md](GROUP_REQUESTS.md) dokumentiert, Trainings und Abrechnungen in
[TRAININGS.md](TRAININGS.md).

- **Kein Build-Schritt erforderlich** – alle Dateien sind reines PHP/JS/CSS nach WordPress-Coding-Standards.
- Einstiegspunkt ist `easyverein-go.php`; Klassen liegen unter `includes/`.
- Das Datenbankschema wird beim Plugin-Aktivieren via `dbDelta()` angelegt und bei Updates automatisch migriert.
- Debug-Logs werden ausschließlich bei aktiviertem Debug-Modus unter `wp-content/easyverein-debug/` geschrieben – **niemals dauerhaft in der Produktion aktivieren**.
- Nach Änderungen an der Sync-Logik stets einen vollständigen Lauf (inkl. Custom-Fields) durchführen und den Datenstand im Frontend prüfen.
- Git-Repository: `https://github.com/klerafukan/easyverein-go` – Haupt-Branch: `main`

---

Plugin-Version: **3.3.31**
