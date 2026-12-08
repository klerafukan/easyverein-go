# Termine aus der App anlegen

Die App legt Einzeltermine über WordPress an. EasyVerein bleibt führend:

1. `/event-creation-options` liefert die aktuell erlaubten Kalender, Vereinszeitzone und Datumsgrenze.
2. `POST /event-creations` validiert Daten und Rechte und speichert vor dem externen Aufruf einen Vorgang in `evg_event_writes`.
3. Der Server sendet einmalig `POST /api/v3.0/event`, liest den neuen Datensatz erneut und übernimmt erst diesen kanonischen Datensatz in `evg_events`.
4. App und Website lesen denselben Cache. Änderungen und Löschungen in EasyVerein werden weiterhin beim regelmäßigen vollständigen Terminabgleich übernommen.

Die App unterstützt Titel, Kalender, Beginn/Ende, Ganztag, Ortsname und Beschreibung. Sie übermittelt Vereins-Ortszeit; der Server ergänzt den korrekten Zeitzonenoffset. Bei Ganztag ist der letzte gewählte Tag eingeschlossen, das übertragene Ende ist die nächste Tagesgrenze. Optional legt die App eine wöchentliche Serie an (`repeat`, siehe „Serien“). Termine lassen sich bearbeiten, absagen und löschen (siehe unten). Neue Termine sind nicht öffentlich. Optional wird ein Raum mit reserviert (siehe „Raumreservierung“). Zu- und Absagen öffnet die App nur mit der Option „Zu-/Absagen erlauben“ (`access = 1`, siehe EVENT_PARTICIPATION.md).

## Rechte

Administratoren dürfen in allen synchronisierten Kalendern Termine anlegen. Andere Personen benötigen `evg_is_uebungsleiter`, ein verknüpftes Vereinsmitglied und eine ausdrückliche Trainingsgruppen-Kalender-Zuordnung im Plugin. Die Gruppenauswahl entspricht der Stundenerfassung: tatsächliche Mitgliedschaften plus explizit am WordPress-Konto zugeordnete Gruppen. Reine Mitgliedschaft und Mitgliederdaten-Leserechte allein reichen nicht aus.

Die Zuordnung wird unter **Easyverein Go → Trainingskalender** gepflegt. Jede vorhandene EasyVerein-Gruppe kann mehrere vorhandene Kalender erhalten; ein Kalender kann mehreren Gruppen zugeordnet werden. Die Option `evg_training_calendar_map` speichert Gruppen-IDs mit Kalender-IDs. Gruppen und Kalender bleiben EasyVerein-Stammdaten, Termine bleiben ausschließlich in EasyVerein führend. Die App erhält weiterhin dieselbe Liste erlaubter Kalender über `/event-creation-options`; `/me` meldet `can_create_events` entsprechend.

**Automatische Zuordnung per Spartenkürzel** (seit 8. Dezember 2026): Zusätzlich zur gespeicherten Zuordnung ordnet `EVG_Training_Calendars::auto_mappings()` jede Gruppe, deren Name dem Kürzel gleicht oder mit „Kürzel “ beginnt, dem Kalender mit genau diesem Namen zu: Basketball → Basketball, HB → Handball, TU → Turnen, LA → Leichtathletik, TT → Tischtennis, RSO → Radsport, JU → Judo, HR → Herrenriege, DR → Damenriege, Koronar → Coronar, GymW → Gymwelt Fitness. Gruppen mit „nicht aktiv“, „inaktiv“ oder „passiv“ im Namen sind ausgenommen; fehlt der Kalender, entsteht keine Zuordnung. Die Regel wird bei jeder Abfrage aus den synchronisierten Gruppen und Kalendern berechnet, neue Gruppen greifen also ohne Pflege. Wirksam (Schreibrechte und Chat-Mitgliedschaft) ist `effective()` = Kürzel-Regel plus gespeicherte Zuordnung. Die Admin-Seite zeigt je Gruppe „Automatisch: …“. Die Tabelle lässt sich per Filter `evg_training_calendar_rules` ändern.

`allowed_groups` eines Kalenders regelt nur die Sichtbarkeit. Die Zuordnung erteilt zusätzliche Trainer-Schreibrechte, öffnet jedoch keinen in EasyVerein für die Person gesperrten Kalender. Auch Kalender ohne Sichtbarkeitsbeschränkung können ausdrücklich zugeordnet werden. Ohne Zuordnung gibt es für Trainer keine Schreibziele; bestehende Sichtbarkeitsfreigaben werden nicht automatisch migriert. Der konfigurierte Synchronisations-Kalenderfilter gilt zusätzlich. Rechte, vorhandene Gruppen/Kalender und Zuordnungen werden vor jedem neuen Schreibzugriff erneut geprüft.

