# Support Captain – Produktkonzept

Stand: 09.12.2026 · Repository `hastla007/wp-supportmaster` · Slug, Textdomain und Ordner: `support-captain` · Pro-Add-on: `support-captain-pro` in `hastla007/captain-pro` (Rechte-Präfix `support.`)

Support Captain ist Wissensdatenbank (KB) und Ticketsystem in einem WordPress-Plugin, mit Kundenportal, Live-Suche und der Anbindung an Form Captain und die übrige Captain Suite. Die Daten bleiben in der eigenen WordPress-Datenbank.

---

## 1. Positionierung in einem Satz

> **Ein Plugin, ein Datenmodell:** Wissensdatenbank und Tickets gehören zusammen. Support Captain beantwortet Fragen zuerst aus der Wissensdatenbank und erst danach mit einem Ticket. Es kennt den Kunden über die ganze Captain Suite: Bestellungen, Gutscheine, Tickets für Veranstaltungen, Lizenzen und Kurse. Alles läuft DSGVO-konform in der eigenen WordPress-Installation, auch die KI.

---

## 2. Markt und Wettbewerb (Recherche vom 09.12.2026)

**Wie belastbar die Zahlen sind:** Die Werte stammen aus Such-Snippets und Drittquellen. Die Herstellerseiten waren aus der Arbeitsumgebung nicht direkt erreichbar. Im Dezember verzerren Black-Friday-Aktionen viele Preise, deshalb sind Listen- und Aktionspreise getrennt angegeben. Vor einer Preisentscheidung live gegenprüfen (siehe Abschnitt 10).

### 2.1 Wettbewerber

| Produkt | Typ | Verbreitung | Pro-Preis / Jahr (Liste) | Stärken | Schwächen |
|---|---|---|---|---|---|
| **Fluent Support** | Tickets | 10.000+, ★ 4,6 | 129 $ (1) · 249 $ (5) · 399 $ (50) | Marktführer bei modernen Plugins; 2.0 (02/2026) mit Inbox und Automationen; Suite mit FluentCRM und Fluent Forms; KI-Entwürfe; WooCommerce, EDD, LearnDash | keine eigene KB, kein Chat, schwaches Kundenportal |
| **SupportCandy** | Tickets | 10.000–20.000, ★ 4,9 | 79 $ (1) · 149 $ (5) · 299 $ (20), alle Add-ons | günstiges Komplettpaket, SLA, Workflows, Zufriedenheitsumfrage, KI-Chatbot | keine eigene KB |
| **Awesome Support** | Tickets | 6.000–8.000, ★ 3,5 | ca. 149 $ je Add-on | viele Add-ons | Bugs, langsame Entwicklung, teuer durch Zersplitterung, Kunden wandern ab |
| **JS Help Desk** | Tickets | ca. 8.000, ★ 3,8 | ca. 49 $ je Add-on | über 35 Add-ons, bezahlter Support | KI über eine fremde Cloud (DSGVO), kostenlose Version eingeschränkt |
| **KB Support** | KB und Tickets | seit 04/2025 auf wp.org **geschlossen** | – | war das einzige kostenlose Plugin mit KB und Tickets | **Nische verwaist** |
| **BetterDocs** | KB | 30.000+, ★ 4,8 | 69 $ (1) · 149 $ (unbegrenzt) + KI-Add-on ca. 69 $ | Vorlagen, Instant Answers, Analytics | kein Ticketsystem, KI kostet doppelt |
| **Heroic KB** | KB | ca. 32.000 Nutzer (nur Premium) | 169 / 349 / 599 $ | KB, Inbox und Chatbot (HelpJet) | auf drei teure Produkte verteilt |
| **Echo KB** | KB | 10.000+, ★ 4,8 | 105 $ Basic | KI-Chat und KI-Suche kostenlos mit eigenem Schlüssel | kein Ticketsystem |
| **weDocs** | KB | ca. 4.000 | 39–149 $ | KI-Autor, **MCP für Claude und ChatGPT** (Pro) | klein, kein Ticketsystem |
| Help Scout / Zendesk / Freshdesk | SaaS | – | 19–169 $ **je Agent und Monat**, dazu KI je Lösung (0,75–2 $) | Kanäle, Reife | teuer, Daten beim Anbieter, EU-Hosting nur in manchen Tarifen |
| **Zammad** (DACH-Maßstab) | SaaS oder selbst gehostet | – | 7–25 € je Agent und Monat, KI 0,03 € je Aufruf | deutscher Anbieter, Open Source | eigenes System neben WordPress |

