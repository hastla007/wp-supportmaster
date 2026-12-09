# Öffentliche API v1 – Support Captain

Vertragskonstante: `SUPPORT_CAPTAIN_CONTRACT_VERSION` = `1.0.0` (SemVer, unabhängig von der Plugin-Version, Suite-Spezifikation R-3.1). Innerhalb von MAJOR 1 nur additive Änderungen; Abkündigung mindestens zwei MINOR-Versionen **und** sechs Monate mit `do_action_deprecated()` (R-3.7). Öffentlich sind nur die hier genannten Funktionen, Hooks (Suffix `_v1`) und REST-Routen; Klassen, Tabellen und Optionen sind intern.

## Lebenszyklus

| Hook | Art | Seit | Argumente |
|---|---|---|---|
| `support_captain_loaded_v1` | action | 1.0.0 | `string $contract_version` – `plugins_loaded` Prio 20; Add-ons registrieren sich hier |
| `support_captain_admin_menu_built_v1` | action | 1.0.0 | `string $parent_slug` (`support-captain`) |

## Ereignisse (nach dem Schreiben, Autocommit)

| Action | Seit | Argumente | Suite-Ereignis (Entwurf) |
|---|---|---|---|
| `support_captain_ticket_created_v1` | 1.0.0 | `array $ticket` (DTO), `array $context` (`access_url`, `message`) | `support.ticket.created` |
| `support_captain_reply_added_v1` | 1.0.0 | `array $message` (DTO), `array $ticket` (DTO) | `support.ticket.replied` |
| `support_captain_ticket_status_changed_v1` | 1.0.0 | `int $ticket_id`, `string $old`, `string $new`, `?int $actor_id` | `support.ticket.status_changed` |
| `support_captain_ticket_deleted_v1` | 1.0.0 | `int $ticket_id` | `support.ticket.deleted` |
| `support_captain_ticket_anonymized_v1` | 1.0.0 | `int $ticket_id` (Löschanfrage nach DSGVO) | – |
| `support_captain_kb_search_missed_v1` | 1.0.0 | `string $term`, `string $origin` (`search`, `rest`, `deflection`, `ability`) | – (Pro: Inhaltslücken) |

