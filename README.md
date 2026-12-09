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

Vorlagen überschreiben: Datei aus `templates/` nach `<theme>/support-captain/` kopieren (z. B. `kb/single.php`, `portal/ticket.php`).

## Entwicklung

```bash
composer install
```

```bash
composer lint && composer phpcs
```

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