### 2.2 Erkenntnisse

1. **KB und Tickets in einem kostenlosen Produkt bietet derzeit niemand.** Ticket-Plugins (Fluent, SupportCandy) haben keine KB, KB-Plugins (BetterDocs, Echo, Heroic) kein Ticketsystem. KB Support ist geschlossen. Wer heute beides will, kombiniert etwa Fluent und BetterDocs für rund 200 $ im Jahr.
2. **Mindeststandard 2026:** Kundenportal, gespeicherte Antworten, interne Notizen, E-Mail-Piping, Automationen, SLA, WooCommerce-Kontext, Berichte, KI-Antwortentwurf und KI-Chatbot auf Basis der KB.
3. **KI wird mit eigenem Schlüssel abgerechnet (BYOK).** Echo bietet KI kostenlos mit eigenem Schlüssel an, BetterDocs verlangt sie doppelt bezahlt und wird dafür kritisiert. KI als eigener Aufpreis ist schwer zu verkaufen.
4. **Neu sind KI-Agenten und MCP.** WordPress hat seit 6.9 die Abilities API und den MCP-Adapter. Unter den Wettbewerbern bietet bisher nur weDocs MCP an.
5. **DACH und DSGVO besetzt kein WordPress-Anbieter.** Die großen Plugins kommen aus den USA oder Bangladesch, und deutsche Übersetzungen stammen von der Community.
6. **SaaS rechnet je Agent ab.** 5 Agenten kosten bei Help Scout etwa 1.500 $ im Jahr plus KI, bei Zendesk etwa 6.900 $. Ein Plugin mit Pauschalpreis und unbegrenzt vielen Agenten ist dagegen das stärkste Argument der ganzen Kategorie.

---

## 3. Alleinstellungsmerkmale (USP)

| # | USP | Wer das sonst kann |
|---|---|---|
| U1 | **KB und Tickets nativ in einem Plugin:** Artikelvorschläge im Ticketformular (Deflection), ein Ticket mit einem Klick als KB-Artikel speichern, Suchbegriffe ohne Treffer als Hinweis auf Inhaltslücken | niemand (früher KB Support) |
| U2 | **Kundenansicht über die ganze Suite (Customer 360):** Bestellungen, Gutscheine, Tickets für Veranstaltungen, Lizenzen, Kurse, Bewertungen und Formulareinträge in der Seitenleiste des Tickets | Fluent nur WooCommerce, EDD und LearnDash |
| U3 | **Lösung direkt aus dem Ticket:** Kulanz-Gutschein ausstellen, Veranstaltungsticket erneut senden, Lizenz verlängern oder Aktivierungen zurücksetzen, Kurszugang freischalten | niemand |
| U4 | **DSGVO und EU zuerst:** Löschfristen, Anonymisierung, Auskunft und Löschung über die WordPress-Datenschutzwerkzeuge, Protokoll der Daten, die an eine KI gingen, kein Auftragsverarbeitungsvertrag nötig | niemand vermarktet das gezielt |
| U5 | **Souveräne KI:** eigener Schlüssel oder lokales Modell (Mistral, Azure OpenAI EU, OpenAI EU-Residenz, Ollama oder vLLM über OpenAI-kompatible Endpunkte), Suche in der eigenen KB ohne Vektor-Cloud, keine Gebühr je Lösung | Echo teilweise |
| U6 | **MCP-Abilities:** KI-Agenten wie Claude dürfen Tickets anlegen, die KB durchsuchen und den Status abfragen, nach Rechten begrenzt | weDocs (nur KB) |
| U7 | **Deutsch in Du- und Sie-Form, AT- und CH-Varianten**, deutsche Doku, Rechnung in EUR | niemand |
| U8 | **Starke kostenlose Version ohne künstliche Grenzen** (Suite-Regel vom 13.11.2026) | Fluent und SupportCandy sind in der kostenlosen Version deutlich dünner |

