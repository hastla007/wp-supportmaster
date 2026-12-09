# Öffentliche API v1 – Support Captain

Vertragskonstante: `SUPPORT_CAPTAIN_CONTRACT_VERSION` = `1.0.0` (SemVer, unabhängig von der Plugin-Version, Suite-Spezifikation R-3.1). Innerhalb von MAJOR 1 nur additive Änderungen; Abkündigung mindestens zwei MINOR-Versionen **und** sechs Monate mit `do_action_deprecated()` (R-3.7). Öffentlich sind nur die hier genannten Funktionen, Hooks (Suffix `_v1`) und REST-Routen; Klassen, Tabellen und Optionen sind intern.

## Lebenszyklus

| Hook | Art | Seit | Argumente |
|---|---|---|---|
| `support_captain_loaded_v1` | action | 1.0.0 | `string $contract_version` – `plugins_loaded` Prio 20; Add-ons registrieren sich hier |
| `support_captain_admin_menu_built_v1` | action | 1.0.0 | `string $parent_slug` (`support-captain`) |

## Ereignisse (nach dem Schreiben, Autocommit)

| Action | Seit | Argumente |
|---|---|---|
| `support_captain_ticket_created_v1` | 1.0.0 | `array $ticket` (DTO), `array $context` (`access_url`, `message`) |
| `support_captain_reply_added_v1` | 1.0.0 | `array $message` (DTO), `array $ticket` (DTO) |
| `support_captain_ticket_status_changed_v1` | 1.0.0 | `int $ticket_id`, `string $old`, `string $new`, `?int $actor_id` |
| `support_captain_ticket_deleted_v1` | 1.0.0 | `int $ticket_id` |
| `support_captain_ticket_assigned_v1` | 1.0.0 | `int $ticket_id`, `?int $old`, `?int $new`, `?int $actor_id` (null = niemand bzw. System) |
| `support_captain_ticket_anonymized_v1` | 1.0.0 | `int $ticket_id` (Löschanfrage nach DSGVO) |
| `support_captain_kb_search_missed_v1` | 1.0.0 | `string $term`, `string $origin` (`search`, `rest`, `deflection`, `ability`) – Pro: Inhaltslücken |

**Datenschutz:** Ticket- und Nachrichten-DTO enthalten Betreff, Text, Name und E-Mail-Adresse, `$context['access_url']` den Magic Link. Diese Actions sind **keine** Suite-Ereignisse. Für die Suite gibt es die Ereignis-Actions unten.

## Suite-Ereignisse (Ereignis-Actions ohne personenbezogene Daten)

Zu jeder Ticketänderung löst der Kern zusätzlich eine Ereignis-Action aus (`src/Integrations/SuiteEvents.php`). Ihr einziges Argument ist ein flacher Payload `support_captain.event.v1`, gebaut aus einer festen Liste erlaubter Felder (Positivliste, Regel R-5 der Suite). Er enthält nie Betreff, Text, Name, E-Mail-Adresse, Zugangsschlüssel, Link, Dateiname oder IP-Adresse. Die Actions feuern immer, unabhängig davon, ob jemand zuhört. Normativ für die Suite ist Abschnitt 4.6.5 von `wp-workflowmaster/docs/SPEC-suite-events.md` (Spezifikation 1.1.0); dort stehen Ereignisnamen, erlaubte Felder und Diskriminatoren. Der Adapter liegt in Workflow Captain Pro.

| Action | Seit | Suite-Ereignis | Wann |
|---|---|---|---|
| `support_captain_event_ticket_created_v1` | 1.0.0 | `support.ticket.created` | Ticket angelegt (Portal, Admin, REST, Mail, Form Captain, PHP-API) |
| `support_captain_event_ticket_replied_v1` | 1.0.0 | `support.ticket.replied` | Nachricht hinzugefügt (Kunde, Agent, System; interne Notiz mit `is_internal`) |
| `support_captain_event_ticket_status_changed_v1` | 1.0.0 | `support.ticket.status_changed` | jeder Statuswechsel |
| `support_captain_event_ticket_closed_v1` | 1.0.0 | `support.ticket.closed` | zusätzlich, wenn der Grundzustand nach `closed` wechselt |
| `support_captain_event_ticket_reopened_v1` | 1.0.0 | `support.ticket.reopened` | zusätzlich, wenn der Grundzustand `closed` verlassen wird |
| `support_captain_event_ticket_deleted_v1` | 1.0.0 | `support.ticket.deleted` | Ticket gelöscht |

