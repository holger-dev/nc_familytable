# Familytable – JSON-API (v1)

Dieselbe API nutzen die Weboberfläche und externe Apps (iOS). Fehlermeldungen kommen in der Sprache des Nextcloud-Kontos (Deutsch, Italienisch, sonst Englisch); Katalog und Vorschläge ebenso. Alle anderen Felder wie `weekday`, `unit` und `display` bleiben deutsch. Beim Anlegen gespeicherte Texte (Standard-Mahlzeiten, Wochentag in `source`) stehen in der Sprache der Person, die sie ausgelöst hat.

- **Basis:** `https://<server>/index.php/apps/familytable/api/v1`
- **Format:** JSON (`Content-Type: application/json` bei Requests mit Body)
- **Version:** `GET /me` liefert `apiVersion` (aktuell `1`) und `appVersion`.

## Anmeldung

### Externe Apps (iOS, Skripte)

1. **Login Flow v2** von Nextcloud (keine App-Erweiterung nötig):
   - `POST https://<server>/index.php/login/v2` → `{ "poll": { "token", "endpoint" }, "login": "<URL>" }`
   - `login`-URL im Browser (z. B. `ASWebAuthenticationSession`) öffnen, Person meldet sich an.
   - `POST <poll.endpoint>` mit Formfeld `token=<poll.token>` alle 1–2 s, bis `200` mit `{ "server", "loginName", "appPassword" }` kommt (vorher `404`). Token läuft nach 20 Minuten ab.
2. Jeder API-Request mit
   - `Authorization: Basic base64(loginName:appPassword)`
   - **`OCS-APIREQUEST: true`** – Pflicht. Ohne diesen Header verlangt Nextcloud ein CSRF-Token und antwortet bei POST/PUT/PATCH/DELETE mit `412 CSRF check failed`.
3. Abmelden: `DELETE https://<server>/ocs/v2.php/core/apppassword` (mit denselben Headern) widerruft das App-Passwort.

Ein App-Passwort lässt sich auch manuell anlegen (Persönliche Einstellungen → Sicherheit) oder per `occ user:auth-tokens:add <user>`.

### Browser

Sitzungs-Cookie plus Header `requesttoken: <OC.requestToken>`.

## Fehler

| Status | Bedeutung |
|---|---|
| 400 | Ungültige Eingabe (`{"error": "…"}`) |
| 401 | Nicht angemeldet |
| 403 | Keine Berechtigung (z. B. nur Eltern, Stichtag vorbei) |
| 404 | Nicht gefunden – auch bei Familien, in denen man nicht Mitglied ist |
| 409 | Konflikt (z. B. Gruppe hat schon eine Familie) |
| 412 | CSRF-Prüfung fehlgeschlagen → Header `OCS-APIREQUEST: true` fehlt |

Fehlerkörper: `{ "error": "Übersetzte Meldung für die Oberfläche" }`.

## Datentypen

- Datum: `"2026-12-07"` (JJJJ-MM-TT, Kalendertag in der Zeitzone der Familie)
- Kalenderwoche: `"2026-W50"` (ISO 8601)
- Zeitpunkt: ISO 8601 mit Offset, z. B. `"2026-12-04T18:00:00+01:00"`; `createdAt`/`doneAt`/`decidedAt` sind Unix-Sekunden.
- Mahlzeit: Index (`0`-basiert) in `family.meals`, z. B. `0` = „Mittagessen“, `1` = „Abendessen“.
- Mengen: Zahlen (`0.5`). Beim Schreiben werden auch Strings wie `"0,5"`, `"1/2"`, `"½"` akzeptiert.

## Konto

### `GET /me`
```json
{ "uid": "kind", "displayName": "Kind", "appVersion": "0.2.0", "apiVersion": 1 }
```

## Familien

Mitglieder verwaltet Familytable selbst (seit 0.5.0): Eltern fügen beliebige Nextcloud-Konten hinzu und entfernen sie. Eine Nextcloud-Gruppe ist optional; legt man die Familie aus einer Gruppe an, sind deren Mitglieder gleich dabei, und später kommen neue Gruppenmitglieder nur mit `POST …/members/import-group` dazu (Änderungen an der Gruppe wirken nicht automatisch). Wer die Familie anlegt (`ownerUid`), ist immer Mitglied und Elternteil. `groupId` ist `null` bei Familien ohne Gruppe.