---

## 4. Funktionsumfang

Legende: ✅ gebaut (Version 0.1.0) · 🟡 geplant für den Kern · 🔷 Pro (`support-captain-pro`) · 🔗 braucht ein weiteres Captain-Plugin

### 4.1 Knowledge Base

| Funktion | Free | Pro |
|---|---|---|
| Post Type `captain_kb` mit hierarchischer Taxonomie `captain_kb_category` (Kategorien und Unterkategorien), Icon und Farbe je Kategorie | ✅ | |
| Vorlagen für Startseite, Kategorie und Artikel, im Theme überschreibbar (`<theme>/support-captain/…`), klassische und Block-Themes | ✅ | |
| Live-Suche (AJAX, REST, barrierearm als Combobox), Shortcodes und Blöcke | ✅ | |
| Brotkrümel, ähnliche Artikel, Box „Noch Fragen?“ mit Link zum Portal | ✅ | |
| Schema.org `TechArticle` und `BreadcrumbList` (aus, sobald ein SEO-Plugin aktiv ist; `FAQPage` bewusst nicht, Google zeigt FAQ-Ergebnisse nur noch für wenige Websites) | ✅ | |
| Import aus BetterDocs, Echo KB, weDocs und KB Support | 🟡 | |
| Bewertung „War das hilfreich?“ mit Statistik | | 🔷 |
| Automatisches Inhaltsverzeichnis, Glossar | | 🔷 |
| Interne oder private Artikel (eingeloggte Nutzer, Rollen, Kunden eines Produkts 🔗) | | 🔷 |
| Inhaltslücken: Suchbegriffe ohne Treffer, Artikel mit vielen „Nein“-Stimmen | | 🔷 |
| KI-Autor: Artikelentwurf aus einem gelösten Ticket | | 🔷 |
| Mehrere Wissensdatenbanken (z. B. je Produkt) | | 🔷 |

### 4.2 Tickets und Portal

| Funktion | Free | Pro |
|---|---|---|
| Eigene Tabellen `sc_tickets`, `sc_ticket_messages` und `sc_ticketmeta` (Metadaten-API von WordPress) | ✅ | |
| Kundenportal: eigene Tickets, neues Ticket, Antworten, Schließen; Gäste über einen Magic Link (HMAC, rotierbar), Links per E-Mail anfordern | ✅ | |
| Status Offen, In Bearbeitung, Geschlossen; Prioritäten Niedrig, Normal, Hoch | ✅ | |
| Artikelvorschläge beim Tippen des Betreffs im Portal | ✅ | |
| Admin: Liste mit Ansichten, Suche und Sammelaktionen, Ticketansicht mit Verlauf, Antwort, Status und Priorität, weitere Tickets desselben Kunden | ✅ | |
| Rolle „Support-Agent“ und eigene Capabilities | ✅ | |
| E-Mails: neues Ticket und neue Antwort an Team und Kunden, filterbar | ✅ | |
| Schutz vor Spam: Honeypot, Mindestzeit, Ratenbegrenzung, Nonces, kein Caching persönlicher Seiten | ✅ | |
| REST-API `support-captain/v1` und PHP-Vertrag `support_captain_*_v1` | ✅ | |
| Datenschutz: Export und Löschung (Anonymisierung) über die WordPress-Werkzeuge, Text für die Datenschutzerklärung | ✅ | |
| Gespeicherte Antworten (einfach, ohne Platzhalter) | 🟡 | |
| Dateianhänge (privater Upload-Ordner) | 🟡 | |
| **E-Mail-Piping für 1 Postfach (IMAP)**: eigener IMAP-Client (ohne ext-imap), Zuordnung über Ticketnummer oder Antwort-Header, Absenderprüfung, Schutz vor Auto-Replies und Schleifen | ✅ (E-S2) | mehrere Postfächer, Gmail/M365 per OAuth 🔷 |
| Eigene Status und Prioritäten (mit Grundzustand) | | 🔷 |
| Interne Notizen (der Kern hält das Feld `is_internal` schon vor) | | 🔷 |
| Zuweisung an Agenten und Teams, Kollisionserkennung | | 🔷 |
| Gespeicherte Antworten mit Platzhaltern, Makros | | 🔷 |
| Automatisches Schließen, SLA mit Eskalation | | 🔷 (Engine über Workflow Captain 🔗) |
| Zufriedenheitsumfrage (CSAT) nach dem Schließen | | 🔷 |
| Berichte: Antwortzeiten, Leistung je Agent, Volumen je Kanal | | 🔷 |
| KI-Antwortentwurf und Zusammenfassung aus der KB (eigener Schlüssel oder lokales Modell) | | 🔷 |
| KI-Chat-Widget mit Übergabe an ein Ticket | | 🔷 |
| MCP-Abilities (Ticket anlegen, KB durchsuchen, Status abfragen) | ✅ lesend: KB-Suche, Ticket abfragen | schreibende Abilities 🔷 |
| Bezahlter Support (Ticket-Kontingente über WooCommerce) | | 🔷 🔗 |
| Import aus Awesome Support, SupportCandy, Fluent Support und KB Support | ✅ | |
| Benachrichtigungen an Slack, Teams und Telegram | | 🔷 (über Workflow Captain 🔗) |

