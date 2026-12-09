# Support Captain – offene Aufgaben

Stand: 0.1.0-dev. Details und Begründungen stehen in `konzept.md`, die Entscheidungen in Abschnitt 9 „Entscheidungen der Inhaberin“ (E-S1 bis E-S6 entschieden am 09.12.2026).

## Erledigt (Phase 1–3, Core)

- [x] Wissensdatenbank: CPT `captain_kb`, Taxonomie `captain_kb_category` mit Icon/Farbe, Templates (Theme-Override), Live-Suche, Blöcke und Shortcodes
- [x] Tickets in eigenen Tabellen (`sc_tickets`, `sc_ticket_messages`, `sc_ticketmeta`), Migrator, Uninstaller (Daten nur auf Wunsch löschen)
- [x] Kundenportal mit Magic Links für Gäste (HMAC, rotierbar), Honeypot, Mindestzeit, Rate-Limit, PRG
- [x] Admin: Dashboard, Ticketliste mit Bulk-Aktionen, Ticketansicht, Einstellungen mit Pro-Hinweisen (S1)
- [x] REST `support-captain/v1`, öffentliche PHP-API `*_v1`, Hooks laut `docs/spec/api-v1.md`
- [x] Form Captain: Connector `support`, Aktion `support.create_ticket`, idempotent, KB-Deflection im Portal
- [x] Datenschutz: Exporter, Eraser (Anonymisierung), Textvorschlag
- [x] Smoke-Test auf WordPress 7.0 (SQLite): Aktivierung, Ticket/Antwort/Status, REST, Portal-Formular, Admin-Seiten, Form-Captain-Job
- [x] phpcs (WPCS 3) ohne Befund
- [x] E-S1: keine Grenze für Formulare (09.12.2026)
- [x] Dateianhänge: privater Ordner, Typ-/Größenprüfung, Auslieferung mit Rechteprüfung (Portal, Admin, REST, DSGVO)
- [x] Gespeicherte Antworten (Beitragstyp `sc_saved_reply`, Auswahl über dem Antwortfeld; Platzhalter per Filter = Pro)
- [x] Schema.org: `TechArticle`/`CollectionPage` + `BreadcrumbList`; schweigt bei Yoast, Rank Math, SEOPress, AIOSEO (kein `FAQPage`, siehe Klassenkommentar)
- [x] WooCommerce: Reiter „Support“ in „Mein Konto“, „Hilfe“-Knopf an Bestellungen, Bestellung im Ticket (geprüft auf Eigentum), Bestellkasten im Admin, HPOS-kompatibel
- [x] Abilities (lesend, MCP): `support-captain/search-knowledge-base`, `support-captain/get-ticket`
- [x] Tests in der CI: WordPress mit SQLite (`bin/test-env.sh`), 18 Integrationstests (`tests/integration/run.php`), HTTP-Smoke-Test (`tests/http/smoke.sh`)
- [x] POT (`bin/make-pot.php`) und Übersetzungen `de_DE` (Du), `de_DE_formal` (Sie), abgeleitet `de_AT`, `de_CH`, `de_CH_informal` (`bin/make-translations.php`, als .po/.mo/.l10n.php und JSON für den Block-Editor); die CI prüft, dass sie aktuell sind
- [x] Import: Awesome Support (Tickets, Antworten, Anhänge, Status, Priorität, Agent; geprüft am Quellcode) und Artikel aus beliebigem Beitragstyp (BetterDocs, weDocs, Heroic KB, Echo KB …) mit Kategoriebaum; stapelweise, idempotent, ohne Mails

## Phase 3b – Core

- [x] E-Mail-Eingang für ein Postfach (IMAP, E-S2): eigener IMAP-Client ohne ext-imap, Abruf per WP-Cron mit Sperre, Zuordnung über Ticketnummer im Betreff oder signierte Message-ID (In-Reply-To/References) plus Absenderprüfung, Agentenantworten per Mail, Zitate abschneiden, Schutz vor Auto-Replies, Bounces, Schleifen, Dubletten und Mailfluten; Passwort verschlüsselt; Fake-IMAP-Server im Integrationstest
- [x] Importer für Fluent Support (2.5.1), SupportCandy (3.5.8) und KB Support (1.7.4): Tickets, Antworten, interne Notizen (als interne Notiz, nicht öffentlich), Anhänge, Status, Priorität, Agent, Kunde; Daten in GMT. Geprüft am Quellcode (Tabellen aus den Migrationen bzw. dem Installer). Originalstatus, -priorität und Agent bleiben als Ticket-Meta (`import_status`, `import_priority`, `import_agent`). Tests legen die Original-Tabellen mit dem echten Schema an.
- [x] Gefunden mit den Browser-Tests und behoben: Block-Themes luden auf KB-Seiten keine Import-Map (JS-Fehler „@wordpress/interactivity“, Navigation ohne Funktion); Escape in der Live-Suche leerte zusätzlich das Suchfeld; doppelte ID „submit“ im Ticket-Admin
- [x] Import SupportCandy: archivierte Tickets (`psmsc_archived_tickets` mit `psmsc_archived_threads`; laut Quellcode 3.5.8 gleiche Spalten per `CREATE TABLE … LIKE` und gleiche ID) werden mit importiert, Ticket-Meta `import_archived`; Integrationstest
- [x] Import Fluent Support: Anhänge in Cloud-Speichern (Dropbox, Google Drive, S3, R2) werden über `full_url` mit `wp_safe_remote_get()` und Größenlimit geladen und wie jeder Anhang geprüft; ohne öffentliche URL übersprungen und im Import-Ergebnis gezählt (`files_remote_skipped`); Integrationstest mit simulierten Antworten
- [x] E2E im Browser (Playwright, `tests/e2e/run.js`): Klickstrecken für Agent, Block-Editor, Gast-Portal, Wissensdatenbank, Einstellungen; leichte Barrierefreiheitsprüfung; keine JS-Fehler und PHP-Meldungen. Läuft in der CI im Job „integration“

