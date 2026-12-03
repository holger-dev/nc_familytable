# Changelog

## 0.3.0 – 2026-12-03

- **Wochenplan als kompakte Übersicht:** eine Zeile pro Tag, eine Spalte pro Mahlzeit; Festgelegtes, Spitzenreiter mit Stimmen oder „+“ auf einen Blick. Antippen klappt die Mahlzeit zum Vorschlagen, Abstimmen und Festlegen auf. Fortschritt „x/14 fest“.
- **Einkauf mit Schnelleingabe:** Suchfeld mit sofortiger Autovervollständigung, Kacheln mit Symbolen, „2 l Milch“ direkt eintippen.
- **Lernende Vorschläge:** Die App merkt sich pro Familie, was wie oft und zuletzt gekauft wurde (inkl. Menge) und zeigt es unter „Oft gekauft“ und bei der Suche zuerst. Einträge lassen sich wieder vergessen.
- **Artikelkatalog:** rund 150 Artikel mit Symbol und Kategorie; auch freie Eingaben bekommen ein passendes Symbol. Die Liste ist nach Kategorien sortiert.
- Doppelte Artikel werden zusammengeführt (Mengen addiert).
- API: `GET /catalog`, `GET …/shopping/suggest`, `GET …/shopping/usage`, `POST …/shopping/history/forget`; Artikel haben `icon` und `category`.

## 0.2.0 – 2026-12-03

- Erste veröffentlichte Version (Neuaufbau nach Projektstand 0.1.0).
- Einkaufsliste mit **Teilmengen**: benötigte Menge, „schon da“, offener Rest; Zutaten-Vorschläge „Teilweise da“.
- Zutaten aus Rezepten werden in Menge, Einheit, Name und Notiz zerlegt („1 ½ EL Öl“, „200g Mehl“, „2-3 Zwiebeln, gehackt“).
- JSON-API v1 für externe Apps mit App-Passwort (Login Flow v2), dokumentiert in `docs/API.md`.
- Familie löschen, Zeitzone pro Familie.