**Datenschutz für Adapter:** Ticket- und Nachrichten-DTO enthalten Betreff, Text, Name und E-Mail-Adresse, `$context['access_url']` den Magic Link. Ein Suite-Adapter reicht davon **nichts** weiter (R-5); erlaubte Felder: `konzept.md` Abschnitt 5.4.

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
support_captain_search_kb_v1( string $term, int $limit = 5, string $origin = 'search' ): array
support_captain_ticket_url_v1( int $id, bool $with_key = false ): string
support_captain_get_ticket_meta_v1( int $id, string $key ): string           // z. B. 'wc_order_id'
support_captain_update_ticket_meta_v1( int $id, string $key, string $value ): bool
```

Importierte Tickets (seit 1.0.0): `source` = `import`, `source_ref` = `<quelle>:<ID im alten Helpdesk>` mit den Quellen `awesome_support`, `fluent_support`, `supportcandy` und `kb_support`. Die Ticket-Meta `import_status`, `import_priority` und `import_agent` hält die Originalwerte (Status, Priorität, Agent als Name mit E-Mail), soweit das alte Helpdesk sie kennt. Interne Notizen des alten Helpdesks sind interne Nachrichten (`is_internal`).

Fehlercodes: `invalid_email`, `missing_subject`, `missing_message`, `storage_failed`, `ticket_not_found`, `ticket_closed`, `invalid_status`, `invalid_priority`, `invalid_request`, `attachments_disabled`, `too_many_files`, `upload_failed`, `file_too_large`, `file_type`.

## Filter

| Filter | Seit | Argumente → Rückgabe | Zweck |
|---|---|---|---|
| `support_captain_ticket_statuses_v1` | 1.0.0 | `array $statuses` → `key => {label, base}` | eigene Status (Pro); `base` ∈ `open`, `in_progress`, `closed`; Kern-Status bleiben |
| `support_captain_ticket_priorities_v1` | 1.0.0 | `array $priorities` → `key => label` | eigene Prioritäten (Pro) |
| `support_captain_ticket_routing_v1` | 1.0.0 | `array {priority, department, assignee_id, status}`, `array $input` → gleiche Form | Routing neuer Tickets (Pro; Form-Captain-Werte in `$input['fields']`) |
| `support_captain_ticket_number_v1` | 1.0.0 | `string $number`, `int $id` → Anzeige-Nummer | z. B. `SC-2026-0012` |
| `support_captain_internal_notes_enabled_v1` | 1.0.0 | `bool false` → bool | Pro schaltet interne Notizen frei |
| `support_captain_mail_v1` | 1.0.0 | `array {to, subject, body, headers, attachments}`, `string $kind`, `array $ticket` → Mail (leeres `to` bricht ab) | HTML-Layout, Antwortadresse fürs Piping |
| `support_captain_form_mapping_v1` | 1.0.0 | `array $mapping` → Mapping der Aktion `support.create_ticket` | eigene Felder (Pro) |
| `support_captain_kb_search_args_v1` | 1.0.0 | `array $args`, `string $term`, `string $origin` → WP_Query-Argumente | private Artikel, Gewichtung |
| `support_captain_kb_search_results_v1` | 1.0.0 | `array $results`, `string $term`, `string $origin` → Ergebnisse | |
| `support_captain_kb_article_visible_v1` | 1.0.0 | `bool $visible`, `WP_Post $post` → bool | private Artikel (Pro) |
| `support_captain_template_v1` | 1.0.0 | `string $file`, `string $name` → Pfad | Vorlagen umleiten |
| `support_captain_setting_{key}_v1` | 1.0.0 | `mixed $value` → Wert | Regel S2: der Filter gewinnt, danach Bereichsprüfung |
| `support_captain_settings_fields_v1` | 1.0.0 | `array $fields` (Reiter → Felder mit `get`/`set`) | echte Einstellungsfelder von Add-ons |
| `support_captain_settings_covered_hints_v1` | 1.0.0 | `string[]` → IDs der Pro-Hinweiszeilen, die ein Add-on abdeckt | Regel S1 |
| `support_captain_admin_ticket_query_v1` | 1.0.0 | `array $args` → Argumente der Admin-Liste | „Mir zugewiesen“ |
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

## Ausgabe-Actions (UI-Erweiterung)

| Action | Seit | Argumente |
|---|---|---|
| `support_captain_admin_ticket_sidebar_v1` | 1.0.0 | `array $ticket` – Customer 360 (Pro) |
| `support_captain_admin_ticket_fields_v1` | 1.0.0 | `array $ticket` – Felder im Detailkasten (Zuweisung, Abteilung) |
| `support_captain_admin_ticket_saved_v1` | 1.0.0 | `int $ticket_id` – Detailkasten gespeichert (Nonce und Recht geprüft) |
| `support_captain_admin_reply_tools_v1` | 1.0.0 | `array $ticket` – über dem Antwortfeld (gespeicherte Antworten, KI-Entwurf, Kollision) |
| `support_captain_dashboard_v1` | 1.0.0 | – (Berichte) |
| `support_captain_portal_new_fields_v1` | 1.0.0 | `array $args` – zusätzliche Felder im Portal-Formular |
| `support_captain_kb_before_article_v1` | 1.0.0 | `WP_Post $post` (Inhaltsverzeichnis) |
| `support_captain_kb_after_article_v1` | 1.0.0 | `WP_Post $post` („War das hilfreich?“) |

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

Connector `support`, Aktion `support.create_ticket` (Vertrag Form Captain `^1.0`, Ereignis `entry_created`). Mapping: `email` (Pflicht), `name`, `subject`, `message` (Pflicht), `priority`. Einstellungen: `priority`, `default_subject`. Keine Begrenzung der Formularanzahl (E-S1). Idempotenz: `source_ref` = Idempotency-Key von Form Captain. Ergebniscodes: `created`, `already_created`, `test_ok`, `invalid_input`, `missing_idempotency_key`, `storage_failed` (retry).

## Capabilities

`support_captain_handle_tickets`, `support_captain_delete_tickets`, `support_captain_manage_settings`; Rolle `support_captain_agent`. KB-Artikel nutzen die Rechte von Beiträgen.