### `GET /families`
Alle Familien der Person (für den Umschalter):
```json
[{
  "id": 1, "name": "Familie Heidkamp", "groupId": "familie", "ownerUid": "mama",
  "isParent": false, "isOwner": false,
  "meals": ["Mittagessen", "Abendessen"],
  "voteDeadline": { "weekday": 5, "time": "18:00" },
  "timezone": "Europe/Berlin",
  "shoppingDeadline": null, "shoppingOpen": true,
  "shoppingDay": { "weekday": 6, "time": "10:00" },
  "nextShopping": "2026-12-05T10:00:00+01:00",
  "counts": { "open": 2, "done": 1, "suggestions": 5, "badge": 7 }
}]
```
`voteDeadline.weekday`: 1 = Montag … 7 = Sonntag, in der **Vorwoche** der geplanten Woche. `shoppingDay` ist der feste Einkaufstag (`null` = keiner), `nextShopping` der nächste Termin daraus (ISO 8601, `null` ohne Einkaufstag). Er ist nur Information; wer eintragen darf, regelt weiterhin `shoppingDeadline`. `counts.badge` = offene Artikel + Vorschläge (Zähler am Tab).

### `GET /groups`
Gruppen der Person, aus denen noch keine Familie angelegt wurde: `[{ "id": "familie", "displayName": "familie", "memberCount": 3 }]`

### `POST /families` → 201
```json
{ "name": "Familie Heidkamp" }
{ "groupId": "familie", "name": "Familie Heidkamp" }
```
Ohne `groupId`: Familie nur mit Namen, Mitglied ist zunächst nur die anlegende Person. Mit `groupId`: `name` optional (Standard: Gruppenname), alle Gruppenmitglieder werden übernommen; 409, wenn die Gruppe schon eine Familie hat. Antwort wie `GET /families/{id}`.

### `GET /families/{id}`
Wie in der Liste, zusätzlich:
```json
{
  "members": [{ "uid": "mama", "displayName": "Mama", "isParent": true, "isOwner": true }],
  "cookbook": {
    "ownerUid": "mama", "ownerDisplayName": "Mama", "isMine": true,
    "folder": "/Rezepte", "customFolder": false, "available": true, "cookbookAppEnabled": true
  }
}
```
`members[].nickname`: Spitzname oder `null` (für den iPad-Anzeigemodus der iOS-App).
`cookbook.folder` sieht nur die Person, deren Kochbuch verwendet wird (sonst `null`).

### `PUT /families/{id}` (Eltern)
Alle Felder optional: `{ "name": "…", "meals": ["Frühstück", "Mittagessen", "Abendessen"], "voteWeekday": 5, "voteTime": "18:00", "timezone": "Europe/Berlin", "shoppingWeekday": 6, "shoppingTime": "10:00" }` – 1 bis 6 Mahlzeiten. `"shoppingWeekday": null` entfernt den Einkaufstag.

### `PUT /families/{id}/parents` (Eltern)
`{ "parents": ["papa"] }` – vollständige Liste; die anlegende Person bleibt immer Elternteil.

### Mitglieder
- `GET /families/{id}/users?q=oma&limit=20` (Eltern) – Nextcloud-Konten suchen (ab 2 Zeichen, nach Anzeigename und genauer Konto-ID), ohne die schon dabei sind: `[{ "uid": "oma", "displayName": "Oma Gerda" }]`.
- `POST /families/{id}/members` (Eltern) → 201 – `{ "uid": "oma", "isParent": false }` nimmt das Konto auf (`isParent` optional). Antwort wie `GET /families/{id}`. Schon Mitglied: keine Änderung.
- `DELETE /families/{id}/members/{uid}` – Eltern entfernen Mitglieder, jede Person kann sich selbst entfernen („Familie verlassen“). Die anlegende Person nicht (403). Antwort wie `GET /families/{id}`, beim Verlassen `{ "left": true }`. Stimmen und Artikel der Person bleiben erhalten.
- `PUT /families/{id}/members/{uid}` – `{ "nickname": "🦊 Fuchs" }` (max. 32 Zeichen, `null` entfernt) setzt den Spitznamen (z. B. für den iPad-Anzeigemodus der iOS-App). Eltern für alle, jede Person für sich selbst. Antwort wie `GET /families/{id}`.
- `POST /families/{id}/members/import-group` (Eltern) – Mitglieder der verknüpften Gruppe (oder `{ "groupId": "…" }` einer eigenen Gruppe) übernehmen, die noch fehlen: `{ "added": 2, "family": { … } }`.