### 4.3 Form Captain

| Funktion | Free | Pro |
|---|---|---|
| Connector `support` mit der Formularaktion `support.create_ticket` (idempotent, läuft im Worker von Form Captain) | ✅ | |
| Feldzuordnung: E-Mail, Name, Betreff, Nachricht, Priorität | ✅ | |
| Beliebig viele Formulare (Entscheidung E-S1, 09.12.2026) | ✅ | |
| Eigene Felder, Abteilung, Anhänge (Uploads von Form Captain Pro) | | 🔷 |
| Bedingtes Routing (Priorität, Abteilung, Agent) über `support_captain_ticket_routing_v1` | | 🔷 |
| Artikelvorschläge im Form-Captain-Formular (Deflection) | | 🔷 |

---

## 5. Integration in die Captain Suite

### 5.1 Grundregeln (gelten für alle Captains)

- **Kern frei, Lizenz nur im Add-on:** kein Lizenzcode im Kern (Entscheidung vom 13.11.2026). Pro-Hinweise im Kern nur als graue Hinweiszeile, die der Betreiber ausblenden kann (S1). Einstellungen mit Filter, der Filter gewinnt (S2).
- **Jeder Kern bleibt Eigentümer seiner Daten.** Support Captain liest keine fremden Tabellen und spricht andere Plugins nur über deren öffentliche Verträge an (`*_v1`-Funktionen, Hooks, Connector-Registry).
- **Vertragskonstante** `SUPPORT_CAPTAIN_CONTRACT_VERSION` (SemVer, R-3.1 der Suite-Spezifikation) und eine Seit-Tabelle der Hooks ([docs/spec/api-v1.md](docs/spec/api-v1.md)).
- **Adapter liegen nur in Add-ons (D7).** Eine Verbindung zwischen zwei Produkten braucht die Pro-Lizenz beider Produkte (D6): Support Captain Pro plus die Pro-Lizenz des anderen Add-ons. Die Ausnahme ist Form Captain: Der Kern-Connector nutzt den öffentlichen Connector-Vertrag von Form Captain und braucht keine Lizenz.
- **Suite-Ereignisse `support.*`** stehen seit dem 09.12.2026 in `wp-workflowmaster/docs/SPEC-suite-events.md` (Abschnitt 4.6.5, Spezifikation 1.1.0, E-S6). In Ereignisse gehen keine personenbezogenen Daten: kein Betreff, kein Text, kein Name, keine E-Mail-Adresse (R-5).

### 5.2 Zusammenspiel je Plugin

