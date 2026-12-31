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
| POST | `/events/<id>/chat/<msg>/report` | `{reason}`: Nachricht melden (`insult`, `hate`, `sexual`, `threat`, `spam`, `other`) |
| POST | `/events/<id>/chat/<msg>/block` | Verfasser der Nachricht für das eigene Konto blockieren |
| GET | `/chat/blocks` | Eigene Sperrliste |
| DELETE | `/chat/blocks/<user>` | Blockierung aufheben |
| PUT | `/events/<id>/chat/subscription` | `{subscribed: bool}` für Push zu diesem Termin |

Text wird ohne HTML gespeichert, höchstens 2000 Zeichen, höchstens zehn Nachrichten pro Minute und Konto. Der angezeigte Name kommt beim Schreiben aus den Mitgliedsdaten, sonst aus dem WordPress-Anzeigenamen.

## Push

Folgende Personen erhalten neue Nachrichten über die bestehende Expo-Push-Warteschlange (`EVG_App_Push`, Kanal `event-chat`): Verfasser früherer Nachrichten, Ersteller des Termins über die App und alle, die Benachrichtigungen ausdrücklich eingeschaltet haben. Eine ausdrückliche Abwahl gewinnt. Der Absender erhält keinen Push. Ein Gerät muss in der App für Push angemeldet sein; der Schalter in der Unterhaltung erledigt das bei Bedarf. Der Push nennt nur den Termin, weder Verfasser noch Nachrichtentext.

## Moderation

`EVG_Chat_Moderation`, Tabellen `evg_event_chat_reports` und `evg_event_chat_blocks`. Apple verlangt Melden, Blockieren und Filtern für Apps mit Nutzerbeiträgen (App Review Guideline 1.2).

- **Melden:** Die Nachricht verschwindet sofort beim Meldenden. Der Text wird bis zur Entscheidung mitgespeichert, auch wenn der Verfasser löscht. Bei der ersten offenen Meldung einer Nachricht geht eine E-Mail ohne Namen und Text an die unter **Easyverein Go → Chat-Meldungen** eingestellte Adresse (sonst `admin_email`).
- **Entscheiden:** auf derselben Seite „In Ordnung“, „Nachricht löschen“ oder „Löschen und Schreiben sperren“. Erledigte Meldungen werden nach 90 Tagen gelöscht.
- **Blockieren:** gilt nur für das eigene Konto, für alle Unterhaltungen und für Push. Es wird nicht in der App-Aktivität protokolliert.
- **Wortfilter:** Grundliste im Code, eigene Ausdrücke auf der Seite Chat-Meldungen. Ganze Wörter mit Beugungsendungen, keine Teilwörter.
- **Schreibsperre:** Benutzer-Meta `evg_chat_banned`; Lesen bleibt möglich.

## Prüfung

`bash tests/run-chat-staging.sh` lädt die Quelldateien mit `--skip-plugins` auf Staging, verwendet temporäre Tabellen und Konten und blockiert alle externen Aufrufe. Abgedeckt: Gruppen- und Trainingskalender-Rechte, Konten ohne Verknüpfung, Idempotenz, Validierung, Löschen, Abo, Push-Empfänger, Rechteentzug vor wartendem Versand, Sendebegrenzung sowie Melden, Blockieren, Wortfilter und Schreibsperre.