Die Admin-Seite bietet Gruppen- und Kalendersuche, Mehrfachauswahl und entfernbare Auswahl-Chips. Suchfilter ändern keine gespeicherten oder im Formular gewählten Zuordnungen. Erst **Zuordnungen speichern** schreibt die Konfiguration; Administratorrecht und gültiger Nonce sind erforderlich. Gelöschte Gruppen/Kalender werden auch bei alten gespeicherten Zuordnungen nicht als Rechtequelle verwendet. Der normale EasyVerein-Sync überschreibt die Zuordnung nicht.


## Wiederaufnahme und Synchronisation

Jeder Vorgang hat eine UUID v4. App und Server speichern sie vor der Übertragung. Die interne EasyVerein-Notiz erhält `EVG-App:<UUID>`. Das Plugin führt `prepared`, `sending`, `uncertain`, `confirmed` und `rejected` als Zustände. Mehrfaches Absenden oder erneutes Öffnen verwendet dieselbe Kennung. Eine zweite Kennung wird blockiert, solange für das Konto eine frühere Speicherung offen ist.

Nach verlorenem POST-Ergebnis wird niemals blind erneut gepostet. Ein bekanntes Event wird per ID nachgelesen; andernfalls wird anhand von Kalender, Beginn und exakter interner Kennung gesucht. Zusätzlich kann der normale Vollsync offene Vorgänge anhand der Kennung bestätigen. Eine nicht auffindbare Speicherung bleibt offen und muss gegebenenfalls nach Prüfung in EasyVerein administrativ geklärt werden. Unbekannt bedeutet weder erfolgreich noch fehlgeschlagen.

`GET /event-creations` und `/event-creations/<UUID>` liefern nur eigene Vorgänge. Die App stellt offene Vorgänge auch nach Abmeldung bzw. Verlust des lokalen Caches aus dem Backend wieder her. Sie zeigt bis zu fünf zuletzt erfasste Vorgänge an. Anlagestatus und Cache-Abgleich sind getrennt: Ein fehlgeschlagener Detailabruf nach bestätigter Anlage löst keinen weiteren POST aus.

Vollsync und Terminanlage verwenden dieselbe verbindungsgebundene MySQL-Sperre. So kann ein mit altem Stand gestarteter Vollsync einen gerade angelegten Termin nicht wieder aus dem Cache löschen. Der Vollsync und das Rücklesen nutzen dieselbe Normalisierung (`store_event`).

## Prüfung und Betrieb

`bash tests/run-event-staging.sh` führt isolierte WordPress-Tests mit temporären Tabellen und Konten aus. Zuordnungsänderungen bleiben über WordPress-Optionsfilter ausschließlich im Testprozess; echte Staging-Zuordnungen werden nicht verändert. Alle HTTP- und Mail-Aufrufe werden abgefangen; es werden keine echten EasyVerein-Termine angelegt. Der Runner überspringt für diesen CLI-Prozess Plugins/Themes und lädt die geprüften Quelldateien direkt. Abgedeckt sind Admin-Speicherung, Nonce, explizite Zuordnungen, Rechteentzug, gelöschte Stammdaten, Sichtbarkeit, Synchronisationsfilter, Datumsvalidierung, kanonisches Rücklesen, Vollsync-Rückweg, Antwortverlust, Wiederaufnahme und konkurrierende Datenbanksperren.