| Plugin | Wie es zusammenspielt | Richtung | Wo der Code liegt | Priorität |
|---|---|---|---|---|
| **Form Captain** | Jedes Formular kann ein Ticket anlegen (Aktion „Support-Ticket erstellen“). Pro: Routing, Anhänge, Artikelvorschläge im Formular, eigene Felder. Die Vorlage „Support“ von Form Captain wird zum Ticketformular. Löscht Form Captain einen Eintrag, entfernt das Ticket die Verknüpfung | Form → Support | Kern-Connector in Support Captain ✅, erweitert in Support Captain Pro | **P1** |
| **Workflow Captain** | Support als Provider: Ereignisse `support.ticket.created`, `.replied`, `.status_changed`, `.closed`, `.reopened`, `.deleted` (Katalog 4.6.5, Spezifikation 1.1.0). Befehle `support.ticket.create`, `support.ticket.set_status`, `support.ticket.add_note`. Workflow Captain übernimmt SLA-Eskalation, automatisches Schließen, Folge-Mails sowie Slack, Teams und Webhooks, Support Captain Pro baut keine zweite Engine | beide Richtungen | Provider-Hooks im Kern ✅ (Ereignisse) bzw. 🟡 (Befehle über `support_captain_*_v1`); Adapter in `workflow-captain-pro` | **P1** |
| **License Captain** (Lizenzserver) | Seitenleiste: Lizenzen des Kunden mit Status, Ablauf, Aktivierungen und Version. Support nur mit gültiger Lizenz (Pro-Option). Aus dem Ticket: Aktivierungen zurücksetzen, Lizenz verlängern. **Killerfunktion für Plugin- und Softwarehersteller**, ersetzt die EDD-Integration der Konkurrenz. Wir nutzen das selbst für den Captain-Support | License → Support (Kontext), Support → License (Befehl) | Support Captain Pro (Adapter), Lesefunktionen über `WPLC`-Erweiterungspunkte | **P1** (eigener Bedarf) |
| **WooCommerce** | Bestellungen des Kunden in der Seitenleiste. Ticket zu einer Bestellung aus „Mein Konto“ heraus. Portal als Reiter in „Mein Konto“. Kompatibel mit HPOS | Woo → Support | Kern: Reiter in „Mein Konto“ 🟡; Pro: Bestellkontext und Aktionen 🔷 | P1 |
| **Voucher Captain** | Seitenleiste: Gutscheine des Kunden und Restguthaben. Aus dem Ticket einen **Kulanz-Gutschein ausstellen** (Befehl `voucher.issue` der Suite), Gutschein erneut senden | beide Richtungen | Support Captain Pro + Voucher Captain Pro (D6) | P2 |
| **Pass Captain** | Seitenleiste: Buchungen und Tickets des Kunden. Ticket erneut senden, auf einen anderen Termin umbuchen (über die Pass-API). Rückfragen zu Veranstaltungen landen als Ticket mit Verweis auf den Termin | beide Richtungen | Support Captain Pro + Pass Captain Pro | P2 |
| **Course Captain** | Support nur für eingeschriebene Lernende (Option). Kontext Kurs und Lektion: Button „Frage zur Lektion“ legt ein Ticket mit Verweis an. Private KB-Artikel für Kursteilnehmer | beide Richtungen | Support Captain Pro + Course Captain Pro | P2 |
| **Review Captain** | Nach einem gelösten Ticket mit gutem CSAT eine Bewertung anfragen (Befehl `review.request.plan`, Einwilligung und Grenzen bleiben bei Review Captain). Eine schlechte Bewertung legt intern ein Rückruf-Ticket an. Kein Bewertungs-Gating: Einladungen hängen nicht von der Zufriedenheit ab, das ist rechtlich und nach Plattformregeln kritisch | beide Richtungen | über Workflow Captain Pro (Rezept) | P3 |
| **Affiliate Captain** | Eigene Kategorie bzw. Abteilung „Partner“, Partnerstatus in der Seitenleiste, Ticket aus dem Partnerbereich | Affiliate → Support | Support Captain Pro + Affiliate Captain Pro | P3 |
| **Captain-Plugins-Website** (Theme) | Die eigene Seite `/support` nutzt Support Captain: KB je Produkt als Dokumentation und Portal mit Lizenzkontext. Das zeigt den Kunden das Produkt im Einsatz (Eat your own dog food) | – | Theme-Muster in `wp-captainplugins` | P1 |