### `DELETE /families/{id}` (nur anlegende Person)
Löscht die Familie mit Wochenplan und Einkaufsliste. Die Nextcloud-Gruppe bleibt.

## Wochenplan

**Ablauf einer Woche** (`phase` im Plan):
1. `voting` – bis zum Stichtag schlagen alle Gerichte vor und stimmen ab.
2. `deciding` – Stichtag vorbei: Eltern legen fest, einzeln oder mit „Spitzenreiter übernehmen“ (`POST …/plan/decide-leaders`).
3. `shopping` – der Plan steht. Mit „Einkaufsliste aktualisieren“ (`POST …/shopping/sync`) kommen die Zutaten auf die Liste.
4. `past` – die Woche ist vorbei.

Festlegen ändert die Einkaufsliste **nicht** mehr direkt. Ob ein Abgleich fällig ist, steht in `shoppingSync` (Plan) bzw. `planSync` (Einkaufsliste). Eltern dürfen in jeder Phase festlegen.

### `GET /families/{id}/plan?week=2026-W50`
`week` optional (Standard: aktuelle Woche in der Zeitzone der Familie).
```json
{
  "week": "2026-W50", "year": 2026, "weekNumber": 50,
  "start": "2026-12-07", "end": "2026-12-13",
  "previousWeek": "2026-W49", "nextWeek": "2026-W51", "currentWeek": "2026-W49",
  "voteDeadline": "2026-12-04T18:00:00+01:00",
  "votingOpen": true,
  "canEdit": true,
  "canPropose": true,
  "canDecide": false,
  "phase": "voting",
  "stats": { "slots": 14, "decided": 2, "undecidedWithLeader": 3 },
  "shoppingSync": { "pending": true, "newDishes": 1, "removedDishes": 0 },
  "days": [{
    "date": "2026-12-07", "weekday": "Montag", "weekdayShort": "Mo", "isToday": false, "isWeekend": false, "canPropose": true,
    "meals": [{
      "index": 1, "name": "Abendessen",
      "decision": null,
      "decisions": [],
      "proposals": [{
        "id": 1, "title": "Pizza", "recipeId": null, "recipeUrl": null,
        "createdBy": "kind", "createdByDisplayName": "Kind", "createdAt": 1796283461,
        "votes": 2, "voters": [{ "uid": "kind", "displayName": "Kind" }, { "uid": "papa", "displayName": "Papa" }],
        "myVote": false, "isLeader": true, "isDecided": false, "canDelete": true
      }]
    }]
  }]
}
```
- `proposals` sind nach Stimmen sortiert (bei Gleichstand der ältere zuerst); `isLeader` markiert den Spitzenreiter (nur bei mindestens einer Stimme).
- `canEdit`: Person darf in dieser Woche abstimmen (vor dem Stichtag alle, danach nur Eltern).
- `canPropose`: Person darf in dieser Woche noch Gerichte vorschlagen (Eltern immer, Kinder auch nach dem Stichtag, nur nicht für vergangene Tage). Pro Tag genauer: `days[].canPropose`.
- `days[].isWeekend`: Samstag oder Sonntag (zum farblichen Absetzen).
- `canDecide`: Person ist Elternteil.
- `phase`: `voting` vor dem Stichtag; danach `deciding`, solange es nicht festgelegte Mahlzeiten mit Spitzenreiter gibt oder noch gar nichts festgelegt ist; sonst `shopping`; `past` für vergangene Wochen.
- `stats` zählt nur Mahlzeiten ab heute: `slots` (alle), `decided` (festgelegt), `undecidedWithLeader` (nicht festgelegt, aber mit Spitzenreiter – so viele würde „Spitzenreiter übernehmen“ festlegen).
- `shoppingSync` (gilt für die ganze Familie, nicht nur diese Woche): `newDishes` = festgelegte Gerichte ab heute (mit Rezept und seit 0.8.0 auch ohne), die noch nicht abgeglichen sind; `removedDishes` = Gerichte, die nicht mehr festgelegt sind, aber noch Artikel auf der Liste haben; `pending` = eins davon > 0 → Hinweis „Einkaufsliste nicht aktuell“ zeigen.
- **Mehrere Gerichte pro Mahlzeit (seit 0.8.0):** `decisions` enthält alle festgelegten Gerichte der Mahlzeit in der Reihenfolge, in der sie festgelegt wurden (z. B. Klöße, Rotkraut, Fischstäbchen für die Kinder). `decision` ist weiterhin das erste davon (oder `null`) für ältere Apps. `proposals[].isDecided`: dieser Vorschlag ist eins der festgelegten Gerichte.
- `decision` bzw. jeder Eintrag in `decisions`:
  ```json
  { "id": 4, "date": "2026-12-07", "meal": 1, "title": "Pfannkuchen", "recipeId": "86",
    "recipeUrl": "https://…/index.php/apps/cookbook/#/recipe/86", "proposalId": 2,
    "decidedBy": "mama", "decidedByDisplayName": "Mama", "decidedAt": 1796283468,
    "onShoppingList": false, "shoppingSynced": false }
  ```
  `onShoppingList`: Zutaten sind übernommen (`true`) oder noch nicht (`false`); `null` bei Gerichten ohne Rezept.
  `shoppingSynced` (seit 0.8.0): für alle Gerichte, ob „Einkaufsliste aktualisieren“ sie schon berücksichtigt hat. Gerichte ohne Rezept kommen dabei selbst als Erinnerung auf die Liste (siehe Abgleich).

