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

- [ ] E-Mail-Eingang für ein Postfach (IMAP) (E-S2: in Free entschieden), Zuordnung über die Ticketnummer im Betreff
- [x] Importer für Fluent Support (2.5.1), SupportCandy (3.5.8) und KB Support (1.7.4): Tickets, Antworten, interne Notizen (als interne Notiz, nicht öffentlich), Anhänge, Status, Priorität, Agent, Kunde; Daten in GMT. Geprüft am Quellcode (Tabellen aus den Migrationen bzw. dem Installer). Originalstatus, -priorität und Agent bleiben als Ticket-Meta (`import_status`, `import_priority`, `import_agent`). Tests legen die Original-Tabellen mit dem echten Schema an.
- [x] Gefunden mit den Browser-Tests und behoben: Block-Themes luden auf KB-Seiten keine Import-Map (JS-Fehler „@wordpress/interactivity“, Navigation ohne Funktion); Escape in der Live-Suche leerte zusätzlich das Suchfeld; doppelte ID „submit“ im Ticket-Admin
- [ ] Import SupportCandy: archivierte Tickets (`psmsc_archived_tickets`) werden nicht gelesen
- [ ] Import Fluent Support: Anhänge in Cloud-Speichern (Dropbox, Google Drive …) werden übersprungen (kein lokaler Pfad)
- [x] E2E im Browser (Playwright, `tests/e2e/run.js`): Klickstrecken für Agent, Block-Editor, Gast-Portal, Wissensdatenbank, Einstellungen; leichte Barrierefreiheitsprüfung; keine JS-Fehler und PHP-Meldungen. Läuft in der CI im Job „integration“

## Phase 4 – Pro-Add-on `support-captain-pro` (Repo `captain-pro`)

- [ ] Grundgerüst nach Muster der übrigen Pro-Add-ons, Entitlement-Präfix `support.`
- [ ] `support.replies`: Textbausteine mit Variablen, interne Notizen, Zuweisungsregeln
- [ ] `support.mail`: mehrere Postfächer, E-Mail-Antworten in Tickets, Templates
- [ ] `support.sla`: SLA-Regeln, Eskalation, Geschäftszeiten (über Workflow Captain)
- [ ] `support.kb_plus`: Versionen, interne Artikel, Mehrsprachigkeit, Analytics
- [ ] `support.forms`: eigene Felder und Datei-Uploads im Ticket, bedingtes Routing pro Formular
- [ ] `support.ai`: Antwortvorschläge, Zusammenfassung, KB-Entwürfe – eigene schmale Abstraktion für OpenAI-kompatible Endpunkte (eigener Schlüssel, lokales Modell), WordPress AI Client als Rückfall (E-S4)
- [ ] Eigene Status mit Basiszustand, Abteilungen, Agenten-Berechtigungen

## Phase 5 – Suite (`support.suite`)

- [ ] Suite-Events `support.*` ohne personenbezogene Daten (R-5) an Workflow Captain
- [ ] Customer 360: Bestellungen (WooCommerce), Lizenzen (License Captain), Kurse, Pässe, Gutscheine
- [ ] Lösungsaktionen aus dem Ticket: Lizenz zurücksetzen, Kulanz-Gutschein (Voucher Captain), Pass verlängern
- [ ] Review Captain / Affiliate Captain gemäß Integrationstabelle (P3)
- [ ] Eintrag der `support.*`-Ereignisse im Suite-Katalog von `wp-workflowmaster` (E-S6: ja)
