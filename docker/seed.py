#!/usr/bin/env python3
"""Demodaten für die lokale Familytable-Testumgebung.

Läuft im Hilfscontainer "seed" (siehe docker-compose.yml) und wird von ./dev.sh aufgerufen:

    seed.py recipes <uid>     Rezepte erzeugen und in /Rezepte von <uid> ablegen
    seed.py demo              Rezeptordner teilen, Kochbuch indizieren, Familien,
                              Wochenplan und Einkaufsliste über die REST-API anlegen

Nur Standardbibliothek, damit kein pip install nötig ist.
"""
from __future__ import annotations

import base64
import datetime as dt
import importlib.util
import json
import os
import shutil
import sys
import time
import urllib.error
import urllib.parse
import urllib.request

NC = os.environ.get("NC_URL", "http://app").rstrip("/")
PW = os.environ.get("DEMO_PASSWORD", "demo")
DATA = "/var/www/html/data"
API = "/index.php/apps/familytable/api/v1"
RECIPE_FOLDER = "Rezepte"

FAMILY_GROUP = "familie-muster"
GRAND_GROUP = "grosseltern"


# ---------------------------------------------------------------------------
# HTTP
# ---------------------------------------------------------------------------
class HttpError(Exception):
    def __init__(self, status, body):
        super().__init__(f"HTTP {status}: {body[:300]}")
        self.status = status
        self.body = body


def req(user, method, path, data=None, form=None, headers=None, ok=(200, 201, 204, 207)):
    url = path if path.startswith("http") else NC + path
    hdr = {
        "Authorization": "Basic " + base64.b64encode(f"{user}:{PW}".encode()).decode(),
        "OCS-APIREQUEST": "true",
        "Accept": "application/json",
    }
    body = None
    if data is not None:
        body = json.dumps(data).encode()
        hdr["Content-Type"] = "application/json"
    elif form is not None:
        body = urllib.parse.urlencode(form).encode()
        hdr["Content-Type"] = "application/x-www-form-urlencoded"
    hdr.update(headers or {})
    r = urllib.request.Request(url, data=body, method=method, headers=hdr)
    try:
        with urllib.request.urlopen(r, timeout=300) as resp:
            raw = resp.read().decode() or "null"
            status = resp.status
    except urllib.error.HTTPError as e:
        raw = e.read().decode()
        status = e.code
    if status not in ok:
        raise HttpError(status, raw)
    try:
        return json.loads(raw)
    except json.JSONDecodeError:
        return raw


def api(user, method, path, data=None, **kw):
    return req(user, method, API + path, data=data, **kw)


def try_api(user, method, path, data=None, fallback_user=None):
    """API-Aufruf; bei 403 (z. B. Stichtag vorbei) ersatzweise als Elternteil."""
    try:
        return api(user, method, path, data)
    except HttpError as e:
        if e.status == 403 and fallback_user:
            return api(fallback_user, method, path, data)
        raise


# ---------------------------------------------------------------------------
# Rezepte
# ---------------------------------------------------------------------------
def load_generator():
    spec = importlib.util.spec_from_file_location("generate", "/seed/recipes/generate.py")
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)
    return mod


def cmd_recipes(uid):
    # Home-Verzeichnis anlegen lassen (passiert beim ersten Zugriff)
    req(uid, "PROPFIND", f"/remote.php/dav/files/{uid}/", headers={"Depth": "0"})
    home = os.path.join(DATA, uid, "files")
    for _ in range(30):
        if os.path.isdir(home):
            break
        time.sleep(1)
    else:
        sys.exit(f"Home-Verzeichnis {home} fehlt")
    target = os.path.join(home, RECIPE_FOLDER)
    if os.path.isdir(target):
        shutil.rmtree(target)
    gen = load_generator()
    gen.main(["generate.py", target])
    for root, dirs, files in os.walk(target):
        os.chown(root, 33, 33)
        for f in files:
            os.chown(os.path.join(root, f), 33, 33)