### `POST /families/{id}/proposals` → 201
```json
{ "date": "2026-12-07", "meal": 1, "title": "Pizza" }
{ "date": "2026-12-07", "meal": 1, "recipeId": "86" }
```
`title` darf bei `recipeId` fehlen (dann Rezeptname). Erlaubt, wenn `days[].canPropose` (Kinder auch nach dem Stichtag; für vergangene Tage 403). Wer vorschlägt, stimmt automatisch dafür, solange die Person noch abstimmen darf (`canEdit`); nach dem Stichtag bekommt ein Kinder-Vorschlag keine Stimme und ein doppelter zählt nicht als Stimme. Gibt es das Gericht im selben Slot schon (gleicher Titel ohne Groß/Klein oder gleiches Rezept), wird stattdessen eine Stimme gezählt:
```json
{ "proposal": { "id": 1, "date": "2026-12-07", "meal": 1, "title": "Pizza", "recipeId": null, "votes": 2 }, "merged": true }
```

### `DELETE /families/{id}/proposals/{proposalId}`
Eigene Vorschläge (solange der Tag nicht vorbei ist), Eltern alle. `proposals[].canDelete` sagt, ob es erlaubt ist.

### `POST /families/{id}/proposals/{proposalId}/vote` · `DELETE …/vote`
Stimme abgeben/zurücknehmen (idempotent). Eine Person kann für mehrere Vorschläge stimmen, pro Vorschlag einmal. Antwort: Kurzform des Vorschlags wie oben.

Optionaler Body `{ "uid": "lena" }`: Eltern stimmen im Namen eines Mitglieds ab (z. B. am gemeinsamen iPad im Anzeigemodus). Es gelten die Regeln dieses Mitglieds (Kinder nur bis zum Stichtag). Kein Elternteil → 403, kein Mitglied → 404.

### `POST /families/{id}/decisions` (Eltern)
```json
{ "proposalId": 2 }
{ "date": "2026-12-07", "meal": 0, "title": "Reste" }
{ "date": "2026-12-07", "meal": 0, "recipeId": "86" }
{ "date": "2026-12-07", "meal": 0, "title": "Rotkraut", "add": true }
{ "proposalId": 5, "add": true }
```
Ohne `add` ersetzt das Gericht alles, was für die Mahlzeit festgelegt war. Mit **`"add": true`** (seit 0.8.0) kommt es zu den bereits festgelegten Gerichten dazu, höchstens 8 pro Mahlzeit (sonst 400). Dasselbe Gericht (gleicher Vorschlag oder gleicher Titel und gleiches Rezept) nochmal festlegen ändert nichts. Die Einkaufsliste bleibt unverändert, bis jemand „Einkaufsliste aktualisieren“ auslöst.
```json
{ "decision": { … }, "suggestionsAdded": 0 }
```
`suggestionsAdded` ist seit 0.4.0 immer 0 und bleibt nur für ältere Apps erhalten.