Payload (Klassenkonstante `SupportCaptain\Integrations\SuiteEvents::SCHEMA`):

```php
[
  'schema' => 'support_captain.event.v1', 'event' => 'created'|'replied'|'status_changed'|'closed'|'reopened'|'deleted',
  'ticket_id' => 12, 'occurred_at' => '2026-12-09T10:00:00Z', 'actor_user_id' => 3|null,
  // alle außer deleted:
  'status' => 'open', 'status_base' => 'open', 'priority' => 'normal', 'department' => 'billing'|null,
  'has_account' => true, 'customer_user_id' => 5|null, 'assignee_user_id' => 3|null,
  // nur created:
  'source' => 'portal', 'form_id' => 7|null,
  // nur replied:
  'message_id' => 88, 'author_type' => 'customer'|'agent'|'system', 'is_internal' => false, 'attachment_count' => 1,
  // nur status_changed, closed, reopened:
  'previous_status' => 'in_progress', 'previous_status_base' => 'in_progress',
]
```

Regeln:

- `status` und `previous_status` sind Status-Schlüssel (`^[a-z0-9_]{2,20}$`), sonst `other`. `department` steht nur als Schlüssel (`^[a-z0-9_-]{1,40}$`) im Payload; eine Bezeichnung mit Leerzeichen ist Freitext und wird `null`.
- `actor_user_id`: bei `created` und `deleted` der angemeldete Benutzer, bei `replied` der Verfasser mit Konto, bei Statuswechseln `$actor_id`; sonst `null` (Gast, System).
- `occurred_at` (UTC, auf die Sekunde): Anlage des Tickets, Zeitpunkt der Nachricht oder des Schreibvorgangs.
- Reihenfolge bei einer Antwort, die den Status ändert: erst `status_changed` (und `reopened`), dann `replied`. Ein Wechsel in denselben Status löst nichts aus.
- **Importe lösen nichts aus.** Der Importer (`src/Import/TicketImporter.php`) schreibt direkt in die Tabellen; weder die Ticket-Actions noch die Ereignis-Actions feuern. Eine Anonymisierung nach DSGVO und eine verfehlte KB-Suche sind keine Suite-Ereignisse.
- Die Ereignis-Actions hängen mit Priorität 5 an den Ticket-Actions. Ein fehlerhafter Callback an einer Ticket-Action mit Priorität 10 hält das Ereignis nicht auf.

### Ticket-DTO

```php
[
  'contract' => '1.0.0', 'id' => 12, 'number' => '#12', 'subject' => '…',
  'status' => 'open', 'status_base' => 'open', 'priority' => 'normal', 'department' => null,
  'customer_user_id' => 5|null, 'customer_email' => '…', 'customer_name' => '…', 'assignee_id' => null,
  'source' => 'portal'|'admin'|'form_captain'|'api'|'email'|…, 'form_id' => null, 'entry_id' => null,
  'last_reply_by' => 'customer'|'agent'|'system',
  'created_gmt' => '2026-12-09T10:00:00Z', 'updated_gmt' => …, 'last_reply_gmt' => …, 'closed_gmt' => null,
]
```

Nachrichten-DTO: `id`, `ticket_id`, `author_type`, `author_id`, `author_name`, `body` (Klartext), `is_internal`, `created_gmt`, `attachments` (Liste von Anhang-DTOs).

Anhang-DTO: `id`, `name`, `size` (Bytes), `mime`, `url` (`/?sc_file=<id>`). Gäste hängen `&sc_key=<Magic-Link-Schlüssel>` an. Der Zugriff folgt dem Ticket; Anhänge interner Notizen sehen nur Agenten.

### Anhänge

- Speicherort: `uploads/support-captain-private/<ticket>/<32 Hex-Zeichen>` ohne Dateiendung, mit Sperrregeln für Apache und IIS. Unter nginx schützen der zufällige Name und die fehlende Endung; besser ist ein Ordner außerhalb des Web-Roots (Filter `support_captain_attachment_dir_v1`).
- Prüfung: Anzahl, Größe (Einstellung, höchstens das Server-Limit), Dateiendung aus der Einstellung ∩ WordPress-Typen, tatsächlicher Inhalt per `wp_check_filetype_and_ext()`. Skripte, HTML und SVG sind immer gesperrt.
- Eingabe: Portal und Admin `sc_files[]`, REST multipart `files[]`, PHP `files` als Liste von `['name' => …, 'path' => …]` (lokale Dateien, für die der aufrufende Code bürgt).