### 5.3 Customer 360 (Seitenleiste)

Die Ticketansicht bekommt im Kern den Erweiterungspunkt `support_captain_admin_ticket_sidebar_v1` ✅. Support Captain Pro trägt dort je aktivem Captain einen Kasten ein, nur lesend und nur mit Daten, die der jeweilige Kern über seine öffentliche API herausgibt. Der Kunde wird über die E-Mail-Adresse und den WordPress-Benutzer zugeordnet. Dabei gilt:

- **Datensparsamkeit:** Angezeigt werden nur Felder, die der Agent für die Lösung braucht.
- **Rechte:** Jeder Kasten prüft die Capability des jeweiligen Plugins, zum Beispiel sieht nur, wer `manage_woocommerce` hat, auch Bestellungen.

### 5.4 Suite-Ereignisse (im Katalog seit Spezifikation 1.1.0)

Entschieden mit E-S6 und gebaut am 09.12.2026. Normativ ist Abschnitt 4.6.5 von `wp-workflowmaster/docs/SPEC-suite-events.md` (Spezifikation 1.1.0). Der Kern löst zu jeder Ticketänderung eine eigene Ereignis-Action mit einem Payload ohne personenbezogene Daten aus (`src/Integrations/SuiteEvents.php`, Payload `support_captain.event.v1`, [docs/spec/api-v1.md](docs/spec/api-v1.md)). Er fragt nicht, ob Workflow Captain da ist, und nennt es nicht. Der Adapter liegt in Workflow Captain Pro und braucht die Lizenz von Support Captain Pro (D6).

| Suite-Ereignis | PHP-Action (Kern) | Erlaubte Felder in `data` |
|---|---|---|
| `support.ticket.created` | `support_captain_event_ticket_created_v1` | Ticketfelder, `source`, `form_id` |
| `support.ticket.replied` | `support_captain_event_ticket_replied_v1` | Ticketfelder, `message_id`, `author_type`, `is_internal`, `attachment_count` |
| `support.ticket.status_changed` | `support_captain_event_ticket_status_changed_v1` | Ticketfelder, `previous_status`, `previous_status_base` |
| `support.ticket.closed` | `support_captain_event_ticket_closed_v1` | wie `status_changed` |
| `support.ticket.reopened` | `support_captain_event_ticket_reopened_v1` | wie `status_changed` |
| `support.ticket.deleted` | `support_captain_event_ticket_deleted_v1` | – (Löschsignal) |

Ticketfelder: `status`, `status_base`, `priority`, `department` (nur als Schlüssel), `has_account`, `customer_user_id`, `assignee_user_id`. `subject` = `{type: 'ticket', id: <ticket_id>, id_kind: 'record'}`. Nie im Ereignis: Betreff, Text, Name, E-Mail-Adresse, Zugangsschlüssel, Links, Dateinamen. Importe lösen keine Ereignisse aus. Befehle (`support.ticket.create`, `.set_status`, `.add_note`) kommen mit einer späteren MINOR-Version der Spezifikation.

---|---|---|
| `support.ticket.created` | `support_captain_ticket_created_v1` | `status`, `priority`, `source`, `department`, `has_account` (bool), `form_id` |
| `support.ticket.replied` | `support_captain_reply_added_v1` | `author_type`, `status`, `is_internal` |
| `support.ticket.status_changed` | `support_captain_ticket_status_changed_v1` | `previous_status`, `status`, `status_base` |
| `support.ticket.deleted` | `support_captain_ticket_deleted_v1` | – (Löschsignal) |

`subject` = `{type: 'ticket', id: <ticket_id>, id_kind: 'internal'}`. Nicht weiterreichen: Betreff, Text, Name, E-Mail-Adresse, Zugangsschlüssel. Diese Daten liefern die Actions zwar (DTO), der Adapter entfernt sie aber nach R-5.

---

## 6. Architektur (gebaut)