# ---------------------------------------------------------------------------
# Demo-Familien
# ---------------------------------------------------------------------------
def monday(offset_weeks=0):
    today = dt.date.today()
    return today - dt.timedelta(days=today.weekday()) + dt.timedelta(weeks=offset_weeks)


def iso_week(d):
    y, w, _ = d.isocalendar()
    return f"{y}-W{w:02d}"


class Family:
    def __init__(self, fid, owner):
        self.id = fid
        self.owner = owner
        self.recipes = {}

    def recipe(self, name):
        if name in self.recipes:
            return self.recipes[name]
        res = api(self.owner, "GET", f"/families/{self.id}/cookbook/search?" + urllib.parse.urlencode({"q": name, "limit": 10}))
        hit = next((r for r in res if r["name"].lower() == name.lower()), None)
        self.recipes[name] = hit["id"] if hit else None
        if not hit:
            print(f"  ! Rezept nicht gefunden: {name}")
        return self.recipes[name]

    def propose(self, user, date, meal, dish, parent=None):
        rid = self.recipe(dish) if not dish.startswith("!") else None
        payload = {"date": date.isoformat(), "meal": meal}
        if rid:
            payload["recipeId"] = rid
        else:
            payload["title"] = dish.lstrip("!")
        res = try_api(user, "POST", f"/families/{self.id}/proposals", payload, fallback_user=parent or self.owner)
        return res["proposal"]["id"]

    def vote(self, user, pid, parent=None):
        try:
            try_api(user, "POST", f"/families/{self.id}/proposals/{pid}/vote", {}, fallback_user=None)
        except HttpError as e:
            if e.status not in (403, 409):
                raise

    def decide(self, user, pid):
        return api(user, "POST", f"/families/{self.id}/decisions", {"proposalId": pid})

    def item(self, user, name, quantity=None, unit=None, have=None, note=None):
        payload = {"name": name}
        if quantity is not None:
            payload["quantity"] = quantity
        if unit:
            payload["unit"] = unit
        if have:
            payload["haveQuantity"] = have
        if note:
            payload["note"] = note
        return try_api(user, "POST", f"/families/{self.id}/shopping/items", payload, fallback_user=self.owner)


def ensure_family(owner, group, name):
    for f in api(owner, "GET", "/families"):
        if f["groupId"] == group:
            return f["id"], False
    f = api(owner, "POST", "/families", {"groupId": group, "name": name})
    return f["id"], True


def share_folder(owner, group):
    shares = req(owner, "GET", f"/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json&path=/{RECIPE_FOLDER}")
    if any(s.get("share_with") == group for s in shares["ocs"]["data"]):
        return
    req(owner, "POST", "/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json",
        form={"path": f"/{RECIPE_FOLDER}", "shareType": 1, "shareWith": group, "permissions": 31})


def reindex(user):
    """Cookbook-Index aufbauen. False, wenn die Cookbook-App fehlt."""
    try:
        req(user, "POST", "/index.php/apps/cookbook/api/v1/reindex")
        return True
    except HttpError as e:
        if e.status == 404:
            return False
        print(f"  ! Cookbook-Reindex für {user} fehlgeschlagen ({e.status}) – Kochbuch einmal im Browser öffnen")
        return True