## Funktionen (`includes/functions.php`)

```php
support_captain_contract_version(): string
support_captain_create_ticket_v1( array $data ): array|WP_Error            // {ticket, access_key, created}; source_ref = Idempotenz; files = Anhänge; meta = Ticket-Meta
support_captain_get_ticket_v1( int $id, bool $with_messages = false, bool $include_internal = false ): ?array
support_captain_add_reply_v1( int $id, string $message, string $author_type = 'system', ?int $author_id = null, bool $internal = false, array $files = array() ): array|WP_Error
support_captain_set_status_v1( int $id, string $status, ?int $actor_id = null ): true|WP_Error
support_captain_update_ticket_v1( int $id, array $changes, ?int $actor_id = null ): true|WP_Error // nur die genannten Schlüssel: priority, department (null = keine), assignee_id (null/0 = niemand; braucht support_captain_handle_tickets)
support_captain_user_can_handle_ticket_v1( int $id, int $user_id ): bool    // Recht support_captain_handle_tickets und Filter support_captain_agent_can_view_ticket_v1
support_captain_search_kb_v1( string $term, int $limit = 5, string $origin = 'search' ): array
support_captain_filter_attachments_v1( array $files, bool $guest = true ): array  // nur Dateien, die die Anhangsregeln erfüllen (je Datei geprüft)
support_captain_ticket_url_v1( int $id, bool $with_key = false ): string
support_captain_get_ticket_meta_v1( int $id, string $key ): string           // z. B. 'wc_order_id'
support_captain_update_ticket_meta_v1( int $id, string $key, string $value ): bool
support_captain_imap_transport_v1( array $mailbox ): SupportCaptain\Mail\MailboxTransport // IMAP-Client des Kerns für ein Postfach, ohne Transport-Filter (auch XOAUTH2)
```

Importierte Tickets (seit 1.0.0): `source` = `import`, `source_ref` = `<quelle>:<ID im alten Helpdesk>` mit den Quellen `awesome_support`, `fluent_support`, `supportcandy` und `kb_support`. Die Ticket-Meta `import_status`, `import_priority` und `import_agent` hält die Originalwerte (Status, Priorität, Agent als Name mit E-Mail), soweit das alte Helpdesk sie kennt. Interne Notizen des alten Helpdesks sind interne Nachrichten (`is_internal`). SupportCandy: auch archivierte Tickets (`psmsc_archived_tickets` mit `psmsc_archived_threads`, gleiche ID); sie tragen die Ticket-Meta `import_archived` = `1`. Fluent Support: Anhänge in Cloud-Speichern werden über ihre öffentliche URL (`full_url`) mit `wp_safe_remote_get()` geladen, höchstens so groß wie in den Anhang-Einstellungen erlaubt, und dann wie jeder Anhang geprüft; ohne abrufbare URL werden sie übersprungen und im Ergebnis eines Durchlaufs als `files_remote_skipped` gezählt (geladene: `files_downloaded`, alle übersprungenen: `files_skipped`).

Fehlercodes: `invalid_email`, `missing_subject`, `missing_message`, `storage_failed`, `ticket_not_found`, `ticket_closed`, `invalid_status`, `invalid_priority`, `invalid_request`, `attachments_disabled`, `too_many_files`, `upload_failed`, `file_too_large`, `file_type`.

## Filter

