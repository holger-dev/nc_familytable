# Changelog

## Unveröffentlicht

- **Mehrsprachig:** Die Oberfläche und die Fehlermeldungen der API folgen der Sprache des Nextcloud-Kontos: Deutsch (unverändert), Italienisch und Englisch. Andere Sprachen bekommen Englisch.
- **Artikelkatalog und Einheiten auf Italienisch und Englisch:** Vorschläge erscheinen in der eigenen Sprache, Symbole und Kategorien werden in allen drei Sprachen erkannt („succo di mela“, „apple juice“), auch Zutaten wie „2 confezioni di latte“ oder „2 cups of milk“. Gespeichert werden Einheiten weiter in der deutschen Form, bestehende Daten bleiben unverändert.
- API: `GET /catalog` liefert `language` und `version: 2`.

## 0.8.0 – 2026-12-11

- **Mehrere Gerichte pro Mahlzeit:** Klöße und Rotkraut getrennt, dazu eine eigene Beilage für die Kinder. Eltern nehmen weitere Vorschläge mit „Dazunehmen“ dazu oder tragen direkt „+ Weiteres Gericht“ ein und nehmen einzelne Gerichte mit ✕ wieder heraus. Kinder können auch für schon festgelegte Mahlzeiten noch etwas vorschlagen.
- **Gerichte ohne Rezept auf der Einkaufsliste:** „TK-Pizza“ oder „Spaghetti wie immer“ kommen mit „Einkaufsliste aktualisieren“ als Erinnerung zu den Vorschlägen, damit niemand vergisst, die Zutaten zu ergänzen. „Auf die Liste“ trägt das Gericht selbst ein, „Erledigt“ blendet die Erinnerung aus. Schon vorher festgelegte Gerichte bleiben unberührt.
- **Mehrere Einkaufslisten:** z. B. eine pro Geschäft (Supermarkt, Drogerie, Bäcker). Eltern legen Listen in den Einstellungen an und wählen Kategorien, die von selbst dort landen (Zahnpasta → Drogerie). Oben im Einkauf wechselt man zwischen „Alle“ und den einzelnen Listen; Artikel lassen sich beim Bearbeiten verschieben. Wird eine Liste gelöscht, wandern ihre Artikel auf die Einkaufsliste.
- **Groceries-Anbindung:** Ist die Nextcloud-App Groceries installiert, lässt sich eine Liste mit einer Groceries-Liste verknüpfen. Was auf diese Liste kommt, landet direkt in Groceries, auch Zutaten aus dem Wochenplan. Wird ein Gericht aufgehoben, verschwinden seine Zutaten dort beim nächsten Abgleich wieder.
- Einkaufsliste: Wenige Artikel aus verschiedenen Kategorien stehen wieder nebeneinander statt untereinander.
- API: `meals[].decisions`, `proposals[].isDecided`, `decision.shoppingSynced`, `add` bei `POST …/decisions`, `DELETE …/decisions/{id}`, `isDish` und `listId` an Artikeln, `?list=` bei `GET …/shopping`, `lists` und `groceriesAvailable` in der Einkaufsliste, `…/shopping/lists`, `…/groceries/lists`. `meals[].decision` bleibt (erstes Gericht); ohne `listId` landet alles wie bisher auf der Hauptliste.
- **Kinder schlagen auch nach dem Stichtag vor:** Gerichte und Rezepte aus dem Kochbuch, für alle Tage, die noch nicht vorbei sind. Abstimmen und Festlegen bleiben wie bisher; ein Vorschlag nach dem Stichtag bekommt keine automatische Stimme.
- **Zwischen den Wochen wischen:** auf dem Handy nach links/rechts wischen, am Computer mit den Pfeiltasten ← →. Die neue Woche gleitet kurz herein.
- **Wochenende abgesetzt:** Samstag und Sonntag haben eine eigene Farbe, hell und dunkel.
- API: `canPropose` im Plan und `days[].canPropose`, `days[].isWeekend`.
- **Dunkel und hell:** Grün („Fest“, erledigte Schritte), Rot (Entfernen, Löschen) und Warnhinweise nutzen jetzt die Textfarben des Nextcloud-Themes und sind in beiden Modi lesbar. Der Stift auf den Einkaufskacheln passt sich dem Theme an.
- **Einkaufsliste:** mehr Abstand unter den Kachelgruppen und am Seitenende (auch über der Home-Leiste am iPhone); lange Namen werden sauber getrennt („Champi-gnons“) statt mitten im Wort umzubrechen.
- Uhrzeit-Felder sind breit genug für AM/PM, damit z. B. „11:00 PM“ nicht als „11:00“ erscheint.

## 0.7.0 – 2026-12-03