### `POST /families/{id}/plan/decide-leaders` (Eltern)
„Spitzenreiter übernehmen“: `{ "week": "2026-W50" }` (optional, Standard aktuelle Woche). Legt jede noch nicht festgelegte Mahlzeit ab heute mit ihrem Spitzenreiter fest; Festgelegtes bleibt. Antwort: `{ "decided": 3, "decisions": [ … ] }`.

### `DELETE /families/{id}/decisions/{date}/{meal}` (Eltern)
z. B. `DELETE /families/1/decisions/2026-12-07/1`. Hebt alle Festlegungen der Mahlzeit auf. Die Zutaten verschwinden beim nächsten „Einkaufsliste aktualisieren“.

### `DELETE /families/{id}/decisions/{decisionId}` (Eltern, seit 0.8.0)
Nimmt ein einzelnes Gericht aus der Mahlzeit (z. B. nur das Rotkraut). → `{ "deleted": true }`

## Einkaufsliste

### Artikel
```json
{
  "id": 1, "name": "Milch", "icon": "🥛", "category": "milch",
  "quantity": 1, "unit": "l", "haveQuantity": 0.5, "openQuantity": 0.5,
  "note": null,
  "status": "open", "done": false,
  "source": "Pfannkuchen · Mo 07.12.", "decisionId": 1, "fromPlan": true,
  "createdBy": "mama", "createdByDisplayName": "Mama", "createdAt": 1796283468,
  "doneBy": null, "doneAt": null,
  "canDelete": false,
  "display": { "open": "0,5 l", "quantity": "1 l", "have": "0,5 l" }
}
```
- **Teilmengen:** `quantity` = benötigt, `haveQuantity` = schon da, `openQuantity` = `quantity - haveQuantity` (das muss gekauft werden). Ohne `quantity` sind alle Mengen `null`.
- `status`: `suggested` (Vorschlag aus dem Wochenplan, „Haben wir das schon?“), `open` (auf der Liste), `done` (abgehakt).
- `display`: fertig formatierte deutsche Anzeige.
- `isDish` (seit 0.8.0): der Artikel ist ein Gericht ohne Rezept aus dem Wochenplan (Erinnerung, die Zutaten zu ergänzen).
- `fromPlan`: Artikel stammt aus einem Gericht des Wochenplans (`decisionId` gesetzt). Nur solche Artikel entfernt der Abgleich; selbst eingetragene nie.
- `icon` (Emoji) und `category` (Kategorie-ID, siehe `GET /catalog`) ermittelt der Server aus dem Namen, auch für freie Eingaben („Vollmilch“ → 🥛, „Apfelsaft“ → 🧃). Die Weboberfläche sortiert offene Artikel nach `category`-Reihenfolge.

### `GET /families/{id}/shopping?list=2`
`list` optional (seit 0.8.0): nur Artikel dieser Liste (`0` = Hauptliste). Ohne `list` kommen wie bisher die Artikel aller Listen. Vorschläge aus dem Wochenplan gehören noch zu keiner Liste und kommen immer alle.
```json
{
  "deadline": null, "open": true, "canAdd": true, "canSetDeadline": false,
  "items": [ /* offene, danach erledigte (neueste zuerst) */ ],
  "suggestions": [ /* status = suggested */ ],
  "planSync": { "pending": false, "newDishes": 0, "removedDishes": 0 },
  "listId": null,
  "lists": [ { "id": 0, "name": "Einkaufsliste", "icon": "🛒", "isMain": true, "categories": [], "position": -1, "groceries": null, "openCount": 3 }, … ],
  "groceriesAvailable": false,
  "counts": { "open": 2, "done": 1, "suggestions": 5, "badge": 7 }
}
```
`counts` zählt immer über alle Listen.

## Mehrere Einkaufslisten (seit 0.8.0)

Eine Familie hat immer die Hauptliste „Einkaufsliste“ (`id: 0`) und beliebig viele weitere, z. B. eine pro Geschäft (höchstens 12). Jeder Artikel hat `listId` (`0` = Hauptliste).

**Wohin kommt ein Artikel?** `listId` bei `POST …/shopping/items`, `POST …/suggestions/{id}/accept` und `…/accept-all`:
- Zahl: genau diese Liste.
- `"auto"`: die erste Liste (nach `position`), deren `categories` die Kategorie des Artikels enthält, sonst die Hauptliste. So landet „Zahnpasta“ von selbst auf „Drogerie“.
- weggelassen: Hauptliste (so verhalten sich Apps, die keine Listen kennen).

