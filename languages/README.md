# Übersetzungen

Textdomain `support-captain`, Domain Path `/languages`. Deutsch gibt es wie in der Suite in zwei Fassungen: `de_DE` („du“) und `de_DE_formal` („Sie“). Daraus entstehen automatisch `de_AT` (wie `de_DE`) sowie `de_CH` (Sie) und `de_CH_informal` (du); in den beiden Schweizer Fassungen steht „ss“ statt „ß“.

## Ablauf

```bash
composer i18n
```

Das führt zwei Skripte aus. Beide brauchen nur PHP, kein WP-CLI und kein gettext.

1. `bin/make-pot.php` liest alle Übersetzungsaufrufe in `src/`, `includes/`, `templates/`, `assets/js/` und den `block.json`-Dateien sowie den Plugin-Kopf. Es schreibt `support-captain.pot`.
2. `bin/make-translations.php` baut aus der POT und den Wörterbüchern in `source/` die Dateien für jede Sprache:
   - `.po` für Übersetzungswerkzeuge;
   - `.mo` für WordPress vor 6.5;
   - `.l10n.php`, das schnellere Format ab WordPress 6.5;
   - `support-captain-<locale>-<md5>.json` für die Texte im Block-Editor (`wp_set_script_translations`).

Das zweite Skript bricht ab, wenn
- ein String der POT keine Übersetzung hat,
- ein Wörterbuch einen String enthält, den es im Code nicht mehr gibt,
- oder sich die Platzhalter (`%s`, `%1$d` …) unterscheiden.

Die CI führt `composer i18n` aus und schlägt fehl, wenn danach Dateien in `languages/` abweichen.

## Texte ändern

- **Neuer oder geänderter englischer Text im Code:** `composer i18n` ausführen. Das Skript nennt jeden fehlenden Eintrag. Diesen in `source/de_DE.php` ergänzen, alte Schlüssel entfernen. Spricht der Text die Leserin oder den Leser an, gehört er zusätzlich in `source/de_DE_formal.php`.
- **Aufbau der Wörterbücher:**
  - Schlüssel ist der englische Text.
  - Texte mit Kontext haben den Schlüssel `"Kontext\x04Text"`.
  - Pluralformen stehen als Liste `[Einzahl, Mehrzahl]`.
- **Die Sie-Fassung** enthält nur die Einträge, die sich von der Du-Fassung unterscheiden.
- **Die erzeugten Dateien** werden nicht von Hand bearbeitet.