## Phase 4 – Pro-Add-on `support-captain-pro` (Repo `captain-pro`, Branch `claude/kind-faraday-arqloj`)

Alle acht Schlüssel sind gebaut und stehen auf „Freigabe der Inhaberin ausstehend“ (`hold`). Details: `captain-pro/docs/SUPPORT-PRO.md`, offene Punkte dort in `TODO.md` Abschnitt 50.

- [x] Grundgerüst nach Muster der übrigen Pro-Add-ons, Entitlement-Präfix `support.`, Katalogdatei, Preise 79/179/349 € (E-S3)
- [x] `support.workflow`: eigene Status mit Grundzustand, Prioritäten mit Farben, Zuweisung, Abteilungen, eingeschränkte Agenten, Kollisionserkennung
- [x] `support.replies`: Platzhalter, Ordner, Makros, Zuweisungsregeln (auch reihum)
- [x] Zähler für eingeschränkte Agenten: Filter `support_captain_ticket_count_args_v1` für Dashboard-Kacheln, Menü-Zahl und Statusfilter; „Neueste Aktivität“ über `support_captain_admin_ticket_query_v1` (SCP-07)
- [x] Makro ohne Antworttext: Feld im Detailkasten (`support_captain_admin_ticket_fields_v1`), angewendet in `support_captain_admin_ticket_saved_v1` nach Status und Priorität; kein neuer Hook nötig (SCP-09)
- [x] `support.mail`: bis zu 20 Postfächer, OAuth für Gmail und Microsoft 365 (XOAUTH2), E-Mail-Vorlagen
- [x] `support.sla`: Ziele je Priorität, Geschäftszeiten, Feiertage, Pausen, Eskalation, automatisches Schließen, CSAT, Berichte
- [x] `support.kb_plus`: Bewertungen, Inhaltsverzeichnis, interne Artikel, Inhaltslücken, Revisionen, WPML/Polylang
- [x] `support.forms`: eigene Felder, Uploads als Anhänge, Routing je Formular, Artikelvorschläge in Form Captain
- [x] `support.ai`: Antwortentwurf, Zusammenfassung, KB-Entwurf, KI-Chat mit Übergabe an ein Ticket (E-S5), schreibende Abilities; eigene Abstraktion mit WordPress AI Client als Rückfall (E-S4)
- [ ] Mehrere Wissensdatenbanken: nicht gebaut (bräuchte eigene Vorlagen, Permalinks und Suchbereiche je KB im Kern)
- [ ] Freigabe der Inhaberin, Suite-Bundle im Lizenzserver, Abgleich Präfix `support.` mit dem Tarifmerkmal `support.level`

## Phase 5 – Suite (`support.suite`)

- [x] Suite-Events `support.*` ohne personenbezogene Daten (R-5) an Workflow Captain: Ereignis-Actions `support_captain_event_ticket_*_v1` mit Payload `support_captain.event.v1` (`src/Integrations/SuiteEvents.php`), Importe lösen nichts aus; Integrationstests
- [x] Customer 360 (`support.suite`): WooCommerce, License Captain (Lizenzen mit Aktivierungen), Voucher Captain (alle Gutscheine des Kunden, Vertrag 1.12.0), Pass Captain (Mitgliedspässe, Tickets und Pässe je Käufer), Course Captain (Kurse und Fortschritt, Merkmal `learners.v1`), Review Captain (Bewertungen, Vertrag 1.4.0), Affiliate Captain (Partnerstatus)
- [x] Lösungsaktion Kulanz-Gutschein (Voucher Captain), protokolliert als interne Notiz
- [x] Lösungsaktionen „Lizenz zurücksetzen“ und „Pass verlängern“, Aktivierungen je Lizenz und Abschnitt „Tickets und Pässe“ (09.12.2026): License Captain Vertrag 1.1.0 (`LicenseReader::activations()`, `wplc_release_activations_v1()`), Pass Captain Vertrag 1.23.0 (`wpcap_get_customer_tickets()`, `wpcap_get_member_passes()`, `wpcap_extend_member_pass()` mit Vier-Augen-Regel)
- [x] Review Captain / Affiliate Captain in Customer 360
- [x] Eintrag der `support.*`-Ereignisse im Suite-Katalog von `wp-workflowmaster` (E-S6: ja): Spezifikation 1.1.0, Abschnitt 4.6.5, 6 Ereignisse; Adapter `SupportAdapter` in Workflow Captain Pro (captain-pro)