| Filter | Seit | Argumente → Rückgabe | Zweck |
|---|---|---|---|
| `support_captain_ticket_statuses_v1` | 1.0.0 | `array $statuses` → `key => {label, base}` | eigene Status (Pro); `base` ∈ `open`, `in_progress`, `closed`; Kern-Status bleiben |
| `support_captain_ticket_priorities_v1` | 1.0.0 | `array $priorities` → `key => label` | eigene Prioritäten (Pro) |
| `support_captain_ticket_routing_v1` | 1.0.0 | `array {priority, department, assignee_id, status}`, `array $input` → gleiche Form | Routing neuer Tickets (Pro; Form-Captain-Werte in `$input['fields']`) |
| `support_captain_ticket_number_v1` | 1.0.0 | `string $number`, `int $id` → Anzeige-Nummer | z. B. `SC-2026-0012` |
| `support_captain_internal_notes_enabled_v1` | 1.0.0 | `bool false` → bool | Pro schaltet interne Notizen frei |
| `support_captain_mail_v1` | 1.0.0 | `array {to, subject, body, headers, attachments}`, `string $kind`, `array $ticket` → Mail (leeres `to` bricht ab) | HTML-Layout; der E-Mail-Eingang ergänzt auf Priorität 5 `Message-ID`, `In-Reply-To`, `References`, `Auto-Submitted` und bei aktivem Postfach `Reply-To` und die Antwortmarke |
| `support_captain_form_mapping_v1` | 1.0.0 | `array $mapping` → Mapping der Aktion `support.create_ticket` | eigene Felder (Pro) |
| `support_captain_form_action_settings_v1` | 1.0.0 | `array $settings` (Setting-Definitionen von Form Captain) → Einstellungen der Aktion `support.create_ticket` je Formular | Pro: Routing-Regeln, Anhänge, Artikelvorschläge; `priority` und `default_subject` bleiben, doppelte Schlüssel fallen weg |
| `support_captain_form_ticket_input_v1` | 1.0.0 | `array $input`, `array $job` → Eingabe für das neue Ticket | Pro: `meta` aus eigenen Feldern, `files` (lokale Dateien `name`, `path`) aus Uploads; E-Mail, Konto, Quelle, `source_ref`, Formular und Eintrag setzt der Kern danach wieder; nicht im Testmodus |
| `support_captain_kb_search_args_v1` | 1.0.0 | `array $args`, `string $term`, `string $origin` → WP_Query-Argumente | private Artikel, Gewichtung |
| `support_captain_kb_search_results_v1` | 1.0.0 | `array $results`, `string $term`, `string $origin` → Ergebnisse | |
| `support_captain_kb_article_visible_v1` | 1.0.0 | `bool $visible`, `WP_Post $post` → bool | private Artikel (Pro) |
| `support_captain_template_v1` | 1.0.0 | `string $file`, `string $name` → Pfad | Vorlagen umleiten |
| `support_captain_setting_{key}_v1` | 1.0.0 | `mixed $value` → Wert | Regel S2: der Filter gewinnt, danach Bereichsprüfung |
| `support_captain_settings_fields_v1` | 1.0.0 | `array $fields` (Reiter → Felder mit `get`/`set`) | echte Einstellungsfelder von Add-ons; Typen `text`, `number`, `checkbox`, `select`, `password`, `textarea` |
| `support_captain_settings_covered_hints_v1` | 1.0.0 | `string[]` → IDs der Pro-Hinweiszeilen, die ein Add-on abdeckt | Regel S1 |
| `support_captain_admin_ticket_query_v1` | 1.0.0 | `array $args` → Argumente der Ticketabfrage für Agenten: Admin-Liste (auch deren Zähler), Kasten „Weitere Tickets“, `GET /tickets` für Agenten. Schlüssel zusätzlich zu `status`, `search`, `customer_email`: `assignee_id` (int), `unassigned` (bool), `department` (Text oder Liste; leer = ohne Abteilung), `scope` (`{assignee_id, departments[], unassigned}`: eigene, Abteilungs- und optional nicht zugewiesene Tickets ohne Abteilung, mit ODER verknüpft) | „Mir zugewiesen“, Abteilungen, Sichtbarkeit je Agent (Pro) |
| `support_captain_ticket_count_args_v1` | 1.0.0 | `array $args`, `string $context` (`dashboard`, `menu`, `list`), `int $user_id` → Argumente der Zählabfrage (Schlüssel wie `support_captain_admin_ticket_query_v1`, ohne `status`) | Zähler der Admin-Oberfläche: Kacheln des Dashboards, Zahl am Menüpunkt „Tickets“ (Cache je Argumentsatz), Statusfilter der Ticketliste (nach `support_captain_admin_ticket_query_v1`). Pro: Schlüssel `scope`, damit ein eingeschränkter Agent nur seinen Bereich zählt. Die Liste „Neueste Aktivität“ im Dashboard läuft über `support_captain_admin_ticket_query_v1` |
| `support_captain_agent_can_view_ticket_v1` | 1.0.0 | `bool true`, `int $ticket_id`, `int $user_id` → bool | Darf ein Agent (mit `support_captain_handle_tickets`) das Ticket sehen und bearbeiten? Geprüft in Ticketansicht, allen Ticket-Aktionen und Sammelaktionen, REST (`GET`/`POST …/replies`/`…/status`), Anhängen interner Notizen (Pro: nur eigene und Abteilungs-Tickets) |
| `support_captain_saved_replies_v1` | 1.0.0 | `array $replies` (`{id, title, text}`), `array $ticket` → Liste; optional `group` je Eintrag ergibt eine Gruppe in der Auswahl | Ordner, Makros (Pro) |
| `support_captain_admin_ticket_columns_v1` | 1.0.0 | `array $columns` → Spalten | |
| `support_captain_admin_ticket_column_v1` | 1.0.0 | `string $html`, `string $column`, `array $row` → HTML (escaped) | |
| `support_captain_client_ip_v1` | 1.0.0 | `string $ip` → Adresse für Ratenbegrenzung | Proxy |
| `support_captain_saved_reply_text_v1` | 1.0.0 | `string $text`, `WP_Post $reply`, `array $ticket` → Text | Platzhalter (Pro) |
| `support_captain_kb_schema_v1` | 1.0.0 | `array $graph`, `bool $seo_plugin` → JSON-LD-Graph (leer = keine Ausgabe) | Schema.org; bei aktivem SEO-Plugin standardmäßig leer |
| `support_captain_portal_base_url_v1` | 1.0.0 | `string $url` → Basis-URL des Portals auf der aktuellen Seite | Reiter in WooCommerce „Mein Konto“ |
| `support_captain_portal_ticket_input_v1` | 1.0.0 | `array $input` → Eingabe für `create()` oder `WP_Error` | eigene Portal-Felder als `meta` |
| `support_captain_woo_endpoint_v1` | 1.0.0 | `string 'support-tickets'` → Endpunkt in „Mein Konto“ | |
| `support_captain_woo_order_choices_v1` | 1.0.0 | `int 20` → Anzahl Bestellungen im Ticketformular (1–100) | |
| `support_captain_attachment_types_v1` | 1.0.0 | `array $types` (`ext => mime`) → erlaubte Typen | gesperrte Typen werden danach entfernt |
| `support_captain_attachment_dir_v1` | 1.0.0 | `string $dir` → absoluter Ordner mit `/` am Ende | Ordner außerhalb des Web-Roots |