```
support-captain.php        Bootstrap, Konstanten (SUPPORT_CAPTAIN_CONTRACT_VERSION = 1.0.0)
includes/functions.php     öffentlicher PHP-Vertrag support_captain_*_v1
src/Plugin.php             kleiner DI-Container, Module mit register() (wie Form Captain)
src/Database/              Tables, Schema (dbDelta), Migrator, MetaTable ($wpdb->sc_ticketmeta)
src/Install/               Activator, Deactivator, Uninstaller (Daten bleiben ohne Opt-in), Capabilities
src/Settings/Settings.php  Einstellungen mit Filtern (S2) und Pro-Hinweiszeilen (S1)
src/KnowledgeBase/         PostTypes, CategoryMeta, Templates, Search, Tree
src/Tickets/               TicketStatus, TicketRepository, MessageRepository, TicketService, Notifier
src/Frontend/              Assets, Shortcodes, Blocks, Portal
src/Http/RestController    REST support-captain/v1
src/Mail/                  E-Mail-Eingang: ImapClient (ohne ext-imap), MimeParser, QuoteStripper, MailImporter, Inbox (Cron, Sperre, Threading)
src/Admin/                 Menu, DashboardPage, TicketsPage (+ListTable), SettingsPage, AdminAssets
src/Integrations/          FormCaptain (+Connector) über form_captain_connectors_v1, SuiteEvents (Ereignis-Actions ohne personenbezogene Daten)
src/Privacy/               Exporter, Eraser, Text für die Datenschutzerklärung
templates/kb, portal/      im Theme überschreibbar
blocks/                    block.json für drei dynamische Blöcke, assets/js/blocks.js ohne Build
```

**Entscheidungen:**

- **Tickets in eigenen Tabellen, KB als Post Type.**
- **Tabellenpräfix `sc_`** statt `captain_`: Wie bei `fc_` gehören die Tabellen eines Captains nur ihm. Ein gemeinsames `captain_`-Präfix würde Kollisionen zwischen Plugins einladen.
- **Magic Link:** `HMAC(ticket_id | nonce, wp_salt('auth'))`. Aus der Datenbank allein lässt sich der Schlüssel nicht ableiten. Jede E-Mail kann einen gültigen Link tragen, und ein Klick auf „Neuen Link senden“ macht alle alten ungültig.
- **Status:** Jeder eigene Status von Pro muss einen der drei Grundzustände nennen. Liste, Zähler und Portal funktionieren deshalb auch ohne Pro, und nach einem Lizenzende geht nichts verloren.

---

## 7. Free / Pro – Entwurf der Rechteschlüssel (`support.`)

| Schlüssel | Funktion |
|---|---|
| `support.workflow` | eigene Status und Prioritäten, Zuweisung, interne Notizen, Kollisionserkennung |
| `support.replies` | gespeicherte Antworten mit Platzhaltern, Makros |
| `support.mail` | E-Mail-Piping für mehrere Postfächer, OAuth für Gmail und M365 |
| `support.sla` | SLA, Eskalation, automatisches Schließen, CSAT, Berichte |
| `support.kb_plus` | Bewertungen, Inhaltsverzeichnis, private Artikel, Inhaltslücken, mehrere Wissensdatenbanken |
| `support.forms` | eigene Felder, Datei-Uploads, Routing, Deflection in Form Captain |
| `support.ai` | KI-Entwurf, Zusammenfassung, Chat-Widget, KI-Autor, schreibende MCP-Abilities |
| `support.suite` | Customer 360 und Aktionen mit Voucher, Pass, Course, Affiliate und License |

**Preis (entschieden, E-S3; netto, zzgl. USt., unbegrenzt viele Agenten, KI ohne Aufpreis):** 79 € (1 Website) · 179 € (5) · 349 € (25). Das liegt unter Fluent Support Pro (129 $) und auf dem Niveau von SupportCandy, enthält aber zusätzlich die KB. Fluent plus BetterDocs kosten zusammen etwa 200 $. Teil des Suite-Bundles. Zum Vergleich: Form Captain Pro kostet 59 / 129 / 249 €.

---

## 8. Roadmap