def seed_muster():
    fid, created = ensure_family("mama", FAMILY_GROUP, "Familie Muster")
    if not created:
        print("  Familie Muster existiert schon – Wochenplan/Einkauf werden nicht doppelt angelegt.")
        return
    api("mama", "PUT", f"/families/{fid}/parents", {"parents": ["papa"]})
    api("mama", "PUT", f"/families/{fid}", {"meals": ["Mittagessen", "Abendessen"]})
    fam = Family(fid, "mama")
    LUNCH, DINNER = 0, 1

    # Diese Woche: fast alles entschieden
    mon = monday(0)
    week_now = [
        ("Spaghetti Bolognese", "Gurkensalat mit Dill"),
        ("Hühnerfrikassee", "Brotzeitplatte"),
        ("Linsen mit Spätzle und Saitenwürstle", "Tomatencremesuppe"),
        ("Gemüse-Omelett", "Halloumi vom Blech mit Mediterranem Gemüse"),
        ("Fischstäbchen selbst gemacht", "Pizza Margherita"),
        ("Pfannkuchen mit Apfelmus", "Chili sin Carne"),
        ("Rinderrouladen", "Brotzeitplatte"),
    ]
    for i, (lunch, dinner) in enumerate(week_now):
        day = mon + dt.timedelta(days=i)
        for meal, dish in ((LUNCH, lunch), (DINNER, dinner)):
            pid = fam.propose("papa" if i % 2 else "mama", day, meal, dish)
            if i < 5 or meal == DINNER:
                fam.decide("mama", pid)

    # Nächste Woche: Kinder schlagen vor, alle stimmen ab, zwei Tage schon entschieden
    mon = monday(1)
    wishes = [
        (0, DINNER, "lena", "Pizza Salami", ["max", "papa"]),
        (0, DINNER, "mama", "Kürbisrisotto", []),
        (1, DINNER, "max", "Hamburger klassisch", ["lena"]),
        (1, DINNER, "papa", "Gemüselasagne", ["mama"]),
        (2, DINNER, "lena", "Kaiserschmarrn", ["max", "papa", "mama"]),
        (3, LUNCH, "max", "Mac and Cheese", ["lena"]),
        (3, DINNER, "mama", "Rotes Thai-Curry mit Süßkartoffel", ["papa"]),
        (4, DINNER, "papa", "Flammkuchen Elsässer Art", ["lena", "max"]),
        (5, LUNCH, "lena", "!Reste vom Vortag", []),
        (5, DINNER, "max", "Hähnchen-Nuggets aus dem Ofen", ["lena"]),
        (5, DINNER, "mama", "Lachs aus dem Ofen mit Zitronen-Kartoffeln", ["papa"]),
        (6, LUNCH, "papa", "Schweinebraten mit Kruste", ["mama"]),
        (6, DINNER, "lena", "Waffeln", ["max"]),
    ]
    first = {}
    for day, meal, who, dish, voters in wishes:
        pid = fam.propose(who, mon + dt.timedelta(days=day), meal, dish, parent="mama")
        for v in voters:
            fam.vote(v, pid)
        first.setdefault((day, meal), pid)
    fam.decide("mama", first[(0, DINNER)])
    fam.decide("papa", first[(2, DINNER)])

    # Übernächste Woche: ein paar frühe Wünsche
    mon = monday(2)
    for day, who, dish in ((0, "max", "Currywurst mit Pommes"), (2, "lena", "Pasta mit Spinat und Feta"), (4, "papa", "Käsespätzle")):
        fam.propose(who, mon + dt.timedelta(days=day), DINNER, dish, parent="mama")

    # Einkaufsliste: Vorschläge aus dem Plan teils übernehmen, teils als „haben wir schon“ markieren
    # Aus jeder Entscheidung entstehen Vorschläge („Haben wir das schon?“). Vorräte wegklicken,
    # einige ganz oder teilweise übernehmen und ~15 offen lassen, damit man das selbst testen kann.
    basics = ("salz", "pfeffer", "öl", "zucker", "mehl", "essig", "senf", "oregano", "paprikapulver",
              "muskat", "tomatenmark", "brühe", "wasser", "kümmel", "majoran", "zimt", "backpulver")
    # Seit 0.4.0 kommen Zutaten erst mit „Einkaufsliste aktualisieren“ auf die Liste
    try_api("mama", "POST", f"/families/{fid}/shopping/sync", {})
    shop = api("mama", "GET", f"/families/{fid}/shopping")
    kept = 0
    for n, s in enumerate(shop.get("suggestions", [])):
        name = s["name"].lower()
        if any(b in name for b in basics) or kept >= 15:
            api("mama", "POST", f"/families/{fid}/shopping/suggestions/{s['id']}/dismiss")
        elif n % 4 == 0 and s.get("quantity"):
            api("mama", "POST", f"/families/{fid}/shopping/suggestions/{s['id']}/accept",
                {"haveQuantity": round(s["quantity"] / 2, 2)})
        elif n % 4 == 1:
            api("mama", "POST", f"/families/{fid}/shopping/suggestions/{s['id']}/accept")
        else:
            kept += 1

    items = [
        ("mama", "Milch", 2, "l", 0.5, "1,5 %"),
        ("papa", "Eier", 10, "Stück", 4, None),
        ("mama", "Haferflocken", 1, "kg", 0.25, "zart"),
        ("lena", "Bananen", 6, "Stück", None, None),
        ("max", "Schokomüsli", None, None, None, "das mit den Kugeln"),
        ("papa", "Kaffeebohnen", 1, "kg", None, None),
        ("mama", "Butter", 500, "g", 250, None),
        ("lena", "Äpfel", 2, "kg", 0.5, "für die Brotdosen"),
        ("mama", "Toilettenpapier", 1, "Packung", None, None),
        ("papa", "Mineralwasser", 2, "Kisten", None, "still"),
        ("max", "Fruchtzwerge", None, None, None, None),
        ("mama", "Spülmaschinentabs", None, None, None, None),
    ]
    created_items = [fam.item(who, name, q, u, h, note) for who, name, q, u, h, note in items]
    for it in created_items:
        if it and it.get("name") in ("Kaffeebohnen", "Toilettenpapier", "Spülmaschinentabs"):
            api("papa", "PATCH", f"/families/{fid}/shopping/items/{it['id']}", {"done": True})
    print(f"  Familie Muster (id {fid}) mit Wochenplan und Einkaufsliste angelegt.")


