# Familientisch – JSON-API (v1)

Dieselbe API nutzen die Weboberfläche und externe Apps (iOS). Alle Texte in Fehlermeldungen sind deutsch.

- **Basis:** `https://<server>/index.php/apps/familientisch/api/v1`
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

Fehlerkörper: `{ "error": "Deutsche Meldung für die Oberfläche" }`.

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

Eine Familie ist eine Nextcloud-Gruppe; Mitglied ist, wer in der Gruppe ist. Neue Mitglieder kommen nur über die Gruppe dazu. Wer die Familie anlegt (`ownerUid`), ist immer Elternteil.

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
  "counts": { "open": 2, "done": 1, "suggestions": 5, "badge": 7 }
}]
```
`voteDeadline.weekday`: 1 = Montag … 7 = Sonntag, in der **Vorwoche** der geplanten Woche. `counts.badge` = offene Artikel + Vorschläge (Zähler am Tab).

### `GET /groups`
Gruppen der Person, aus denen noch keine Familie angelegt wurde: `[{ "id": "familie", "displayName": "familie", "memberCount": 3 }]`

### `POST /families` → 201
```json
{ "groupId": "familie", "name": "Familie Heidkamp" }
```
`name` optional (Standard: Gruppenname). Antwort wie `GET /families/{id}`. 409, wenn die Gruppe schon eine Familie hat.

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
`cookbook.folder` sieht nur die Person, deren Kochbuch verwendet wird (sonst `null`).

### `PUT /families/{id}` (Eltern)
Alle Felder optional: `{ "name": "…", "meals": ["Frühstück", "Mittagessen", "Abendessen"], "voteWeekday": 5, "voteTime": "18:00", "timezone": "Europe/Berlin" }` – 1 bis 6 Mahlzeiten.

### `PUT /families/{id}/parents` (Eltern)
`{ "parents": ["papa"] }` – vollständige Liste; die anlegende Person bleibt immer Elternteil.

### `DELETE /families/{id}` (nur anlegende Person)
Löscht die Familie mit Wochenplan und Einkaufsliste. Die Nextcloud-Gruppe bleibt.

## Wochenplan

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
  "canDecide": false,
  "days": [{
    "date": "2026-12-07", "weekday": "Montag", "weekdayShort": "Mo", "isToday": false,
    "meals": [{
      "index": 1, "name": "Abendessen",
      "decision": null,
      "proposals": [{
        "id": 1, "title": "Pizza", "recipeId": null, "recipeUrl": null,
        "createdBy": "kind", "createdByDisplayName": "Kind", "createdAt": 1796283461,
        "votes": 2, "voters": [{ "uid": "kind", "displayName": "Kind" }, { "uid": "papa", "displayName": "Papa" }],
        "myVote": false, "isLeader": true, "canDelete": true
      }]
    }]
  }]
}
```
- `proposals` sind nach Stimmen sortiert (bei Gleichstand der ältere zuerst); `isLeader` markiert den Spitzenreiter (nur bei mindestens einer Stimme).
- `canEdit`: Person darf in dieser Woche vorschlagen/abstimmen (vor dem Stichtag alle, danach nur Eltern).
- `canDecide`: Person ist Elternteil.
- `decision` (wenn festgelegt):
  ```json
  { "id": 4, "date": "2026-12-07", "meal": 1, "title": "Pfannkuchen", "recipeId": "86",
    "recipeUrl": "https://…/index.php/apps/cookbook/#/recipe/86", "proposalId": 2,
    "decidedBy": "mama", "decidedByDisplayName": "Mama", "decidedAt": 1796283468 }
  ```

### `POST /families/{id}/proposals` → 201
```json
{ "date": "2026-12-07", "meal": 1, "title": "Pizza" }
{ "date": "2026-12-07", "meal": 1, "recipeId": "86" }
```
`title` darf bei `recipeId` fehlen (dann Rezeptname). Wer vorschlägt, stimmt automatisch dafür. Gibt es das Gericht im selben Slot schon (gleicher Titel ohne Groß/Klein oder gleiches Rezept), wird stattdessen eine Stimme gezählt:
```json
{ "proposal": { "id": 1, "date": "2026-12-07", "meal": 1, "title": "Pizza", "recipeId": null, "votes": 2 }, "merged": true }
```

### `DELETE /families/{id}/proposals/{proposalId}`
Eigene Vorschläge (vor dem Stichtag), Eltern alle.

### `POST /families/{id}/proposals/{proposalId}/vote` · `DELETE …/vote`
Stimme abgeben/zurücknehmen (idempotent). Eine Person kann für mehrere Vorschläge stimmen, pro Vorschlag einmal. Antwort: Kurzform des Vorschlags wie oben.

### `POST /families/{id}/decisions` (Eltern)
```json
{ "proposalId": 2 }
{ "date": "2026-12-07", "meal": 0, "title": "Reste" }
{ "date": "2026-12-07", "meal": 0, "recipeId": "86" }
```
Ersetzt eine bestehende Festlegung des Slots. Bei Rezepten landen die Zutaten als Vorschlag auf der Einkaufsliste.
```json
{ "decision": { … }, "suggestionsAdded": 5 }
```

### `DELETE /families/{id}/decisions/{date}/{meal}` (Eltern)
z. B. `DELETE /families/1/decisions/2026-12-07/1`. Hebt die Festlegung auf („Ändern“); noch nicht bestätigte Zutaten-Vorschläge verschwinden wieder.

## Einkaufsliste

