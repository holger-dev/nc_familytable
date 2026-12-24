# Familytable

Nextcloud-App für den gemeinsamen Essens-Wochenplan der Familie – mit Abstimmung, Festlegung durch die Eltern und gemeinsamer Einkaufsliste mit Teilmengen.

- **Familien und Mitglieder in der App:** Wer die Familie anlegt, wird Elternteil und fügt weitere Nextcloud-Konten als Kind oder Elternteil hinzu. Optional aus einer Nextcloud-Gruppe anlegen. Patchwork: mehrere Familien, oben umschalten.
- **Wochenplan:** Wochenübersicht mit einer Karte pro Tag, 1–6 frei benennbare Mahlzeiten pro Tag (Standard: Mittag- und Abendessen). Alle schlagen Gerichte vor (Freitext oder Rezept aus der App „Kochbuch“) und stimmen mit 👍 ab. Doppelte Vorschläge zählen als Stimme. Pro Mahlzeit können mehrere Gerichte festgelegt werden (Klöße, Rotkraut, Beilage für die Kinder).
- **Stichtag:** Wochentag und Uhrzeit in der Vorwoche (Standard Freitag 18:00). Danach ändern nur noch Eltern.
- **Ablauf: Abstimmen → Festlegen → Einkaufen.** Nach dem Stichtag legen Eltern fest, einzeln oder mit „Spitzenreiter übernehmen“. „Einkaufsliste aktualisieren“ bringt die Zutaten der festgelegten Rezepte als Vorschlag auf die Liste („Brauchen wir“, „Teilweise da“, „Haben wir“) und entfernt die von Gerichten, die nicht mehr geplant sind. Gerichte ohne Rezept („TK-Pizza“) kommen als Erinnerung dazu. Selbst Eingetragenes bleibt immer.
- **Einkauf mit Schnelleingabe:** Kacheln mit Symbolen, Autovervollständigung, „Oft gekauft“ lernt pro Familie mit.
- **Einkaufsliste:** Artikel mit Menge, Einheit, „schon da“-Menge und Notiz; abhaken, Erledigte ein-/ausblenden und entfernen; Einkaufstermin, nach dem nur noch Eltern eintragen.
- **Mehrere Listen:** eine pro Geschäft, Artikel landen nach Kategorie auf der passenden Liste. Optional mit der Nextcloud-App [Groceries](https://github.com/kammarc/nextcloud-groceries) verknüpft: Artikel gehen dann direkt dorthin.
- **Einkaufstag** (z. B. Samstag 10:00) wird als „Nächster Einkauf“ angezeigt.
- **iPad an der Wand:** Der Anzeigemodus der iOS-App zeigt Wochenplan, Abstimmung und Einkaufsliste, mit Spitznamen statt echter Namen. Es gibt bewusst keinen öffentlichen Link ohne Anmeldung.
- **Kochbuch:** Rezepte werden direkt aus dem Cookbook-Ordner gelesen (funktioniert auch, wenn Cookbook deaktiviert ist).
- **API für Apps:** JSON-API mit App-Passwort (Nextcloud Login Flow v2) – siehe [docs/API.md](docs/API.md).

Oberfläche für das Handy gebaut, auf dem Desktop 2–3 Spalten, hell/dunkel aus dem Nextcloud-Theme. Aktualisiert sich alle 30 Sekunden (nicht während man tippt).

## Voraussetzungen

Nextcloud 29–34, PHP 8.1+. Kein Build-Schritt nötig.

## Installation

Im Nextcloud App Store (sobald veröffentlicht): Apps → „Familytable“ suchen → Herunterladen und aktivieren.

Oder von Hand:

```sh
cd /var/www/nextcloud/custom_apps   # bzw. apps/
git clone https://github.com/holger-dev/nc_familytable familytable
sudo -u www-data php occ app:enable familytable
```

Oder das Release-Archiv (`make dist` → `build/familytable-<version>.tar.gz`) nach `custom_apps/` entpacken.

Dann in der App „Familytable“ die Familie anlegen und unter „Einstellungen → Mitglieder“ die Nextcloud-Konten der Familie hinzufügen (oder die Familie aus einer bestehenden Nextcloud-Gruppe anlegen).

## Entwicklung

```sh
composer install          # nur für Tests
composer test             # Unit-Tests (Zutaten-Parser, Kalenderwochen/Stichtage)
composer lint             # PHP-Syntax
```

Technik: App-ID `familytable`, Namespace `OCA\Familytable`, Tabellen `ft_families`, `ft_proposals`, `ft_votes`, `ft_decisions`, `ft_items`; Services `FamilyService`, `PlanService`, `ShoppingService`, `CookbookService`.

### Übersetzungen

Quelltexte stehen auf Deutsch im Code: `t('…')`/`n('…', '…', anzahl)` in `js/main.js`, `$this->l->t('…')` in PHP. Übersetzt wird in `l10n/<sprache>.json`; die `.js`-Dateien daneben werden daraus erzeugt:

```sh
node tests/l10n.js --write   # l10n/*.js neu erzeugen
node tests/l10n.js           # prüfen: fehlende/überflüssige Texte, Platzhalter
```

`de.json` und `de_DE.json` sind absichtlich leer, müssen aber da sein: Sonst hält Nextcloud Deutsch für nicht verfügbar und zeigt Englisch.

Der Artikelkatalog steht in `lib/Service/CatalogTranslations.php`, Einheiten zum Einlesen in `lib/Service/Units.php`.

## Release

Siehe [docs/RELEASE.md](docs/RELEASE.md): Version in `appinfo/info.xml` und `CHANGELOG.md` erhöhen, dann auf GitHub eine Release `v<Version>` veröffentlichen. Der Workflow baut, signiert und lädt die Version in den Nextcloud App Store.

## Lizenz

AGPL-3.0-or-later