API-Vertrag: [offizielle EasyVerein-v3-Dokumentation](https://easyverein.com/api/v3.0/documentation). Die Kalender-Relation ist in der Swagger-POST-Feldliste unvollständig dokumentiert; eine lesende `OPTIONS /api/v3.0/event`-Abfrage mit der Live-Konfiguration hat sie am 2. November 2026 als beschreibbar bestätigt. Staging lieferte bei dieser echten API-Abfrage HTTP 401; die isolierten Tests hängen nicht von diesem Zugang ab. Ein echter Anlage-/Löschtest in EasyVerein ist dadurch nicht ersetzt.


## Bearbeiten, Absagen, Löschen

`GET/PUT/DELETE /events/<id>/edit` und `POST /events/<id>/cancel` (`EVG_Event_Edits`). Rechte wie bei der Anlage: Administratoren alle Kalender, Übungsleiter nur zugeordnete Kalender (`calendar_ids`). Jede Aktion liest den Termin zuerst frisch aus EasyVerein und prüft den dort hinterlegten Kalender. Ausgenommen sind gesperrte Termine, Reservierungen, bereits abgesagte und vergangene Termine.

- **Bearbeiten:** `PATCH` mit Titel, Beschreibung, Ort, Beginn/Ende, Ganztag und Zu-/Absagen (`access`). Validierung wie bei der Anlage; der Kalender bleibt unverändert.
- **Absagen:** `PATCH canceled=true`. **Zurücknehmen:** `POST /events/<id>/uncancel` (`canceled=false`), angeboten wenn EasyVerein `cancellation_reversible` meldet (`can_uncancel`); live geprüft.
- **Löschen:** nur Einzeltermine (Serientermine: 409, stattdessen absagen oder Serie beenden). `DELETE`, bestätigt erst, wenn ein anschließendes `GET` 404 liefert; dann wird der Cache-Eintrag entfernt.

Erfolg gilt erst nach kanonischem Rücklesen. Alle Aktionen landen mit Benutzer, Status und Nutzdaten im Protokoll `evg_event_changes`. Personen, die der Termin-Unterhaltung folgen, erhalten Push (`event-change`, `event-deleted`). Prüfung: `bash tests/run-edits-staging.sh` (28 isolierte Prüfungen).

Serientermine ohne Kalender in EasyVerein (am 8. Dezember 2026 auf Live 218 Serien- und 8 Einzeltermine) dürfen nur Administratoren ändern.

## Serien

EasyVerein bildet Serien über die Ressource `interval` ab (am 8. Dezember 2026 auf Live 759 von 811 kommenden Terminen). Live verifiziert:

- `POST interval {events:[<erster Termin>], <wochentag>:true, repeat_cycle, repeat_unit:'week', end_date}` erzeugt die Folgetermine. Uhrzeit und Dauer stammen aus dem ersten Termin.
- `PATCH interval end_date` kürzt (löscht Folgetermine) oder verlängert (erzeugt neue). Wochentage per `PATCH` erzeugen dagegen keine Termine neu.
- `DELETE interval` löscht alle Termine der Serie. `PATCH` am einzelnen Termin ändert nur ihn; er bleibt in der Serie. Eine Sammeländerung gibt es nicht.

**Anlegen:** `repeat {weekdays, cycle 1–4, end_date}` in `POST /events`. Der erste Termin muss auf einem gewählten Wochentag liegen, das Ende höchstens zwölf Monate entfernt. Der Server legt zuerst den Einzeltermin an (Status `series`), dann das Intervall; bei Abbruch wird das Intervall beim nächsten Abgleich nachgezogen, ohne doppelt anzulegen. Lehnt EasyVerein das Intervall ab, bleibt ein bestätigter Einzeltermin mit Hinweis.

**Ändern:** `PUT /events/<id>/edit` mit `scope: 'one'` (nur dieser Termin) oder `'following'` (dieser und alle folgenden). Bei `following` bleibt das Datum fest; Titel, Ort, Beschreibung, Zu-/Absagen sowie Uhrzeit und Dauer gehen auf jeden folgenden Termin an dessen eigenem Tag über. Bereits passende Termine werden übersprungen; höchstens 40 `PATCH` je Aufruf, die Antwort `partial` mit `remaining` sagt der App, dass sie erneut senden soll. Optional `series_end_date` verschiebt danach das Serienende.

**Beenden ab hier:** `POST /events/<id>/series` setzt das Intervall-Ende auf den Vortag; bestätigt, wenn dieser Termin 404 liefert. Beim ersten Termin: 409, stattdessen ganze Serie löschen. **Ganze Serie löschen:** `DELETE /events/<id>/series`.

Prüfung: `bash tests/run-series-staging.sh` (38 isolierte Prüfungen mit nachgebildeter Intervall-Erzeugung).

## Raumreservierung

`EVG_Event_Reservations`. In EasyVerein ist eine Reservierung ein eigener Termin (`is_reservation=true`, ohne Kalender) mit `location_object` (reservierbarer Ort, `is_reservable`) und `reservation_parent_event` (Haupttermin). Am 8. Dezember 2026 auf Live: 6 reservierbare Orte, 135 künftige Reservierungen, davon 22 mit Haupttermin. Live geprüft (Testtermine wieder entfernt):

- EasyVerein legt keine Reservierung an, nur weil der Termin einen reservierbaren Ort hat.
- Eine überschneidende Reservierung desselben Orts lehnt EasyVerein mit HTTP 400 ab („Zeitraum nicht verfügbar“).
- Verschieben oder Löschen des Haupttermins ändert die Reservierung nicht mit.
- Filter `reservation_parent_event`, `location_object` und `start__gte/lte` funktionieren.
- Listen blättern mit `page=N`; `offset` wird ignoriert (immer erste Seite). Alle Leseschleifen nutzen `EVG_Event_Writes::each_page` (seit 3.3.30).
- Wird ein Haupttermin gelöscht, löscht EasyVerein seine Reservierung **nicht**, sondern setzt `reservation_parent_event` auf null. Räume müssen deshalb vorher freigegeben werden.

**Live-Test 8.12.2026 (3.3.30, freigegeben):** Kalender „Testgruppe“, Gymnastikraum, Serie mit 2 Terminen im November 2027: Anlegen mit je einer Reservierung, Abweisen einer kollidierenden Serie mit Datumsangabe, „alle folgenden“ verschieben, ab hier beenden, ganz löschen – alles bestätigt, Testdaten vollständig entfernt. Die beiden Fehler oben (offset, Cache beim Serienlöschen) wurden dabei gefunden und behoben.

**Anlegen:** `reservation_location_id` in `POST /event-creations`, auch zusammen mit `repeat`. Rechte wie bei der Terminanlage. Der Server prüft die Belegung vorab; ist der Raum belegt, entsteht kein Termin (`rejected`). Sonst Termin anlegen, Status `reservation`, dann Reservierung anlegen und per Rücklesen bestätigen (keine Doppelbuchung nach verlorener Antwort). Verliert die App den Wettlauf (400 beim Reservieren), wird der Termin wieder gelöscht.

**Serie mit Raum:** Der Server berechnet alle Serientermine vorab (`expand_series`, gleiche Wochenzählung wie EasyVerein) und prüft die Belegung mit wenigen Abfragen je Ort (`conflicts`). Ist ein Termin belegt, wird nichts angelegt (`rejected`); die Meldung nennt die belegten Termine (z. B. „Do 17.12. 18:00“, höchstens acht, dann „und N weitere“). Sonst Einzeltermin → Intervall (`series`) → Status `reservation`: je Serientermin eine eigene Reservierung, höchstens 30 je Aufruf; die App fragt mit derselben Kennung nach, bis `confirmed`. Jeder Aufruf liest zuerst, welche Termine schon reserviert sind (keine Doppelbuchung). Verliert die App einen Wettlauf (400), werden Reservierungen, Serie und Basistermin wieder gelöscht und die belegten Termine genannt; gelingt das Aufräumen nicht, bleibt die Serie mit Hinweis bestehen.

**Ändern** (`scope: 'one'`): Reservierung zuerst verschieben oder neu anlegen; ist der Raum belegt, bleibt alles unverändert (409). Raumwechsel/Abwählen gibt den alten Raum erst nach erfolgreichem Termin-PATCH frei. Ohne `reservation_location_id` (ältere Apps) bleibt der Raum und zieht mit. **Folgetermine** (`scope: 'following'`): ohne `reservation_location_id` ziehen bestehende Reservierungen je Termin mit; mit Ort-ID bekommt jeder folgende, nicht abgesagte Termin diesen Raum (alter Raum wird nach dem PATCH freigegeben); `''` gibt alle frei. Vor dem ersten Schreiben wird die Belegung aller betroffenen Termine geprüft (Reservierungen der eigenen Serie zählen nicht); ist einer belegt, ändert sich nichts (409, Termine genannt). `series_end_date`: Kürzen gibt die Räume der entfallenden Termine vorher frei; Verlängern mit Raum prüft die neuen Termine vorab und reserviert sie im nächsten Schritt (`partial`).

**Absagen** gibt den Raum frei, **Zurücknehmen** reserviert neu (bei Belegung Hinweis, Termin findet trotzdem statt). **Löschen**, **Serie ab hier beenden** und **Serie löschen** geben die betroffenen Räume vorher frei.

**Belegung:** `GET /locations/<id>/occupancy?date=YYYY-MM-DD[&exclude_event=<id>]` liefert nur Zeiträume, keine Namen (Reservierungen tragen teils Personennamen).

Prüfung: `bash tests/run-reservations-staging.sh` (31 isolierte Prüfungen mit nachgebildeter Konfliktprüfung) und `bash tests/run-series-reservations-staging.sh` (29 Prüfungen: Serie mit Raum anlegen, Wettlauf, Etappen, Folgetermine, Kürzen/Verlängern, Absagen, Beenden, Löschen).
