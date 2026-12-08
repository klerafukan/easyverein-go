# Zu- und Absagen zu Terminen

Antworten werden als EasyVerein-Teilnahme (`/api/v3.0/participation`) gespeichert. EasyVerein bleibt führend; das Plugin hält in `evg_event_participations` nur einen Lese-Cache (zwei Minuten pro Termin, Transient `evg_participation_<id>`).

## Voraussetzungen

- Gleicher Personenkreis wie beim Termin-Chat (`EVG_Event_Chat::can_access`): Administratoren und verknüpfte Mitglieder der Kalendergruppen.
- Der Termin erlaubt in EasyVerein Teilnahmen (`access` ≥ 1). Am 8. Dezember 2026 galt das auf Live nur für 4 von rund 900 Terminen; alle übrigen stehen auf „Sperren“. Das Plugin ändert diese Einstellung bestehender Termine nicht.
- Nicht abgesagt, nicht vorbei, innerhalb von `start_participation`/`end_participation`.
- Das Mitglied hat Kontaktdaten (`contact_details` in `evg_members`); die Teilnahme hängt an dieser Kontaktdaten-ID.
- Bei `max_participators` wird eine neue Zusage abgelehnt, sobald die Plätze belegt sind. Absagen und bestehende Zusagen bleiben möglich.

In der App angelegte Termine erhalten mit der Option **Zu-/Absagen erlauben** (`participation: true`) `access = 1`. Ältere Apps senden das Feld nicht und legen weiter gesperrte Termine an.

## Ablauf

`GET /events/<id>/participation` liefert Zähler, eigene Antwort, Gründe für eine Sperre und Personen. Namen erscheinen nur bei `show_name`; Begleitpersonen werden anonym als „Begleitung“ gezeigt. Bei nicht erreichbarem EasyVerein kommt der letzte Cache mit `stale: true`.

`PUT /events/<id>/participation` mit `{state: 0|1|2}` (Kommt nicht/Kommt/Vielleicht):

1. Sperre pro Termin (`GET_LOCK`), dann frisches Lesen aller Teilnahmen des Termins. Ohne erfolgreiches Lesen wird nicht geschrieben.
2. Bestehende eigene Teilnahme → `PATCH participation/<id>`; sonst `POST participation` mit `show_name: true`. Gleicher Status → kein Schreibzugriff.
3. Ergebnis immer zurücklesen; nur ein gelesener passender Status gilt als bestätigt. So erzeugt eine Wiederholung nach verlorener Antwort keine Dublette.
4. Push an Ersteller des Termins über die App (Kanal `event-chat`, Funktion `event-rsvp`). Bei Zusage folgt die Person automatisch der Termin-Unterhaltung.

## Prüfung

`bash tests/run-participation-staging.sh`: isoliert auf Staging, nachgebildete Teilnahme-API, keine echten Teilnahmen. Die echte Annahme von `POST participation` mit Kontaktdaten-ID wurde nur über die lesende `OPTIONS`-Abfrage auf Live bestätigt (Felder `participation_address`, `participation_event`, `state`, `show_name`), nicht durch einen echten Schreibtest.
