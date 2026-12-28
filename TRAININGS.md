# Trainings, Anwesenheit und Übungsleiter-Abrechnung

Ersetzt die bisherige Stundenerfassung (`evg_training_hours`, `/training-hours`). Das
fachliche Konzept steht in `Gruppenleiter.md` im App-Repository. Code:
`includes/class-evg-trainings.php` (Fachlogik, Tabellen, Cron, Übernahme),
`class-evg-trainings-api.php` (REST), `class-evg-trainings-admin.php` (Backend).

## Ablauf

Übungsleiter (ÜL) legen in der App Trainings an: Gruppe, Datum, Beginn/Ende (Dauer auf
Viertelstunden gerundet), Qualifikation, Notiz, optional Anwesenheit und Termin. Jedes
Training landet in der Abrechnung **ÜL + Jahr + Quartal + Abteilung**, die automatisch als
Entwurf entsteht.

```
Entwurf ──einreichen──► Eingereicht ──genehmigen──► Genehmigt ──auszahlen──► Ausgezahlt
   ▲                        │                       (E-Mail an Kassier)
   └──── zurückweisen ◄─────┘ (Pflicht-Kommentar)
```

- Trainings sind nur im Entwurf und nach Zurückweisung änderbar, sonst `409 evg_period_locked`.
- Nachtrag: Ist die Abrechnung des Quartals schon eingereicht, genehmigt oder ausgezahlt, kommt ein
  neues Training in die nächste offene Abrechnung derselben Abteilung (Datum bleibt echt). Ein so
  verschobenes Training bleibt dort, auch wenn das alte Quartal zurückgewiesen wird. Der Freibetrag
  zählt nach dem Jahr der Abrechnung. Trainings liefern `settlement_year`/`settlement_quarter`,
  Abrechnungen `carryover` (`count`, `hours`, `amount`, `from`, `to`) oder `null`.
- Einreichen nur online, mit zwei Bestätigungen und Bankdaten (IBAN Modulo 97). Der Server
  rechnet Dauer, Satz und Betrag jedes Trainings selbst und schreibt sie fest. Die IBAN wird
  mit libsodium verschlüsselt gespeichert (Schlüssel `EVG_SETTLEMENT_KEY` in `wp-config.php`,
  sonst aus den WordPress-Salts abgeleitet – Salts nicht ändern, sonst ist die IBAN nicht mehr lesbar).
- Abteilungsleiter genehmigen oder weisen zurück (App oder Backend), nie eigene Abrechnungen,
  Entwürfe sehen sie nicht. Mit der Genehmigung geht eine E-Mail an `evg_cashier_email`.
- Kassier (Capability `evg_cashier`, am Benutzerprofil) und Administratoren markieren im Backend
  als ausgezahlt und exportieren CSV mit IBAN.

## Einrichtung (einmalig, Backend → Übungsleiter)

1. **Abteilungen**: Abteilungsleiter je Abteilung wählen. Unter „Gruppen → Abteilung“ sind
   Vorschläge aus dem Kürzel des Gruppennamens vorausgewählt (HB → Handball, TU/LA →
   Turnen/Tanzen/Leichtathletik …); erst „Speichern“ bestätigt sie. Gruppen ohne Abteilung
   sind für Trainings gesperrt (`422 evg_group_department`).
2. **Stundensätze** prüfen (Start: 6,50 / 9,50 / 13,00 € ab 01.09.2023). Maßgeblich ist der
   Satz am Trainingsdatum.
3. **Einstellungen**: Steuerhinweis, Freibetrag, Löschfrist, E-Mail des Kassiers.
4. **Benutzerprofile** der ÜL: „Ist Übungsleiter“, Höchstqualifikation, Lizenz-Nr., gültig bis.
   Kassier-Haken für den Kassier.
5. **Alt-Einheiten übernehmen** (Seite Abteilungen, nach Schritt 1): erfasste Einheiten werden
   Trainings ohne Uhrzeit im Entwurf; freigegebene/ausgezahlte eine eigene Archiv-Abrechnung
   (`is_legacy = 1`) mit diesem Status; abgelehnte werden nicht übernommen. Wiederholbar.

## REST (`/wp-json/easyverein-go/v1`)

| Methode und Pfad | Wer | Zweck |
|---|---|---|
| `GET /trainings?year=&quarter=` | ÜL | eigene Trainings inkl. Anwesenheit, Status, Termin-Absage |
| `POST /trainings` | ÜL | `{client_uuid, group_ev_id, training_date, start_time?, end_time?, qualification_key?, event_id?, note?, attendance?}` – gleiche `client_uuid` liefert das bestehende Training (200) |
| `PUT /trainings/{id}` | ÜL | nur übergebene Felder ändern sich; `attendance: null` = ohne Anwesenheit |
| `DELETE /trainings/{id}` | ÜL | löscht, leere Entwürfe verschwinden |
| `GET /training-groups` | ÜL | eigene Gruppen mit `department_id`, `calendar_ids` |
| `GET /training-groups/{id}/participants` | ÜL der Gruppe | nur Name, Mitglieds-ID, Jahrgang |
| `GET /training-guests?q=&date=` | ÜL | eigene Gastnamen, Anzahl im Quartal (`quarter_count`) |
| `GET /trainer-profile` | ÜL | Qualifikation, Lizenz, Stufen, Freibetrag, Steuerhinweis |
| `GET /trainer-rates` | ÜL | alle Sätze mit `valid_from` |
| `GET /settlements?year=` | ÜL | eigene Abrechnungen, `total_confirmed`, `total_expected` |
| `GET /settlements/{id}` | Eigentümer, Abteilungsleiter (nicht Entwurf) | mit Trainings und Anwesenheit |
| `POST /settlements/{id}/submit` | Eigentümer | `{confirmed_tax_notice, confirmed_accuracy, profile:{name, iban, bic?, bank?}}` |
| `GET /settlements/review?status=submitted\|approved\|paid\|rejected\|all` | Abteilungsleiter | Abrechnungen der eigenen Abteilungen, ohne eigene |
| `POST /settlements/{id}/approve` · `/reject {note}` | Abteilungsleiter | |
| `POST /settlements/bulk-action {action:"approve", ids}` | Abteilungsleiter | `updated`, `failed[]` |

Anwesenheits-Einträge: `{member_ev_id}` (Vereinsmitglied; `is_group_member` setzt der Server)
oder `{guest_name}`. `/me` liefert `is_department_head`, `can_approve_hours`
(= Abteilungsleiter oder Admin) und `pending_approvals_count` (eingereichte Abrechnungen).

Push (`feature: "training-settlement"`, `settlementId`, `view`): `review` an Abteilungsleiter bei
Einreichung; `mine` an den ÜL bei Genehmigung, Zurückweisung, Auszahlung; `reminder` in der
letzten Quartalswoche bei offenem Entwurf.

## Täglicher Lauf (`evg_trainings_daily`)

- Anwesenheitsnamen älter als `evg_attendance_retention_months` (Standard 24) löschen, die
  Teilnehmerzahl am Training bleibt.
- Quartals-Erinnerung (einmal je Quartal).

## Tests

```bash
tests/run-trainings-staging.sh
```

Läuft auf Staging mit eigenen Tabellen und Testkonten, die danach entfernt werden.
