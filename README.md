# Support Captain (wp-supportmaster)

Support Captain verbindet Wissensdatenbank und Ticketsystem in WordPress: Artikel mit Kategorien und Unterkategorien, Live-Suche, ein Kundenportal (auch für Gäste über einen sicheren E-Mail-Link) und die Anbindung an Form Captain und die Captain Suite. Alle Daten bleiben in der eigenen Installation.

- **Support Captain (Free)** – dieses Repository, Slug `support-captain`, für WordPress.org vorgesehen. Kein Lizenzcode.
- **Support Captain Pro** – geplantes Add-on `support-captain-pro` in `hastla007/captain-pro` (Rechte-Präfix `support.`), nutzt nur die öffentlichen Erweiterungspunkte dieses Kerns.

## Dokumentation

| Thema | Datei |
|---|---|
| Produktkonzept, Marktanalyse, Free/Pro, Suite-Integration, Roadmap | [konzept.md](konzept.md) |
| Öffentliche API (Funktionen, Hooks, REST) | [docs/spec/api-v1.md](docs/spec/api-v1.md) |
| Offene Aufgaben | [TODO.md](TODO.md) |

## Voraussetzungen

WordPress 7.0+, PHP 8.5+, MySQL 9.7+ oder MariaDB 12.3+ (wie alle Captain-Plugins, Entscheidung 21). Form Captain ist optional (Vertrag ≥ 1.0.0).

## Schnellstart

1. Plugin aktivieren → *Support Captain → Dashboard* zeigt die Checkliste.
2. *KB-Kategorien* anlegen (Icon und Farbe je Kategorie), Artikel schreiben. Die Wissensdatenbank liegt unter `/knowledgebase/` (Slug in den Einstellungen).
3. Eine Seite mit `[support_captain_portal]` (oder dem Block „Ticket portal“) anlegen und in *Einstellungen → Tickets* als Portalseite wählen.
4. Optional: Form Captain → Integrationen → Connector „Support Captain“ aktivieren, im Formular die Aktion „Create support ticket“ hinzufügen.

Shortcodes: `[support_captain_kb]`, `[support_captain_kb_search]`, `[support_captain_portal]` – jeweils auch als Block.

Vorlagen überschreiben: Datei aus `templates/` nach `<theme>/support-captain/` kopieren (z. B. `kb/single.php`, `portal/ticket.php`). Ganzseitige Vorlagen rufen immer `Template::header()` und `Template::footer()` als Paar auf: In Block-Themes wird die Seite dazwischen gepuffert und erst nach `wp_head()` ausgegeben, damit Styles und Script-Module der Blöcke (z. B. die Navigation) im Kopf stehen.

## Entwicklung

```bash
composer install
```

```bash
composer lint && composer phpcs
```

### Tests

`bin/test-env.sh` legt ein WordPress mit SQLite an und kopiert das Plugin hinein (Admin: `admin` / `password`). Darauf laufen drei Testarten:

```bash
bin/test-env.sh /tmp/sc-wp                       # einmalig (SITE_URL=http://localhost:<Port> für einen anderen Port)
php tests/integration/run.php /tmp/sc-wp         # Integration: Dienste, REST, Importer
tests/http/smoke.sh /tmp/sc-wp                   # HTTP: Formulare, Magic Link, Downloads (PORT=…)
node tests/e2e/run.js /tmp/sc-wp                 # Browser: Klickstrecken mit Playwright/Chromium (PORT=…)
```

`composer test` führt alles nacheinander aus. Für die Browser-Tests braucht es Node 18+ und Playwright mit Chromium (`npm i -g playwright && npx playwright install --with-deps chromium`, oder ein vorhandenes Playwright). Die Testdaten legt `tests/e2e/seed.php` an; ein Must-Use-Plugin hält die Test-Site offline (keine Update-Prüfung, keine Avatare). Bei Fehlschlägen liegen Screenshots in `tests/e2e/artifacts/`. `ONLY='portal'` führt nur passende Tests aus, `HEADED=1 SLOWMO=200` zeigt den Browser.

Abgedeckt: Agent (Login, Übersicht, Ticketliste, Ticket, gespeicherte Antwort, Anhang, Status, Fehler mit Entwurf), Block-Editor (Blöcke über den Inserter einfügen, veröffentlichen, Frontend), Kundenportal als Gast (Ticket mit Anhang, Honeypot und Mindestzeit, Magic Link, Antwort, Schließen, Artikelvorschläge), Wissensdatenbank (Live-Suche mit Tastatur und ARIA, Kategorie, Artikel), Einstellungen und Import, leichte Barrierefreiheitsprüfung (Labels, doppelte IDs, ARIA-Verweise), JS-Fehler in der Konsole und PHP-Meldungen.

## Struktur

```
support-captain.php   Bootstrap
includes/             öffentliche Vertragsfunktionen (support_captain_*_v1)
src/                  Klassen (Namespace SupportCaptain\, PSR-4)
templates/            KB- und Portal-Vorlagen (im Theme überschreibbar)
blocks/               block.json der drei dynamischen Blöcke
assets/               CSS und JavaScript ohne Build-Schritt
docs/                 Spezifikation
```

## Lizenz

GPL-2.0-or-later.