### Artikel
```json
{
  "id": 1, "name": "Milch",
  "quantity": 1, "unit": "l", "haveQuantity": 0.5, "openQuantity": 0.5,
  "note": null,
  "status": "open", "done": false,
  "source": "Pfannkuchen · Mo 07.12.", "decisionId": 1,
  "createdBy": "mama", "createdByDisplayName": "Mama", "createdAt": 1796283468,
  "doneBy": null, "doneAt": null,
  "canDelete": false,
  "display": { "open": "0,5 l", "quantity": "1 l", "have": "0,5 l" }
}
```
- **Teilmengen:** `quantity` = benötigt, `haveQuantity` = schon da, `openQuantity` = `quantity - haveQuantity` (das muss gekauft werden). Ohne `quantity` sind alle Mengen `null`.
- `status`: `suggested` (Vorschlag aus dem Wochenplan, „Haben wir das schon?“), `open` (auf der Liste), `done` (abgehakt).
- `display`: fertig formatierte deutsche Anzeige.

### `GET /families/{id}/shopping`
```json
{
  "deadline": null, "open": true, "canAdd": true, "canSetDeadline": false,
  "items": [ /* offene, danach erledigte (neueste zuerst) */ ],
  "suggestions": [ /* status = suggested */ ],
  "counts": { "open": 2, "done": 1, "suggestions": 5, "badge": 7 }
}
```

### `POST /families/{id}/shopping/items` → 201
```json
{ "name": "Milch", "quantity": 1, "unit": "l", "haveQuantity": 0.5, "note": "laktosefrei" }
{ "name": "1 l Milch" }
```
Alles außer `name` optional. **`clientId`** (z. B. UUID, max. 64 Zeichen): Wird derselbe Wert erneut geschickt (Offline-Warteschlange nach Verbindungsabbruch), kommt der bereits angelegte Artikel zurück statt eines Duplikats. Ohne `quantity`/`unit` wird `name` zerlegt („1 l Milch“ → 1, l, Milch); mit `"parse": false` abschaltbar. `haveQuantity >= quantity` → 400 („Es ist schon genug da“). Nach dem Einkaufstermin nur Eltern (403).

### `PATCH /families/{id}/shopping/items/{itemId}` (auch `PUT`)
Felder optional: `name`, `quantity`, `unit`, `haveQuantity`, `note`, `done` (true/false = abhaken/wieder öffnen). `null` löscht einen Wert. Abhaken geht immer, Details ändern nach dem Einkaufstermin nur Eltern.

Wird `haveQuantity >= quantity`, ist genug da: Ein Listen-Artikel wird automatisch abgehakt (`done: true`, außer `done` wird mitgeschickt). Ein Vorschlag (`suggested`) fällt weg; Antwort dann `{ "id": 12, "status": "removed", "removed": true }`.

### `DELETE /families/{id}/shopping/items/{itemId}`
Eigene Artikel und erledigte; Eltern alle.

### `POST /families/{id}/shopping/clear-done`
Alle erledigten entfernen → `{ "deleted": 3 }`.

### Vorschläge aus dem Wochenplan
- `POST …/shopping/suggestions/{itemId}/accept` – ohne Body: „Brauchen wir“ (ganze Menge auf die Liste).
- `POST …/shopping/suggestions/{itemId}/accept` mit `{ "haveQuantity": 0.5 }` – **teilweise da**: nur der Rest kommt auf die Liste. Reicht das Vorhandene, fällt der Vorschlag weg.
  Antwort: `{ "item": { … } | null, "removed": false | true }`
- `POST …/shopping/suggestions/{itemId}/dismiss` – „Haben wir“ (fällt weg).
- `POST …/shopping/suggestions/accept-all` – „Alle übernehmen“ → `{ "accepted": 5 }`.

### `PUT /families/{id}/shopping/deadline` (Eltern)
`{ "deadline": "2026-12-05T10:00" }` setzt den Einkaufstermin (ohne Offset = Zeitzone der Familie), `{ "deadline": null }` öffnet die Liste wieder ohne Frist. Antwort wie `GET …/shopping`.

## Kochbuch

Rezepte kommen direkt aus dem Rezeptordner der App „Kochbuch“ (Cookbook) – ein Unterordner pro Rezept mit `recipe.json`. `recipeId` ist die Datei-ID des Rezeptordners (wie in Cookbook).

- `GET /families/{id}/cookbook/search?q=spag&limit=20` → `[{ "id": "85", "name": "Spaghetti Bolognese", "url": "…/apps/cookbook/#/recipe/85" }]` (leeres `q` = alle, alphabetisch)
- `GET /families/{id}/cookbook/recipes/{recipeId}` → `{ "id", "name", "ingredients": ["1 l Milch", …], "yield": 4, "url" }`
- `PUT /families/{id}/cookbook` (Eltern): `{ "use": "mine" }` übernimmt das eigene Kochbuch; `{ "folder": "/Rezepte" }` bzw. `{ "folder": null }` ändert den Ordner – nur die Person, deren Kochbuch verwendet wird.

## Beispiel (curl)

```sh
S=https://cloud.example.org; A='kind:APP-PASSWORT'
curl -u "$A" -H 'OCS-APIREQUEST: true' "$S/index.php/apps/familientisch/api/v1/families"
curl -u "$A" -H 'OCS-APIREQUEST: true' -H 'Content-Type: application/json' \
  -d '{"date":"2026-12-07","meal":1,"title":"Pizza"}' \
  "$S/index.php/apps/familientisch/api/v1/families/1/proposals"
```