## E-Mail-Eingang (ein Postfach, E-S2)

Der Kern ruft ein IMAP-Postfach per WP-Cron ab (Hook `support_captain_mail_fetch`, Intervall `mail_in_interval` Minuten, Standard 5, Bereich 1–60) und macht aus jeder ungelesenen Mail ein Ticket (Quelle `email`) oder eine Antwort. Eigener IMAP-Client über `stream_socket_client()` (SSL/TLS, STARTTLS oder ohne), ext-imap ist nicht nötig. Höchstens `mail_in_max` Mails je Lauf (1–100), eine Sperre verhindert parallele Läufe. Nach dem Abruf: als gelesen markieren oder in einen Ordner verschieben (`UID MOVE`, sonst `COPY` + `EXPUNGE`).

- **Zuordnung:** zuerst unsere Message-ID in `In-Reply-To`/`References` (`sc.<ticket>.<HMAC>…@<host>`, mit dem Auth-Salt signiert), sonst die Anzeige-Nummer im Betreff (jede Zahl wird geprüft, ob `support_captain_ticket_number_v1` für sie im Betreff steht; eigene Formate wie `SC-2026-0012` funktionieren also). Der Absender muss die E-Mail des Tickets oder des Kundenkontos haben. Agenten (`support_captain_handle_tickets`) antworten per Mail nur mit signierter Message-ID. Sonst: neues Ticket. Ist das Ticket geschlossen und das Wiedereröffnen aus, entsteht ein neues Ticket.
- **Text:** `text/plain` bevorzugt, sonst HTML als Text; Zitate (`On … wrote:`, `Am … schrieb …:`, Outlook-Kopf, `>`-Zeilen, Signatur `-- `, Marke `##- … -##` aus unseren Mails) werden bei Antworten abgeschnitten.
- **Anhänge:** gleiche Regeln wie im Portal; unpassende Dateien werden ausgelassen statt die Mail abzulehnen. Eingebettete Bilder (Signatur-Logos) werden übersprungen.
- **Schutz:** ignoriert werden Auto-Replies (`Auto-Submitted`, `X-Autoreply`, `X-Autorespond`), Bounces (`Return-Path: <>`, `MAILER-DAEMON`, `multipart/report`), `Precedence: bulk|junk|list`, Mails von der eigenen Postfach- oder Absenderadresse; jede Message-ID zählt einmal (Ticket-Meta `mail_message_id`, SHA-1); höchstens `mail_in_rate_limit` Mails je Absender und Stunde (1–100). SPF/DKIM prüft der Kern nicht, das übernimmt der Mailserver.
- **Postfach am Ticket:** Ein per Mail angelegtes Ticket trägt die ID des Postfachs als Ticket-Meta `mail_mailbox`; die Eingabe für `support_captain_ticket_routing_v1` enthält sie als `$input['mailbox']` (Pro: Abteilung, Priorität und Agent je Postfach).
- **OAuth (XOAUTH2):** Mit `auth` = `xoauth2` sendet der Client `AUTHENTICATE XOAUTH2` mit der Anfangsantwort `base64("user=<user>\x01auth=Bearer <token>\x01\x01")` (SASL-IR). Eine Fehler-Challenge des Servers beantwortet er mit einer leeren Zeile. Token holen und erneuern ist Sache des Add-ons.
- **Passwort:** verschlüsselt (libsodium, Schlüssel aus `wp_salt( 'auth' )`), nie zurück ins Formular. Ein Wert ohne Präfix `sc1:` gilt als Klartext, z. B. aus `support_captain_setting_mail_in_password_v1`.

