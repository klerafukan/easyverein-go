# Unterhaltung zu einem Termin

EasyVerein bietet keine öffentliche Chat-API. Nachrichten zu Terminen liegen deshalb ausschließlich im Plugin (`evg_event_messages`, Abos in `evg_event_chat_subs`). Termine bleiben in EasyVerein führend; die Unterhaltung hängt an der EasyVerein-Termin-ID im Cache `evg_events`.

## Zugriff

- Administratoren (`manage_options`) haben Zugriff auf alle Termine im Cache.
- Andere Konten brauchen ein verknüpftes Vereinsmitglied (`evg_member_id`), müssen den Termin nach `visibility_sql()` sehen und einer **Kalendergruppe** angehören.
- Kalendergruppen = `allowed_groups` des Kalenders plus Gruppen, denen der Kalender unter **Easyverein Go → Trainingskalender** zugeordnet ist. Mitgliedschaft wie bei der Sichtbarkeit: tatsächliche Gruppen plus am WP-Konto zugeteilte Gruppen.
- Kalender ohne Kalendergruppen (z. B. öffentliche Vereinstermine) haben keinen Chat.
- Rechte werden bei jedem Abruf, jedem Schreiben und vor jedem wartenden Push erneut geprüft.

## REST

| Methode | Pfad | Zweck |
|---|---|---|
| GET | `/events/<id>/chat` | Letzte 50 Nachrichten; `before_id` für ältere, `after_id` für neuere plus `deleted_ids` |
| POST | `/events/<id>/chat` | `{client_id: UUIDv4, body}`; gleiche `client_id` liefert dieselbe Nachricht (kein Duplikat) |
| DELETE | `/events/<id>/chat/<msg>` | Eigene Nachricht oder als Administrator; Inhalt wird entfernt, Platzhalter bleibt |
| PUT | `/events/<id>/chat/subscription` | `{subscribed: bool}` für Push zu diesem Termin |

Text wird ohne HTML gespeichert, höchstens 2000 Zeichen, höchstens zehn Nachrichten pro Minute und Konto. Der angezeigte Name kommt beim Schreiben aus den Mitgliedsdaten, sonst aus dem WordPress-Anzeigenamen.

## Push

Folgende Personen erhalten neue Nachrichten über die bestehende Expo-Push-Warteschlange (`EVG_App_Push`, Kanal `event-chat`): Verfasser früherer Nachrichten, Ersteller des Termins über die App und alle, die Benachrichtigungen ausdrücklich eingeschaltet haben. Eine ausdrückliche Abwahl gewinnt. Der Absender erhält keinen Push. Ein Gerät muss in der App für Push angemeldet sein; der Schalter in der Unterhaltung erledigt das bei Bedarf. Der Push nennt nur den Termin, weder Verfasser noch Nachrichtentext.

## Prüfung

`bash tests/run-chat-staging.sh` lädt die Quelldateien mit `--skip-plugins` auf Staging, verwendet temporäre Tabellen und Konten und blockiert alle externen Aufrufe. Abgedeckt: Gruppen- und Trainingskalender-Rechte, Konten ohne Verknüpfung, Idempotenz, Validierung, Löschen, Abo, Push-Empfänger, Rechteentzug vor wartendem Versand und Sendebegrenzung.