| Phase | Inhalt | Stand |
|---|---|---|
| 1 | Datenstruktur und KB (Post Type, Taxonomie, Vorlagen, Live-Suche, Blöcke) | ✅ 0.1.0 |
| 2 | Ticket-Engine, Kundenportal (Gäste mit Magic Link), REST, Admin, E-Mails, Datenschutz | ✅ 0.1.0 |
| 3 | Form-Captain-Connector `support.create_ticket` | ✅ 0.1.0 |
| 3b | Kern vervollständigen: Anhänge, einfache gespeicherte Antworten, Reiter in WooCommerce „Mein Konto“, Schema.org, IMAP für 1 Postfach ✅ (E-S2), Importer (Awesome Support ✅, Fluent Support ✅, SupportCandy ✅, KB Support ✅, Artikel aus beliebigem Beitragstyp ✅), lesende MCP-Ability ✅, Tests (Integration ✅, HTTP ✅, Browser-E2E mit Playwright ✅), POT und Übersetzungen in Du- und Sie-Form ✅ | ✅ |
| 4 | `support-captain-pro` in captain-pro: Arbeitsablauf ✅, Antworten ✅, Mail ✅, SLA und CSAT ✅, KB-Erweiterungen ✅ (ohne mehrere Wissensdatenbanken), Formulare ✅, KI ✅ (eigener Schlüssel oder lokales Modell) – gebaut, Freigabe der Inhaberin ausstehend | 🟡 |
| 5 | Suite: Ereignisse im Katalog ✅, Adapter in Workflow Captain Pro ✅, Customer 360 ✅ (Woo, License, Voucher, Pass, Course, Review, Affiliate), Lösungsaktion Kulanz-Gutschein ✅ (Lizenz zurücksetzen und Pass verlängern offen: APIs in License und Pass Captain fehlen), KI-Chat-Widget ✅, eigene Website auf Support Captain umstellen | 🟡 🔗 |

---

## 9. Entscheidungen der Inhaberin

- **E-S1 Formular-Grenze in Free – entschieden am 09.12.2026: keine Grenze.** Jedes Formular von Form Captain kann Tickets erstellen. Pro verkauft stattdessen eigene Felder, Anhänge, Routing und Deflection. Filter und Verknüpfungsliste wurden entfernt.
- **E-S2 E-Mail-Eingang – entschieden am 09.12.2026: ein Postfach per IMAP in Free.** Antworten werden anhand der Ticketnummer im Betreff zugeordnet. Mehrere Postfächer sowie OAuth für Gmail und Microsoft 365 bleiben in `support.mail`.
- **E-S3 Preise – entschieden am 09.12.2026:** 79 € (1 Website), 179 € (5), 349 € (25), netto, unbegrenzt viele Agenten, KI ohne Aufpreis. Support Captain Pro ist einzeln erhältlich und Teil des Suite-Bundles. Vor dem Verkaufsstart die Punkte in Abschnitt 10 live prüfen.
- **E-S4 KI-Anbieter – entschieden am 09.12.2026: eigene schmale Abstraktion** für OpenAI-kompatible Endpunkte (eigener Schlüssel oder lokales Modell). Ist der WordPress AI Client vorhanden, dient er als Rückfall.
- **E-S5 Chat – entschieden am 09.12.2026: nur KI-Chat-Widget mit Übergabe an ein Ticket**, kein Live-Chat. Das Widget antwortet aus der Wissensdatenbank und legt ein Ticket an, wenn es nicht weiterkommt.
- **E-S6 Suite-Ereignisse – entschieden am 09.12.2026: ja.** Die `support.*`-Ereignisse kommen in den Ereigniskatalog von `wp-workflowmaster`, damit Workflow Captain darauf reagieren kann.

## 10. Vor einer Preisentscheidung live prüfen

- Aktuelle Preise von Fluent Support, SupportCandy, Awesome Support (Bundles) und Heroic KB, ohne Black-Friday-Rabatte.
- Aktuelle Installationszahlen auf wp.org.
- Welche KI-Anbieter Fluent Support unterstützt.
- EU-Hosting bei Help Scout und Crisp.