| Hook | Art | Seit | Argumente → Rückgabe | Zweck |
|---|---|---|---|---|
| `support_captain_mailboxes_v1` | filter | 1.0.0 | `array $boxes` (`id => {id, host, port, encryption, user, password, auth, folder, after, move_folder, address, verify_peer}`) → Postfächer | Pro: weitere Postfächer (`support.mail`); der Kern liefert höchstens `default`. `auth`: `login` (Standard) oder `xoauth2` (dann ist `password` das OAuth-2.0-Zugriffstoken, Anmeldung mit `AUTHENTICATE XOAUTH2`) |
| `support_captain_mail_transport_v1` | filter | 1.0.0 | `null`, `array $mailbox` → Objekt mit `SupportCaptain\Mail\MailboxTransport` (`open`, `unseen`, `size`, `fetch`, `mark_seen`, `move`, `close`) oder `null` (IMAP des Kerns) | Pro: OAuth für Gmail und Microsoft 365. Der Filter läuft nur beim Abruf und beim Verbindungstest, einmal je Postfach: der Ort für einen Token-Refresh. Danach `support_captain_imap_transport_v1()` mit frischem Token zurückgeben |
| `support_captain_mail_skip_v1` | filter | 1.0.0 | `string $reason` (`''`, `auto_reply`, `bounce`, `bulk`, `loop`, `no_sender`), `array $mail` (geparst), `string $mailbox_id` → Grund (`''` = importieren) | eigene Spam- und Absenderregeln |
| `support_captain_mail_ticket_id_v1` | filter | 1.0.0 | `int $ticket_id` (0 = keins), `array $mail` → Ticket-ID | Zuordnung für Formate, die der Kern nicht findet; die Absenderprüfung folgt danach |
| `support_captain_mail_processed_v1` | action | 1.0.0 | `string $result` (`created`, `replied`, `duplicate`, `skipped`, `failed`), `int $ticket_id`, `string $mailbox_id`, `string $reason` | Protokoll, Statistik; enthält keine Maildaten |

Einstellungen (Reiter „E-Mail-Eingang“, Regel S2 mit `support_captain_setting_{key}_v1`): `mail_in_enabled`, `mail_in_address`, `mail_in_host`, `mail_in_port` (1–65535), `mail_in_encryption` (`ssl`, `tls`, `none`), `mail_in_user`, `mail_in_password`, `mail_in_folder`, `mail_in_after` (`seen`, `move`), `mail_in_move_folder`, `mail_in_interval`, `mail_in_max`, `mail_in_rate_limit`. Die Pro-Hinweiszeile `email_piping` (S1) nennt mehrere Postfächer und OAuth.

## Ausgabe-Actions (UI-Erweiterung)