Verschieben: `PATCH …/shopping/items/{id}` mit `{ "listId": 2 }`. Zusammengeführt wird nur innerhalb derselben Liste.

- `GET /families/{id}/shopping/lists` – alle Listen, Hauptliste zuerst.
- `POST /families/{id}/shopping/lists` (Eltern) → 201 – `{ "name": "Drogerie", "icon": "💊", "categories": ["drogerie", "haushalt"], "groceriesListId": 4 }` (alles außer `name` optional; Kategorien siehe `GET /catalog`).
- `PUT /families/{id}/shopping/lists/{listId}` (Eltern) – dieselben Felder und `position`, alle optional. `groceriesListId: null` löst die Verknüpfung.
- `DELETE /families/{id}/shopping/lists/{listId}` (Eltern) – die Artikel der Liste wandern auf die Hauptliste. Die Hauptliste lässt sich weder ändern noch löschen (400).

Liste:
```json
{ "id": 3, "name": "dm", "icon": "💊", "isMain": false, "categories": ["drogerie"], "position": 3,
  "groceries": { "listId": 1, "name": "Drogerie dm", "linkedBy": "mama", "available": true } }
```

## Groceries (seit 0.8.0)

Ist die Nextcloud-App [Groceries](https://github.com/kammarc/nextcloud-groceries) installiert, kann jede Liste außer der Hauptliste mit einer Groceries-Liste verknüpft werden (`groceriesListId`). Familytable nutzt dafür die PHP-Schnittstelle von Groceries für andere Apps (`OCA\Groceries\Public\IShoppingListService`), es gibt keine harte Abhängigkeit.

- Wer verknüpft, muss in der Groceries-Liste schreiben dürfen; Familytable schreibt danach in ihrem Namen (`groceries.linkedBy`).
- Artikel, die auf eine verknüpfte Liste kommen (Eintragen, „Brauchen wir“, Verschieben), werden sofort nach Groceries geschickt und in Familytable nicht gespeichert. Bei Teilmengen geht nur der offene Rest hinüber. Die Antwort ist dann `{ "forwarded": true, "name": "Zahnpasta", "list": { … } }` (Eintragen), `{ "item": null, "forwarded": true, "list": { … } }` (accept) bzw. `{ "id": 12, "status": "forwarded", "forwarded": true }` (Verschieben).
- Zutaten von Gerichten tragen in Groceries das Gericht als Quelle. Wird das Gericht im Plan aufgehoben, entfernt „Einkaufsliste aktualisieren“ sie dort wieder (zählt bei `removedDishes` und `removed` mit).
- `GET /families/{id}/groceries/lists` → `{ "available": true, "lists": [{ "id": 1, "name": "Drogerie dm", "icon": "🛒", "openCount": 2 }] }` – Groceries-Listen, in die die Person schreiben darf (leer, wenn Groceries fehlt).
- Ist Groceries nicht mehr erreichbar, antworten Schreibzugriffe auf die verknüpfte Liste mit 400; Eltern lösen die Verknüpfung mit `groceriesListId: null`.

### `POST /families/{id}/shopping/items` → 201
```json
{ "name": "Milch", "quantity": 1, "unit": "l", "haveQuantity": 0.5, "note": "laktosefrei" }
{ "name": "1 l Milch" }
```
Alles außer `name` optional. **`clientId`** (z. B. UUID, max. 64 Zeichen): Wird derselbe Wert erneut geschickt (Offline-Warteschlange nach Verbindungsabbruch), kommt der bereits angelegte Artikel zurück statt eines Duplikats. Ohne `quantity`/`unit` wird `name` zerlegt („1 l Milch“ → 1, l, Milch); mit `"parse": false` abschaltbar. `haveQuantity >= quantity` → 400 („Es ist schon genug da“). Nach dem Einkaufstermin nur Eltern (403).

**Zusammenführen:** Steht ein Artikel mit gleichem Namen (ohne Groß/Klein) schon offen auf der Liste, entsteht kein zweiter. Mengen und `haveQuantity` werden addiert, auch über umrechenbare Einheiten (g/kg/mg, ml/cl/dl/l, ohne Einheit/Stück): 150 ml + 2 l = 2,15 l, ab 1000 g bzw. 1000 ml in kg bzw. l. Ohne Menge zählt die andere Menge; Notizen werden mit „ · “ verbunden. Bei unvereinbaren Einheiten (z. B. Stück und Liter) entsteht ein eigener Artikel. Doppelte offene Artikel, die trotzdem entstehen (ältere Versionen, `merge: false`, gleichzeitige Eingaben), führt `GET …/shopping` von selbst zusammen: der älteste Artikel mit Menge bleibt. Die Antwort ist dann der vorhandene Artikel mit `"merged": true` (Status 201). Mit `"merge": false` abschaltbar.

Jedes Eintragen (auch „Brauchen wir“, „Alle übernehmen“ und Wieder-Öffnen eines erledigten Artikels) zählt für die lernenden Vorschläge mit.

### `PATCH /families/{id}/shopping/items/{itemId}` (auch `PUT`)
Felder optional: `name`, `quantity`, `unit`, `haveQuantity`, `note`, `done` (true/false = abhaken/wieder öffnen). `null` löscht einen Wert. Abhaken geht immer, Details ändern nach dem Einkaufstermin nur Eltern.

Wird `haveQuantity >= quantity`, ist genug da: Ein Listen-Artikel wird automatisch abgehakt (`done: true`, außer `done` wird mitgeschickt). Ein Vorschlag (`suggested`) fällt weg; Antwort dann `{ "id": 12, "status": "removed", "removed": true }`.

### `DELETE /families/{id}/shopping/items/{itemId}`
Eigene Artikel und erledigte; Eltern alle.

### `POST /families/{id}/shopping/clear-done`
Alle erledigten entfernen → `{ "deleted": 3 }`.

### `POST /families/{id}/shopping/sync` – „Einkaufsliste aktualisieren“
Alle Mitglieder. Body optional: `{ "week": "2026-W50" }` beschränkt das Hinzufügen auf diese Woche.
- Festgelegte Rezept-Gerichte ab heute, deren Zutaten noch nicht übernommen sind, bringen ihre Zutaten als Vorschläge (`suggested`) auf die Liste.
- Seit 0.8.0: Festgelegte Gerichte **ohne Rezept** („TK-Pizza“) kommen selbst als ein Vorschlag mit `isDish: true` auf die Liste, als Erinnerung, die Zutaten zu ergänzen. „Auf die Liste“ (accept) trägt das Gericht als Artikel ein, „Erledigt“ (dismiss) entfernt die Erinnerung. Gerichte ohne Rezept, die vor 0.8.0 festgelegt wurden, gelten als abgeglichen.
- Vorschläge und offene Artikel von Gerichten, die nicht mehr festgelegt sind, werden entfernt.
- Selbst eingetragene Artikel (`fromPlan: false`) und Abgehaktes bleiben immer unberührt.

Antwort: `{ "added": 5, "removed": 4, "dishes": 1 }` (`added`/`removed` = Artikel, `dishes` = Gerichte mit neu übernommenen Zutaten).

### Vorschläge aus dem Wochenplan
- `POST …/shopping/suggestions/{itemId}/accept` – ohne Body: „Brauchen wir“ (ganze Menge auf die Liste).
- `POST …/shopping/suggestions/{itemId}/accept` mit `{ "haveQuantity": 0.5 }` – **teilweise da**: nur der Rest kommt auf die Liste. Reicht das Vorhandene, fällt der Vorschlag weg.
  Antwort: `{ "item": { … } | null, "removed": false | true, "merged": false | true }`
  Steht der Artikel schon offen auf der Liste (z. B. selbst eingetragene Milch), wird der Vorschlag dort hineingerechnet (gleiche Einheit: Menge addiert) und verschwindet; `item` ist dann der vorhandene Artikel, `merged: true`.
- `POST …/shopping/suggestions/{itemId}/dismiss` – „Haben wir“ (fällt weg).
- `POST …/shopping/suggestions/accept-all` – „Alle übernehmen“ → `{ "accepted": 5 }` (führt ebenfalls mit vorhandenen Artikeln zusammen).

### `PUT /families/{id}/shopping/deadline` (Eltern)
`{ "deadline": "2026-12-05T10:00" }` setzt den Einkaufstermin (ohne Offset = Zeitzone der Familie), `{ "deadline": null }` öffnet die Liste wieder ohne Frist. Antwort wie `GET …/shopping`.

## Schnelleingabe und Artikelkatalog

### `GET /catalog`
Eingebauter Katalog (gleich für alle Familien) in der Sprache des Nextcloud-Kontos. Ändert sich nur mit der App-Version und der Sprache → `version` und `language` (`de`, `it`, `en`) zum Zwischenspeichern:
```json
{
  "version": 2,
  "language": "de",
  "categories": [{ "id": "obst", "name": "Obst & Gemüse", "icon": "🥦", "order": 0 }, …],
  "items": [{ "name": "Milch", "icon": "🥛", "category": "milch", "unit": "l", "aliases": ["vollmilch", "h-milch", …] }, …]
}
```
Namen, Suchwörter und Kategorienamen sind übersetzt; Kategorie-IDs und `unit` sind in allen Sprachen gleich.

**Einheiten** werden immer in der deutschen Form gespeichert und ausgegeben (`Stück`, `Pck.`, `Dose`, …). Beim Schreiben werden italienische und englische Einheiten erkannt und umgewandelt (`"confezioni"` → `"Pck."`); Apps übersetzen sie für die Anzeige selbst.

Kategorien in Einkaufsreihenfolge: `obst`, `brot`, `milch`, `fleisch`, `fruehstueck`, `vorrat`, `gewuerze`, `tk`, `suess`, `getraenke`, `haushalt`, `drogerie`, `sonstiges`.

### `GET /families/{id}/shopping/suggest?q=mil&limit=24`
Fertig sortierte Vorschläge für die Schnelleingabe (Gedächtnis der Familie + Katalog):
```json
[{ "name": "Milch", "icon": "🥛", "category": "milch", "quantity": 1, "unit": "l",
   "useCount": 12, "lastUsed": 1796283468, "source": "history", "onList": 27 }]
```
- Ohne `q`: die meistgenutzten Artikel der Familie (Häufigkeit mit 30 Tagen Halbwertszeit), aufgefüllt mit beliebten Katalogartikeln.
- Mit `q`: Treffer am Anfang vor Wortanfang vor „enthält“, jeweils Bekanntes zuerst. Katalog-Suchwörter erscheinen als eigene Vorschläge („spag“ → „Spaghetti“).
- `quantity`/`unit`: zuletzt eingetragene Menge (bzw. Standardeinheit aus dem Katalog, dann ist `quantity` `null`).
- `onList`: ID des offenen Artikels, wenn er schon auf der Liste steht, sonst `null`.
- Eintragen per `POST …/shopping/items` mit `{ "name", "quantity", "unit", "parse": false }`.

### `GET /families/{id}/shopping/usage?limit=500`
Rohdaten des Gedächtnisses, für Apps, die selbst sortieren:
```json
[{ "name": "Milch", "icon": "🥛", "category": "milch", "count": 12, "lastUsed": "2026-12-03T09:43:22+01:00", "quantity": 1, "unit": "l" }]
```

### `POST /families/{id}/shopping/history/forget`
`{ "name": "Milchreis" }` entfernt einen Artikel aus dem Gedächtnis (z. B. Tippfehler) → `{ "forgotten": true }`.

## Kochbuch

Rezepte kommen direkt aus dem Rezeptordner der App „Kochbuch“ (Cookbook) – ein Unterordner pro Rezept mit `recipe.json`. `recipeId` ist die Datei-ID des Rezeptordners (wie in Cookbook).

- `GET /families/{id}/cookbook/search?q=spag&limit=20` → `[{ "id": "85", "name": "Spaghetti Bolognese", "url": "…/apps/cookbook/#/recipe/85" }]` (leeres `q` = alle, alphabetisch)
- `GET /families/{id}/cookbook/recipes/{recipeId}` → `{ "id", "name", "ingredients": ["1 l Milch", …], "yield": 4, "url" }`
- `PUT /families/{id}/cookbook` (Eltern): `{ "use": "mine" }` übernimmt das eigene Kochbuch; `{ "folder": "/Rezepte" }` bzw. `{ "folder": null }` ändert den Ordner – nur die Person, deren Kochbuch verwendet wird.

## Beispiel (curl)

```sh
S=https://cloud.example.org; A='kind:APP-PASSWORT'
curl -u "$A" -H 'OCS-APIREQUEST: true' "$S/index.php/apps/familytable/api/v1/families"
curl -u "$A" -H 'OCS-APIREQUEST: true' -H 'Content-Type: application/json' \
  -d '{"date":"2026-12-07","meal":1,"title":"Pizza"}' \
  "$S/index.php/apps/familytable/api/v1/families/1/proposals"
```