def seed_grandparents():
    fid, created = ensure_family("oma", GRAND_GROUP, "Sonntagsessen bei Oma & Opa")
    if not created:
        return
    api("oma", "PUT", f"/families/{fid}/parents", {"parents": ["opa"]})
    api("oma", "PUT", f"/families/{fid}", {"meals": ["Mittagessen", "Kaffee & Kuchen"]})
    fam = Family(fid, "oma")
    sunday = monday(0) + dt.timedelta(days=6)
    pid = fam.propose("oma", sunday, 0, "Sauerbraten")
    fam.vote("opa", pid)
    fam.decide("oma", pid)
    pid = fam.propose("mama", sunday, 1, "Schwarzwälder Kirschtorte", parent="oma")
    fam.vote("opa", pid)
    fam.propose("opa", sunday, 1, "Bienenstich")
    next_sunday = sunday + dt.timedelta(days=7)
    fam.propose("mama", next_sunday, 0, "Weihnachtsgans mit Rotkohl und Klößen", parent="oma")
    fam.item("opa", "Sahne", 3, "Becher", 1, None)
    fam.item("oma", "Rotwein", 1, "Flasche", None, "für die Sauce")
    print(f"  Familie „Sonntagsessen bei Oma & Opa“ (id {fid}) angelegt.")


def cmd_demo():
    print("• Rezeptordner mit den Familien teilen …")
    share_folder("mama", FAMILY_GROUP)
    share_folder("mama", GRAND_GROUP)
    print("• Kochbuch-Index aufbauen (kann bei ~500 Rezepten etwas dauern) …")
    for u in ("mama", "papa", "lena", "max", "oma", "opa"):
        if not reindex(u):
            print("  ! Cookbook-App nicht aktiv – übersprungen (Familytable liest die Rezepte trotzdem).")
            break
    print("• Familien, Wochenplan und Einkaufsliste anlegen …")
    try:
        api("mama", "GET", "/me")
    except HttpError as e:
        sys.exit(f"Familytable-API nicht erreichbar ({e.status}). Ist die App aktiviert?")
    seed_muster()
    seed_grandparents()


def main(argv):
    if len(argv) >= 3 and argv[1] == "recipes":
        cmd_recipes(argv[2])
    elif len(argv) >= 2 and argv[1] == "demo":
        cmd_demo()
    else:
        print(__doc__)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv))