| Action | Seit | Argumente |
|---|---|---|
| `support_captain_admin_ticket_sidebar_v1` | 1.0.0 | `array $ticket` – Customer 360 (Pro) |
| `support_captain_admin_ticket_fields_v1` | 1.0.0 | `array $ticket` – Felder im Detailkasten (Zuweisung, Abteilung) |
| `support_captain_admin_ticket_saved_v1` | 1.0.0 | `int $ticket_id` – Detailkasten gespeichert (Nonce und Recht geprüft). Läuft nach Status und Priorität des Kastens: was ein Add-on hier setzt, gilt zuletzt. Mit einem eigenen Feld aus `support_captain_admin_ticket_fields_v1` ist das der Weg, Ticketfelder ohne Nachricht zu setzen (Pro: Makro „nur Felder setzen“) |
| `support_captain_admin_ticket_list_nav_v1` | 1.0.0 | `string $which` (`top`, `bottom`) – neben den Sammelaktionen der Ticketliste (Pro: Filter nach Agent und Abteilung) |
| `support_captain_admin_reply_tools_v1` | 1.0.0 | `array $ticket` – über dem Antwortfeld (gespeicherte Antworten, KI-Entwurf, Kollision) |
| `support_captain_dashboard_v1` | 1.0.0 | – (Berichte) |
| `support_captain_portal_new_fields_v1` | 1.0.0 | `array $args` – zusätzliche Felder im Portal-Formular |
| `support_captain_kb_before_article_v1` | 1.0.0 | `WP_Post $post` (Inhaltsverzeichnis) |
| `support_captain_kb_after_article_v1` | 1.0.0 | `WP_Post $post` („War das hilfreich?“) |

Die Statusspalte der Admin-Liste trägt die Klassen `sc-status--<Grundzustand>` und `sc-status-key--<Status>`, die Prioritätsspalte `sc-priority--<Priorität>`; so kann ein Add-on Farben je eigenem Status und eigener Priorität setzen.

## REST `support-captain/v1`

| Route | Methode | Recht |
|---|---|---|
| `/kb/search?q=&limit=&origin=` | GET | öffentlich, 120/min je Besucher |
| `/tickets?status=&search=&page=&per_page=` | GET | angemeldet; Agenten alle, Kunden eigene |
| `/tickets` | POST | angemeldet; Agenten auch im Namen eines Kunden (`email`, `name`); multipart `files[]` |
| `/tickets/{id}` | GET | Agent, Eigentümer oder Gast mit `?key=` bzw. Header `X-Support-Captain-Key` |
| `/tickets/{id}/replies` | POST | wie oben; `internal` nur für Agenten mit freigeschalteten Notizen; multipart `files[]` |
| `/tickets/{id}/status` | POST | `support_captain_handle_tickets` |

## Abilities (WordPress Abilities API, MCP)

Kategorie `support-captain`. Beide Abilities sind nur lesend (`readonly`, `idempotent`), stehen in der REST-API (`/wp-abilities/v1/abilities/<name>/run`) und sind für den MCP-Adapter öffentlich markiert (`meta.mcp.public`).

| Ability | Eingabe | Recht |
|---|---|---|
| `support-captain/search-knowledge-base` | `query` (2–200 Zeichen), `limit` (1–20) | öffentlich (veröffentlichte Artikel) |
| `support-captain/get-ticket` | `ticket_id`, `include_messages` | angemeldet; Agent oder Kunde mit eigenem Konto; interne Notizen nie |

Schreibende Abilities (Ticket anlegen, antworten, Status) gehören zu Pro (`support.ai`).

## Form Captain

Connector `support`, Aktion `support.create_ticket` (Vertrag Form Captain `^1.0`, Ereignis `entry_created`). Mapping: `email` (Pflicht), `name`, `subject`, `message` (Pflicht), `priority`; weitere über `support_captain_form_mapping_v1`. Einstellungen: `priority`, `default_subject`; weitere über `support_captain_form_action_settings_v1`. Vor dem Anlegen läuft `support_captain_form_ticket_input_v1`; Dateien in `files` prüft der Kern einzeln nach den Anhangsregeln (Gäste: `attachments_guests`), eine unpassende Datei fällt weg, das Ticket entsteht trotzdem. Keine Begrenzung der Formularanzahl (E-S1). Idempotenz: `source_ref` = Idempotency-Key von Form Captain. Ergebniscodes: `created`, `already_created`, `test_ok`, `invalid_input`, `missing_idempotency_key`, `storage_failed` (retry).

## Capabilities

`support_captain_handle_tickets`, `support_captain_delete_tickets`, `support_captain_manage_settings`; Rolle `support_captain_agent`. KB-Artikel nutzen die Rechte von Beiträgen.
