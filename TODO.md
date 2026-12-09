# Support Captain – offene Aufgaben

Stand: 0.1.0-dev. Details und Begründungen stehen in `konzept.md`, offene Entscheidungen in Abschnitt „Offene Entscheidungen“ (E-S1 bis E-S6).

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

## Phase 3b – Core

- [ ] Dateianhänge (eigener geschützter Upload-Ordner, Größen-/Typ-Whitelist, Auslieferung über PHP mit Rechteprüfung)
- [ ] Einfache Textbausteine (ohne Variablen; Variablen und Ordner = Pro `support.replies`)
- [ ] WooCommerce: Tab „Support“ in „Mein Konto“, Bestellnummer im Ticket
- [ ] Schema.org (`FAQPage`/`Article`) für KB-Artikel
- [ ] Artikel-Feedback („War das hilfreich?“) und Statistik „Suche ohne Treffer“
- [ ] E-Mail-Eingang für ein Postfach (IMAP) – abhängig von Entscheidung E-S2
- [ ] Importer: Fluent Support, SupportCandy, Awesome Support (Tickets) und BetterDocs/weDocs (KB)
- [ ] MCP-Ability (nur lesend): KB durchsuchen, Ticketstatus abfragen
- [ ] Linked-Forms-Limit: Entscheidung E-S1 umsetzen (Empfehlung: Limit aufheben)
- [ ] Integrationstests (WP-Testsuite) und E2E (Playwright) in der CI
- [ ] POT-Datei, Übersetzungen `de_DE` (Du) und `de_DE_formal` (Sie)

## Phase 4 – Pro-Add-on `support-captain-pro` (Repo `captain-pro`)

- [ ] Grundgerüst nach Muster der übrigen Pro-Add-ons, Entitlement-Präfix `support.`
- [ ] `support.replies`: Textbausteine mit Variablen, interne Notizen, Zuweisungsregeln
- [ ] `support.mail`: mehrere Postfächer, E-Mail-Antworten in Tickets, Templates
- [ ] `support.sla`: SLA-Regeln, Eskalation, Geschäftszeiten (über Workflow Captain)
- [ ] `support.kb_plus`: Versionen, interne Artikel, Mehrsprachigkeit, Analytics
- [ ] `support.forms`: beliebig viele Formulare, bedingtes Routing pro Formular
- [ ] `support.ai`: Antwortvorschläge, Zusammenfassung, KB-Entwürfe – BYOK und lokale Modelle (E-S4)
- [ ] Eigene Status mit Basiszustand, Abteilungen, Agenten-Berechtigungen

## Phase 5 – Suite (`support.suite`)

- [ ] Suite-Events `support.*` ohne personenbezogene Daten (R-5) an Workflow Captain
- [ ] Customer 360: Bestellungen (WooCommerce), Lizenzen (License Captain), Kurse, Pässe, Gutscheine
- [ ] Lösungsaktionen aus dem Ticket: Lizenz zurücksetzen, Kulanz-Gutschein (Voucher Captain), Pass verlängern
- [ ] Review Captain / Affiliate Captain gemäß Integrationstabelle (P3)
- [ ] Eintrag im Suite-Katalog (E-S6)