- **Kühlschrank-Link entfernt:** Die öffentliche Anzeige ohne Anmeldung (Link, PIN, „nur anzeigen“) gibt es nicht mehr. Damit hat die App keine Seite mehr, die ohne Nextcloud-Anmeldung erreichbar ist. Bestehende Links funktionieren nicht mehr, die gespeicherten Tokens und PINs werden gelöscht. Als Ersatz gibt es den Anzeigemodus fürs iPad in der iOS-App.
- **Spitznamen** bleiben und werden in den Einstellungen unter „Namen auf dem iPad“ gepflegt.
- Läuft mit Nextcloud 29 bis 35.
- Bereit für den Nextcloud App Store: englische und deutsche Beschreibung, Screenshots, Release-Workflow mit signiertem Archiv.
- API: Eltern können mit `{ "uid": "…" }` im Namen eines Mitglieds abstimmen (`POST/DELETE …/proposals/{id}/vote`). Entfernt: `display` an der Familie, `POST/PUT/DELETE …/display` und alle `/display/{token}`-Routen.

## 0.6.0 – 2026-12-03

- **Kühlschrank-Anzeige mit PIN:** Optional zeigt der Link erst nach Eingabe einer PIN (4–8 Ziffern) etwas an; das Tablet merkt sich die Freigabe. Neue PIN oder neuer Link melden alle Tablets ab. Falsche PINs bremst Nextclouds Brute-Force-Schutz.
- **Nur anzeigen:** Schalter, mit dem auf der Anzeige nicht abgestimmt werden kann.
- **Spitznamen:** Die Anzeige zeigt nur Vornamen oder einen frei wählbaren Spitznamen bzw. ein Emoji, keine Konto-IDs, keine Ersteller-Namen.
- Anzeige wird von Suchmaschinen nicht aufgenommen, gibt den Link nicht als Referrer weiter und wird nicht zwischengespeichert.

## 0.5.0 – 2026-12-03

- **Mitglieder direkt in Familytable verwalten:** Eltern suchen Nextcloud-Konten und fügen sie als Kind oder Elternteil hinzu, ändern Rollen und entfernen Mitglieder. Eine Nextcloud-Gruppe ist nicht mehr nötig; Familien lassen sich auch nur mit Namen anlegen. Bestehende Familien übernehmen ihre Gruppenmitglieder automatisch; neue Gruppenmitglieder per Knopf.
- **Gleiche Artikel werden zusammengeführt**, auch über Einheiten hinweg (150 ml + 2 l = 2,15 l, 750 g + 500 g = 1,25 kg) und unabhängig von Groß-/Kleinschreibung. Vorhandene Doppelte werden beim Öffnen der Liste aufgeräumt.
- App-Symbol in der Nextcloud-Kopfleiste jetzt weiß wie die anderen Apps.

## 0.4.1 – 2026-12-03

- **Wochenplan übersichtlicher:** eine Karte pro Tag, darin eine Zeile pro Mahlzeit mit klarem Status („✓ Fest“, Stimmen des Spitzenreiters oder „Noch frei“). Vergangene Tage der laufenden Woche sind eingeklappt; Überschrift „Diese Woche“ / „Nächste Woche“.
- **Eigenes App-Symbol** (Kalender mit Teller und Besteck) statt des Besteck-Symbols, das auch die Kochbuch-App nutzt.

## 0.4.0 – 2026-12-03

- **Klarer Ablauf pro Woche:** Leiste „1 Abstimmen → 2 Festlegen → 3 Einkaufen“ über dem Wochenplan, mit Erklärung, was gerade dran ist.
- **Spitzenreiter übernehmen:** Eltern legen mit einem Klick alle offenen Mahlzeiten mit ihrem Favoriten fest.
- **Einkaufsliste aktualisieren:** Festlegen ändert die Liste nicht mehr sofort. Ein Hinweis zeigt, wenn Plan und Liste auseinanderlaufen; der Abgleich bringt Zutaten neuer Gerichte auf die Liste und entfernt die von Gerichten, die nicht mehr geplant sind. Selbst Eingetragenes und Abgehaktes bleibt immer.
- Zutaten-Vorschläge werden mit gleichnamigen Artikeln auf der Liste zusammengeführt statt doppelt eingetragen.
- **Einkaufstag** in den Einstellungen (z. B. Samstag 10:00), angezeigt als „Nächster Einkauf“.
- **Kühlschrank-Anzeige:** geheimer Link ohne Anmeldung für ein Tablet an der Wand: Wochenplan, laufende Abstimmung (Namen antippen, dann Gericht), Einkaufsliste, aktualisiert sich jede Minute. Eltern erzeugen, erneuern und schalten ihn in den Einstellungen ab.
- API: `phase`, `stats`, `shoppingSync` im Plan; `POST …/plan/decide-leaders`, `POST …/shopping/sync`, `POST/DELETE …/display`; `shoppingDay`, `nextShopping`, `display` an der Familie; `fromPlan` an Artikeln; `planSync` in der Einkaufsliste.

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
