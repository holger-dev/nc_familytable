# Lokale Testumgebung (Docker)

Nextcloud mit Cookbook und der Familytable-App aus diesem Repository, dazu Demo-Familien und
gut 500 deutsche Rezepte. Getestet mit Docker Desktop auf dem Mac.

```bash
cd docker
./dev.sh seed          # alles aufsetzen (erster Start dauert 2–3 Minuten)
open http://localhost:8080
```

| Konto | Rolle | Passwort |
|---|---|---|
| `mama` (Anna) | Elternteil, Besitzerin beider Familien, Kochbuch liegt bei ihr | `demo` |
| `papa` (Jonas) | Elternteil | `demo` |
| `lena` (12), `max` (8) | Kinder | `demo` |
| `oma`, `opa` | Eltern der zweiten Familie „Sonntagsessen bei Oma & Opa“ (mit `mama`) | `demo` |
| `admin` | Nextcloud-Admin | `admin` |

## Was `./dev.sh seed` anlegt

- **Nextcloud** (Standard 31, wählbar 29–33) mit MariaDB, Sprache Deutsch, Cookbook aus dem App Store,
  `familytable` aus dem Repo-Wurzelverzeichnis live eingebunden (`custom_apps/familytable`).
- **Gruppen** `familie-muster` (mama, papa, lena, max) und `grosseltern` (oma, opa, mama).
- **Rezepte**: 537 Rezepte in `/Rezepte` von `mama`, 20 Kategorien (Hauptgerichte, Pasta, Suppen & Eintöpfe,
  Salate, Frühstück, Backen …) und Tags wie `vegetarisch`, `vegan`, `schnell`, `kinderfreundlich`,
  `Klassiker`, `Ofen`, `One-Pot`, `Meal-Prep`, Saison und Küche. Der Ordner ist mit beiden Gruppen
  geteilt und bei allen als Cookbook-Ordner eingestellt.
- **Familie Muster**: diese Woche fast komplett entschieden, nächste Woche Vorschläge der Kinder mit
  Stimmen (zwei Tage schon festgelegt), übernächste Woche erste Wünsche. Einkaufsliste mit Teilmengen
  (z. B. Milch 2 l, 0,5 l da), offenen Vorschlägen aus dem Wochenplan und abgehakten Artikeln.
- **Sonntagsessen bei Oma & Opa**: zweite Familie zum Testen des Familien-Umschalters.

Ist eine Familie schon vorhanden, legt `seed` keinen zweiten Wochenplan an. Komplett neu: `./dev.sh reset && ./dev.sh seed`.

## Befehle

```
./dev.sh up        Nextcloud starten, Cookbook installieren, familytable aktivieren
./dev.sh seed      wie up + Demo-Nutzer, Rezepte, Familien, Wochenplan, Einkaufsliste
./dev.sh down      stoppen (Daten bleiben)
./dev.sh reset     stoppen und ALLE Daten löschen
./dev.sh occ …     occ-Befehl, z. B. ./dev.sh occ app:list
./dev.sh logs      Nextcloud-Log verfolgen
./dev.sh shell     Shell im Nextcloud-Container
```

Variablen:

- `NC_VERSION=33 ./dev.sh seed` – andere Nextcloud-Version (29–33). Zum Wechseln vorher `./dev.sh reset`
  (ein Downgrade einer bestehenden Installation geht nicht).
- `NC_PORT=8081` – anderer Port.
- `NC_EXTRA_DOMAIN=192.168.1.20` – zusätzliche vertrauenswürdige Domain, z. B. die LAN-IP des Macs,
  damit die iOS-App auf einem echten iPhone die Test-Nextcloud erreicht (`http://192.168.1.20:8080`).
  Der iOS-Simulator erreicht sie direkt unter `http://localhost:8080`.
- `APP_DIR=../../anderer-checkout` – App aus einem anderen Ordner einbinden.
- `DEMO_PASSWORD` – Passwort der Demo-Konten (Standard `demo`; die Passwort-Richtlinie ist in der
  Testumgebung abgeschaltet).

## Rezepte

Die Rezepte erzeugt `recipes/generate.py` aus `recipes/klassiker.txt` (einzeln ausgeschriebene Klassiker)
und Rezeptfamilien im Skript (Cremesuppen, Wok, Curry, Ofenblech, Pasta, Salate, Bowls, Backen …).
Alle Texte sind für dieses Projekt neu geschrieben, nicht aus Kochbüchern oder Webseiten übernommen,
und stehen unter [CC0](https://creativecommons.org/publicdomain/zero/1.0/deed.de).
Format: ein Ordner pro Rezept mit `recipe.json` (schema.org/Recipe, wie es die Cookbook-App schreibt).

Rezepte ohne Docker in einen beliebigen Ordner schreiben, z. B. zum Hochladen in eine echte Nextcloud:

```bash
python3 recipes/generate.py ~/Nextcloud/Rezepte
```
