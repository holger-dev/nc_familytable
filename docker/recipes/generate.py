#!/usr/bin/env python3
"""Erzeugt Demo-Rezepte im Format der Nextcloud-Cookbook-App.

Alle Rezepte sind eigene, frei formulierte Texte (Lizenz: CC0, siehe README).
Sie entstehen aus zwei Quellen:

* klassiker.txt   – einzeln ausgeschriebene Rezepte (einfaches Textformat)
* den Bausteinen in diesem Skript – Rezeptfamilien (Suppen, Wok, Curry …),
  die aus Zutatenlisten zusammengesetzt werden

Ausgabe: <ziel>/<Rezeptname>/recipe.json  (ein Ordner pro Rezept)

    python3 generate.py /pfad/zum/ziel [--limit 500]
"""
from __future__ import annotations

import json
import os
import random
import re
import sys
from datetime import datetime, timedelta, timezone

HERE = os.path.dirname(os.path.abspath(__file__))

# Zutaten, die ein Rezept nicht-vegetarisch bzw. nicht-vegan machen (Wortbestandteile)
MEAT = ["hähnchen", "huhn", "pute", "rind", "schwein", "hack", "speck", "schinken", "wurst", "würste",
        "salami", "chorizo", "lamm", "kassler", "würstchen", "mettenden", "geflügel", "leberkäse",
        "gulasch", "fleisch", "bacon", "kalb", "gans", "entenbrust", "corned", "guanciale", "brät",
        "lachs", "thunfisch", "garnele", "fisch", "kabeljau", "forelle", "hering", "matjes", "rollm",
        "scholle", "sardelle", "muschel", "krabbe", "zander", "pangasius", "dorsch"]
MEAT_EXCEPT = ["gehackt", "hackbrett"]
ANIMAL_WORDS = {"ei", "eier", "eigelb", "eiweiß", "eigelbe"}
ANIMAL = ["milch", "sahne", "butter", "käse", "quark", "joghurt", "schmand", "crème", "mozzarella",
          "parmesan", "feta", "honig", "gouda", "ricotta", "mascarpone", "halloumi", "pecorino",
          "gelatine", "skyr", "kefir", "burrata", "cheddar", "raclette", "camembert", "mayonnaise",
          "remoulade", "schmalz", "vanillesoße", "eierlikör", "gorgonzola", "gruyère", "fontina",
          "tzatziki", "löffelbiskuit", "vanilleeis", "tortellini", "spätzle", "maultasche"]
VEGAN_OK = ["kokosmilch", "hafermilch", "sojamilch", "mandelmilch", "pflanzenmilch", "kokosjoghurt",
            "sojajoghurt", "erdnussbutter", "mandelmus", "kakaobutter", "margarine", "räuchertofu"]


def _words(text: str) -> list[str]:
    return re.findall(r"[a-zäöüßéèàâêîôûç]+", text.lower())


def classify(ingredients: list[str]) -> tuple[bool, bool]:
    """(vegetarisch, vegan) aus den Zutaten ableiten."""
    veg = vegan = True
    for line in ingredients:
        for w in _words(line):
            if any(w.startswith(x) for x in MEAT_EXCEPT):
                continue
            if any(m in w for m in MEAT):
                veg = vegan = False
            if any(ok in w for ok in VEGAN_OK):
                continue
            if w in ANIMAL_WORDS or any(a in w for a in ANIMAL):
                vegan = False
    return veg, vegan and veg


def iso(minutes: int) -> str:
    h, m = divmod(int(minutes), 60)
    return f"PT{h}H{m}M0S"


class Book:
    def __init__(self):
        self.recipes: list[dict] = []
        self.names: set[str] = set()

    def add(self, name, category, ingredients, steps, *, description="", keywords=(),
            yield_=4, prep=15, cook=0, tools=(), kids=False, auto_veg=True):
        name = name.strip()
        if name.lower() in self.names:
            return
        self.names.add(name.lower())
        kw = list(dict.fromkeys(k for k in keywords if k))
        if auto_veg:
            veg, vegan = classify(ingredients)
            if vegan:
                kw.append("vegan")
            if veg:
                kw.append("vegetarisch")
        total = prep + cook
        if total <= 30:
            kw.append("schnell")
        if kids:
            kw.append("kinderfreundlich")
        kw = list(dict.fromkeys(kw))
        self.recipes.append({
            "name": name,
            "description": description,
            "recipeCategory": category,
            "keywords": ",".join(kw),
            "recipeYield": yield_,
            "prepTime": iso(prep),
            "cookTime": iso(cook),
            "totalTime": iso(total),
            "recipeIngredient": ingredients,
            "recipeInstructions": steps,
            "tool": list(tools),
            "url": "",
            "image": "",
            "nutrition": {},
            "@context": "http://schema.org",
            "@type": "Recipe",
        })


# ---------------------------------------------------------------------------
# Klassiker aus klassiker.txt
# ---------------------------------------------------------------------------
# Format:
#   ## Name | Kategorie | tag1, tag2 | Portionen | Vorbereitung | Garzeit [| kids]
#   > Kurzbeschreibung
#   - Zutat
#   1. Schritt
def load_text(book: Book, path: str):
    cur = None

    def flush():
        if cur:
            book.add(cur["name"], cur["cat"], cur["ing"], cur["steps"], description=cur["desc"],
                     keywords=cur["kw"], yield_=cur["yield"], prep=cur["prep"], cook=cur["cook"],
                     kids=cur["kids"])

    with open(path, encoding="utf-8") as fh:
        for raw in fh:
            line = raw.rstrip()
            if not line or line.startswith("#!"):
                continue
            if line.startswith("## "):
                flush()
                parts = [p.strip() for p in line[3:].split("|")]
                cur = {"name": parts[0], "cat": parts[1],
                       "kw": [k.strip() for k in parts[2].split(",") if k.strip()],
                       "yield": int(parts[3]), "prep": int(parts[4]), "cook": int(parts[5]),
                       "kids": len(parts) > 6 and parts[6] == "kids",
                       "desc": "", "ing": [], "steps": []}
            elif line.startswith("> "):
                cur["desc"] = line[2:].strip()
            elif line.startswith("- "):
                cur["ing"].append(line[2:].strip())
            elif re.match(r"^\d+\. ", line):
                cur["steps"].append(re.sub(r"^\d+\. ", "", line).strip())
            else:
                raise ValueError(f"Unbekannte Zeile in {path}: {line!r}")
    flush()


# ---------------------------------------------------------------------------
# Rezeptfamilien
# ---------------------------------------------------------------------------
def cream_soups(book: Book):
    # (Name, Hauptzutat mit Menge, Extra-Zutaten, Gewürz/Topping-Hinweis, Tags, kids)
    soups = [
        ("Kürbissuppe mit Ingwer", "1 kg Hokkaido-Kürbis", ["1 Stück Ingwer (ca. 3 cm)", "200 ml Kokosmilch"], "Mit gerösteten Kürbiskernen servieren.", ["Herbst"], True),
        ("Möhren-Ingwer-Suppe", "800 g Möhren", ["1 Stück Ingwer (ca. 3 cm)", "1 Orange (Saft)"], "Mit etwas Orangenabrieb abschmecken.", ["günstig"], True),
        ("Brokkolicremesuppe", "2 Brokkoli", ["2 Kartoffeln", "100 ml Sahne"], "Ein paar Röschen als Einlage zurückbehalten.", [], True),
        ("Blumenkohlcremesuppe", "1 Blumenkohl", ["2 Kartoffeln", "100 ml Sahne", "1 Prise Muskat"], "Mit Muskat und Schnittlauch servieren.", ["Winter"], True),
        ("Erbsensuppe mit Minze", "750 g TK-Erbsen", ["1 Bund Minze", "100 g Crème fraîche"], "Minze erst am Ende mitpürieren, dann bleibt die Farbe frisch.", ["Frühling"], True),
        ("Tomatencremesuppe", "1 kg reife Tomaten", ["2 EL Tomatenmark", "1 TL Zucker", "100 ml Sahne"], "Mit Basilikum und Croutons servieren.", ["Sommer"], True),
        ("Spargelcremesuppe", "500 g weißer Spargel", ["30 g Butter", "2 EL Mehl", "150 ml Sahne"], "Spargelschalen in der Brühe auskochen, das gibt mehr Geschmack.", ["Frühling", "Spargel"], False),
        ("Pastinakensuppe", "700 g Pastinaken", ["1 Apfel", "100 ml Sahne"], "Mit gerösteten Haselnüssen bestreuen.", ["Winter"], False),
        ("Süßkartoffelsuppe mit Erdnuss", "800 g Süßkartoffeln", ["2 EL Erdnussbutter", "200 ml Kokosmilch", "1 Limette"], "Mit gehackten Erdnüssen und Koriander servieren.", [], True),
        ("Rote-Bete-Suppe", "600 g Rote Bete (vorgegart)", ["1 Apfel", "1 EL Meerrettich", "100 g Schmand"], "Mit einem Klecks Schmand und Dill anrichten.", ["Winter"], False),
        ("Zucchinicremesuppe", "3 Zucchini", ["1 Kartoffel", "100 g Frischkäse"], "Mit Zitronenabrieb frisch abschmecken.", ["Sommer", "günstig"], True),
        ("Champignoncremesuppe", "500 g Champignons", ["30 g Butter", "150 ml Sahne", "1 Zweig Thymian"], "Einige Pilzscheiben extra anbraten und obenauf geben.", ["Herbst"], False),
        ("Kartoffel-Lauch-Suppe", "800 g mehligkochende Kartoffeln", ["2 Stangen Lauch", "100 ml Sahne"], "Nicht ganz fein pürieren, ein paar Stücke dürfen bleiben.", ["günstig", "Klassiker"], True),
        ("Selleriecremesuppe mit Apfel", "1 Knollensellerie", ["2 Äpfel", "100 ml Sahne"], "Mit Apfelwürfeln und Petersilie servieren.", ["Winter"], False),
        ("Linsensuppe mit Kokos", "250 g rote Linsen", ["2 Möhren", "400 ml Kokosmilch", "1 TL Currypulver"], "Mit Limettensaft und Koriander frisch abschmecken.", ["günstig", "Hülsenfrüchte"], True),
        ("Paprikacremesuppe", "4 rote Paprika", ["1 Kartoffel", "1 TL geräuchertes Paprikapulver", "100 g Frischkäse"], "Paprika vorher im Ofen rösten, dann wird es süßer.", ["Sommer"], True),
        ("Maronensuppe", "400 g gegarte Maronen", ["1 Stange Lauch", "150 ml Sahne", "1 EL Butter"], "Ein paar Maronen grob hacken und als Topping anrösten.", ["Weihnachten", "Winter"], False),
        ("Spinatcremesuppe", "450 g Blattspinat (TK)", ["2 Kartoffeln", "100 g Frischkäse", "1 Prise Muskat"], "Mit einem halbierten, wachsweichen Ei servieren.", ["günstig"], True),
        ("Kohlrabicremesuppe", "3 Kohlrabi", ["1 Kartoffel", "100 ml Sahne"], "Die zarten Kohlrabiblätter fein hacken und darüberstreuen.", ["Frühling"], True),
        ("Bärlauchsuppe", "1 Bund Bärlauch", ["3 Kartoffeln", "100 ml Sahne"], "Bärlauch erst kurz vor dem Pürieren zugeben.", ["Frühling"], False),
    ]
    for name, main, extra, tip, tags, kids in soups:
        ing = [main, "1 Zwiebel", "1 Knoblauchzehe", "2 EL Olivenöl", "1 l Gemüsebrühe"] + extra + ["Salz", "Pfeffer"]
        main_word = main.split(" ", 2)[-1]
        steps = [
            f"Zwiebel und Knoblauch schälen und würfeln. {main_word} putzen und klein schneiden.",
            "Öl in einem großen Topf erhitzen, Zwiebel und Knoblauch darin glasig dünsten.",
            "Gemüse kurz mitdünsten, mit der Brühe ablöschen und zugedeckt 20 Minuten weich köcheln.",
            "Die übrigen Zutaten zugeben und alles mit dem Stabmixer fein pürieren.",
            f"Mit Salz und Pfeffer abschmecken. {tip}",
        ]
        book.add(name, "Suppen & Eintöpfe", ing, steps,
                 description=f"Cremige {name.split(' mit')[0]} für die ganze Familie.",
                 keywords=["Suppe", "Cremesuppe", "One-Pot", "Meal-Prep"] + tags, prep=15, cook=25, kids=kids)


WOK_PROTEINS = [
    ("Hähnchen", "500 g Hähnchenbrust", "in Streifen schneiden und in 1 EL Speisestärke wenden", ["Hähnchen"]),
    ("Rind", "400 g Rinderhüftsteak", "in dünne Streifen schneiden", ["Rind"]),
    ("Tofu", "400 g fester Tofu", "trocken tupfen, würfeln und in 1 EL Speisestärke wenden", ["Tofu"]),
    ("Garnelen", "400 g Garnelen (geschält)", "abspülen und trocken tupfen", ["Fisch & Meeresfrüchte"]),
    ("Schweinefilet", "500 g Schweinefilet", "in dünne Medaillons schneiden", ["Schwein"]),
    ("Ei", "4 Eier", "verquirlen", []),
]
WOK_VEG = [
    ("Brokkoli und Paprika", ["1 Brokkoli", "1 rote Paprika", "2 Frühlingszwiebeln"]),
    ("Pak Choi und Pilzen", ["2 Pak Choi", "250 g Champignons", "1 Möhre"]),
    ("Zuckerschoten und Möhren", ["200 g Zuckerschoten", "2 Möhren", "2 Frühlingszwiebeln"]),
    ("Ananas und Paprika", ["1/2 Ananas", "1 rote Paprika", "1 grüne Paprika"]),
    ("Spitzkohl", ["1/2 Spitzkohl", "1 Möhre", "1 rote Zwiebel"]),
    ("Zucchini und Mais", ["1 Zucchini", "1 kleine Dose Mais", "1 rote Paprika"]),
]
WOK_SAUCES = [
    ("Teriyaki", ["4 EL Sojasauce", "2 EL Mirin", "1 EL Honig", "1 TL Speisestärke"]),
    ("Erdnuss", ["3 EL Erdnussbutter", "3 EL Sojasauce", "1 Limette (Saft)", "100 ml Wasser"]),
    ("süß-sauer", ["3 EL Ketchup", "2 EL Reisessig", "2 EL Zucker", "2 EL Sojasauce", "1 TL Speisestärke"]),
    ("Knoblauch-Ingwer", ["4 EL Sojasauce", "2 Knoblauchzehen", "1 Stück Ingwer (2 cm)", "1 TL Sesamöl"]),
    ("Sweet-Chili", ["4 EL Sweet-Chili-Sauce", "2 EL Sojasauce", "1 Limette (Saft)"]),
    ("Hoisin", ["4 EL Hoisinsauce", "2 EL Sojasauce", "1 EL Reisessig"]),
]


def wok(book: Book):
    rnd = random.Random(7)
    for pi, (pname, pmain, pprep, ptags) in enumerate(WOK_PROTEINS):
        for vi, (vname, vlist) in enumerate(WOK_VEG):
            sname, slist = WOK_SAUCES[(pi + vi) % len(WOK_SAUCES)]
            side = rnd.choice(["300 g Basmatireis", "250 g Mie-Nudeln", "300 g Jasminreis"])
            if pname == "Ei":
                name = f"Gebratener Reis mit Ei, {vname}" if "reis" in side.lower() else f"Gebratene Nudeln mit Ei, {vname}"
            else:
                name = f"{pname}-Pfanne mit {vname} ({sname})"
            ing = [pmain] + vlist + slist + [side, "2 EL neutrales Öl", "1 EL Sesam"]
            steps = [
                f"{side.split(' ', 2)[-1]} nach Packungsanweisung garen.",
                f"{pmain.split(' ', 2)[-1]} {pprep}.",
                "Gemüse waschen, putzen und in mundgerechte Stücke schneiden.",
                f"Für die {sname}-Sauce alle Saucenzutaten verrühren.",
                f"Öl im Wok stark erhitzen. {pname} darin 3–4 Minuten anbraten und herausnehmen.",
                "Gemüse im Wok 4–5 Minuten unter Rühren bissfest braten.",
                f"{pname} zurück in den Wok geben, Sauce angießen und kurz aufkochen lassen. Mit Sesam bestreut servieren.",
            ]
            book.add(name, "Hauptgerichte", ing, steps,
                     description=f"Schnelles Pfannengericht mit {sname}-Sauce – perfekt für den Feierabend.",
                     keywords=["Asiatisch", "Wok", "Feierabend"] + ptags, prep=15, cook=15,
                     tools=["Wok oder große Pfanne"], kids=sname in ("süß-sauer", "Teriyaki", "Erdnuss"))


CURRY_BASES = [
    ("Rotes Thai-Curry", ["2 EL rote Currypaste", "400 ml Kokosmilch", "1 EL Sojasauce", "1 Limette"], "Asiatisch"),
    ("Grünes Thai-Curry", ["2 EL grüne Currypaste", "400 ml Kokosmilch", "1 Bund Thai-Basilikum", "1 Limette"], "Asiatisch"),
    ("Mildes Kokos-Curry", ["1 EL mildes Currypulver", "1 TL Kurkuma", "400 ml Kokosmilch", "1 Stück Ingwer (2 cm)"], "Indisch"),
    ("Tikka-Masala-Curry", ["2 TL Garam Masala", "1 TL Kurkuma", "400 g passierte Tomaten", "150 g Naturjoghurt"], "Indisch"),
]
CURRY_MAINS = [
    ("mit Hähnchen", ["500 g Hähnchenbrust"], ["Hähnchen"], True),
    ("mit Kichererbsen und Spinat", ["2 Dosen Kichererbsen", "200 g Babyspinat"], ["Hülsenfrüchte"], True),
    ("mit Süßkartoffel", ["2 Süßkartoffeln", "1 rote Paprika"], [], True),
    ("mit Garnelen", ["400 g Garnelen"], ["Fisch & Meeresfrüchte"], False),
    ("mit Blumenkohl", ["1 Blumenkohl", "1 Dose Kichererbsen"], [], False),
    ("mit Kürbis", ["800 g Hokkaido-Kürbis", "200 g Babyspinat"], ["Herbst"], True),
]


def curries(book: Book):
    for bname, bing, cuisine in CURRY_BASES:
        for mname, ming, mtags, kids in CURRY_MAINS:
            name = f"{bname} {mname}"
            ing = ming + bing + ["1 Zwiebel", "2 Knoblauchzehen", "2 EL Öl", "300 g Basmatireis", "Salz"]
            steps = [
                "Reis nach Packungsanweisung garen.",
                "Zwiebel und Knoblauch fein hacken, Hauptzutaten in mundgerechte Stücke schneiden.",
                "Öl in einem Topf erhitzen, Zwiebel und Knoblauch anschwitzen, Gewürze bzw. Currypaste 1 Minute mitrösten.",
                f"Die Hauptzutaten ({mname[4:]}) zugeben und kurz anbraten.",
                "Kokosmilch bzw. Tomaten angießen und alles 15–20 Minuten sanft köcheln lassen.",
                "Mit Salz und ggf. Limettensaft abschmecken und mit dem Reis servieren.",
            ]
            book.add(name, "Hauptgerichte", ing, steps,
                     description=f"Aromatisches {bname.lower()} {mname} – ein Topf, viel Geschmack.",
                     keywords=["Curry", cuisine, "One-Pot"] + mtags, prep=15, cook=25, kids=kids and "Mild" in bname)


SHEET_PANS = [
    ("Hähnchenschenkel", "4 Hähnchenschenkel", 45, ["Hähnchen"]),
    ("Lachs", "4 Lachsfilets", 15, ["Fisch & Meeresfrüchte"]),
    ("Halloumi", "2 Packungen Halloumi (à 225 g)", 15, []),
    ("Bratwurst", "6 Bratwürste", 25, ["Schwein"]),
    ("Feta", "2 Packungen Feta (à 200 g)", 20, []),
    ("Kichererbsen", "2 Dosen Kichererbsen", 30, ["Hülsenfrüchte"]),
]
SHEET_VEG = [
    ("Kartoffeln und Rosmarin", ["1 kg kleine Kartoffeln", "2 Zweige Rosmarin", "1 rote Zwiebel"], 40),
    ("Mediterranem Gemüse", ["2 Zucchini", "2 rote Paprika", "250 g Kirschtomaten", "1 TL Oregano"], 30),
    ("Süßkartoffeln und Brokkoli", ["2 Süßkartoffeln", "1 Brokkoli", "1 TL Paprikapulver"], 35),
    ("Wurzelgemüse", ["4 Möhren", "2 Pastinaken", "1 kleine Knolle Sellerie", "1 EL Honig"], 40),
    ("Rosenkohl und Kürbis", ["500 g Rosenkohl", "1/2 Hokkaido-Kürbis", "1 EL Ahornsirup"], 35),
]


def sheet_pans(book: Book):
    for pname, pmain, ptime, ptags in SHEET_PANS:
        for vname, vlist, vtime in SHEET_VEG:
            name = f"{pname} vom Blech mit {vname}"
            total = max(ptime, vtime)
            later = total - ptime
            ing = [pmain] + vlist + ["4 EL Olivenöl", "2 Knoblauchzehen", "Salz", "Pfeffer", "1 Zitrone"]
            steps = [
                "Backofen auf 200 °C Umluft vorheizen.",
                "Gemüse waschen, putzen und in gleich große Stücke schneiden. Mit Öl, gepresstem Knoblauch, Salz und Pfeffer mischen und auf einem Backblech verteilen.",
                f"Gemüse in den Ofen schieben und insgesamt etwa {total} Minuten rösten.",
                (f"{pname} nach {later} Minuten würzen, zum Gemüse auf das Blech legen und mitgaren." if later > 0
                 else f"{pname} würzen und von Anfang an mit auf das Blech legen."),
                "Zitrone halbieren, Saft über das fertige Blech träufeln und direkt servieren.",
            ]
            book.add(name, "Hauptgerichte", ing, steps,
                     description="Alles auf ein Blech, der Ofen erledigt den Rest – wenig Abwasch.",
                     keywords=["Ofen", "Blechgericht", "wenig Abwasch"] + ptags, prep=15, cook=total,
                     tools=["Backblech"], kids=pname in ("Bratwurst", "Hähnchenschenkel", "Halloumi"))


PASTA = [
    # name, pasta, Zutaten, Schritte (Sauce), tags, kids
    ("Spaghetti aglio e olio", "500 g Spaghetti", ["6 Knoblauchzehen", "1 Chilischote", "100 ml Olivenöl", "1 Bund Petersilie", "Parmesan nach Belieben"],
     ["Knoblauch in dünne Scheiben schneiden, Chili fein hacken.", "Öl in einer großen Pfanne sanft erhitzen, Knoblauch und Chili darin goldgelb ziehen lassen.", "Nudeln mit etwas Kochwasser in die Pfanne geben, Petersilie unterheben und gut schwenken."], ["Italienisch"], False),
    ("Penne all'arrabbiata", "500 g Penne", ["800 g stückige Tomaten", "3 Knoblauchzehen", "1–2 Chilischoten", "3 EL Olivenöl", "1 Bund Petersilie"],
     ["Knoblauch und Chili fein hacken und in Öl anschwitzen.", "Tomaten zugeben, salzen und 15 Minuten einköcheln lassen.", "Nudeln untermischen und mit Petersilie bestreuen."], ["Italienisch", "scharf"], False),
    ("Spaghetti mit Tomatensauce und Basilikum", "500 g Spaghetti", ["800 g stückige Tomaten", "1 Zwiebel", "2 Knoblauchzehen", "2 EL Olivenöl", "1 Bund Basilikum", "1 TL Zucker", "50 g Parmesan"],
     ["Zwiebel und Knoblauch würfeln und in Öl glasig dünsten.", "Tomaten und Zucker zugeben, 20 Minuten leise köcheln lassen und salzen.", "Basilikum zupfen und unterheben, mit Parmesan servieren."], ["Italienisch", "günstig"], True),
    ("Pasta mit Brokkoli-Sahne-Sauce", "500 g Fusilli", ["1 Brokkoli", "200 ml Sahne", "100 g Frischkäse", "1 Knoblauchzehe", "50 g Parmesan"],
     ["Brokkoli in Röschen teilen und die letzten 4 Minuten mit den Nudeln garen.", "Knoblauch in etwas Butter anschwitzen, Sahne und Frischkäse einrühren.", "Nudeln und Brokkoli in der Sauce schwenken, Parmesan unterziehen."], [], True),
    ("Pasta mit Spinat und Feta", "500 g Penne", ["300 g Babyspinat", "200 g Feta", "1 Knoblauchzehe", "150 ml Sahne", "1 Prise Muskat"],
     ["Knoblauch hacken und in Öl andünsten, Spinat zugeben und zusammenfallen lassen.", "Sahne angießen, Feta hineinbröseln und kurz schmelzen lassen.", "Mit Muskat und Pfeffer würzen, Nudeln unterheben."], [], True),
    ("Pasta Carbonara", "500 g Spaghetti", ["150 g Guanciale oder Speck", "4 Eigelb", "1 Ei", "80 g Pecorino oder Parmesan", "schwarzer Pfeffer"],
     ["Speck würfeln und in einer Pfanne ohne Öl knusprig auslassen.", "Eigelbe, Ei und geriebenen Käse verquirlen, kräftig pfeffern.", "Pfanne vom Herd nehmen, heiße Nudeln zum Speck geben, Eiermasse und etwas Kochwasser unterrühren, bis es cremig ist."], ["Italienisch", "Klassiker", "Schwein"], True),
    ("Pasta mit Lachs-Sahne-Sauce", "500 g Tagliatelle", ["300 g Lachsfilet", "200 ml Sahne", "1 Zitrone", "1 Bund Dill", "1 Schalotte"],
     ["Schalotte fein würfeln und in Butter anschwitzen.", "Lachs würfeln, kurz mitbraten, mit Sahne ablöschen und 3 Minuten ziehen lassen.", "Mit Zitronenabrieb, Saft und Dill abschmecken, Nudeln unterheben."], ["Fisch & Meeresfrüchte"], True),
    ("Pasta mit Zucchini und Zitrone", "500 g Linguine", ["3 Zucchini", "1 Bio-Zitrone", "2 Knoblauchzehen", "4 EL Olivenöl", "50 g Parmesan", "1 Handvoll Minze"],
     ["Zucchini grob raspeln, Knoblauch fein hacken.", "Knoblauch in Öl anschwitzen, Zucchini zugeben und 4 Minuten braten.", "Zitronenabrieb und -saft, Nudeln, Parmesan und Minze untermischen."], ["Sommer"], False),
    ("Pasta mit Thunfisch-Tomaten-Sauce", "500 g Penne", ["2 Dosen Thunfisch (naturell)", "800 g stückige Tomaten", "1 Zwiebel", "2 EL Kapern", "1 Handvoll Oliven"],
     ["Zwiebel würfeln und in Öl glasig dünsten.", "Tomaten zugeben und 10 Minuten köcheln lassen.", "Abgetropften Thunfisch, Kapern und Oliven unterrühren, Nudeln untermischen."], ["Fisch & Meeresfrüchte", "günstig", "Vorrat"], False),
    ("Pesto-Nudeln mit Kirschtomaten", "500 g Trofie oder Fusilli", ["1 Glas Basilikumpesto (190 g)", "300 g Kirschtomaten", "50 g Pinienkerne", "50 g Parmesan"],
     ["Pinienkerne ohne Fett goldbraun rösten.", "Kirschtomaten halbieren.", "Nudeln mit Pesto, Tomaten und etwas Kochwasser mischen, mit Pinienkernen und Parmesan bestreuen."], ["Italienisch"], True),
    ("Pasta mit Pilzrahm", "500 g Tagliatelle", ["500 g Champignons", "1 Zwiebel", "200 ml Sahne", "1 Bund Petersilie", "1 EL Butter"],
     ["Pilze in Scheiben schneiden und in Butter kräftig anbraten.", "Zwiebel zugeben und glasig werden lassen.", "Sahne angießen, leicht einkochen lassen, mit Petersilie und Pfeffer würzen und Nudeln unterheben."], ["Herbst"], True),
    ("Pasta mit Kürbis-Salbei-Sauce", "500 g Rigatoni", ["600 g Hokkaido-Kürbis", "1 Zwiebel", "150 ml Sahne", "8 Salbeiblätter", "2 EL Butter", "50 g Parmesan"],
     ["Kürbis würfeln, mit Zwiebel in Butter anbraten, mit wenig Wasser 12 Minuten weich dünsten und pürieren.", "Sahne einrühren und abschmecken.", "Salbei in Butter knusprig braten, Nudeln mit der Sauce mischen und mit Salbeibutter und Parmesan servieren."], ["Herbst"], True),
    ("Nudeln mit Linsen-Bolognese", "500 g Spaghetti", ["200 g rote Linsen", "1 Zwiebel", "2 Möhren", "800 g passierte Tomaten", "2 EL Tomatenmark", "1 TL Oregano"],
     ["Zwiebel und Möhren fein würfeln und in Öl andünsten.", "Tomatenmark kurz mitrösten, Linsen, Tomaten und 300 ml Wasser zugeben.", "20 Minuten köcheln, bis die Linsen weich sind, kräftig würzen und mit den Nudeln servieren."], ["Hülsenfrüchte", "günstig"], True),
    ("Spaghetti mit Hackfleisch-Gemüse-Sauce", "500 g Spaghetti", ["400 g gemischtes Hackfleisch", "1 Zucchini", "1 Paprika", "1 Zwiebel", "800 g stückige Tomaten", "1 TL Oregano"],
     ["Hackfleisch krümelig anbraten, gewürfelte Zwiebel zugeben.", "Gemüse würfeln und mitbraten.", "Tomaten zugeben, 20 Minuten köcheln lassen und kräftig würzen."], ["Gemüse verstecken"], True),
    ("Pasta mit Erbsen und Schinken", "500 g Farfalle", ["300 g TK-Erbsen", "150 g Kochschinken", "200 ml Sahne", "50 g Parmesan"],
     ["Erbsen die letzten 3 Minuten mit den Nudeln kochen.", "Schinken würfeln und in Butter anbraten, Sahne angießen.", "Nudeln, Erbsen und Parmesan untermischen."], ["Schwein"], True),
    ("Gnocchi mit Salbeibutter", "800 g Gnocchi (Kühlregal)", ["80 g Butter", "10 Salbeiblätter", "50 g Parmesan"],
     ["Butter in einer Pfanne aufschäumen lassen und Salbei darin knusprig braten.", "Gnocchi direkt in der Pfanne goldbraun braten (nicht vorher kochen).", "Mit Parmesan und Pfeffer servieren."], ["Italienisch"], True),
    ("Gnocchi-Pfanne mit Tomaten und Mozzarella", "800 g Gnocchi (Kühlregal)", ["400 g Kirschtomaten", "1 Kugel Mozzarella", "1 Bund Basilikum", "2 Knoblauchzehen"],
     ["Gnocchi in Öl goldbraun braten.", "Kirschtomaten und Knoblauch zugeben und 5 Minuten schmoren lassen.", "Mozzarella zupfen, darauf verteilen, kurz schmelzen lassen und mit Basilikum bestreuen."], ["Italienisch"], True),
    ("Orecchiette mit Brokkoli und Wurst", "500 g Orecchiette", ["1 Brokkoli", "300 g grobe Bratwurst", "2 Knoblauchzehen", "1 Chilischote"],
     ["Wurstbrät aus der Haut drücken und krümelig anbraten.", "Brokkoliröschen mit den Nudeln garen.", "Knoblauch und Chili zur Wurst geben, Nudeln und Brokkoli mit etwas Kochwasser untermischen."], ["Italienisch", "Schwein"], False),
    ("Nudeln mit Gorgonzolasauce", "500 g Penne", ["150 g Gorgonzola", "200 ml Sahne", "50 g Walnüsse", "1 Birne"],
     ["Walnüsse grob hacken und ohne Fett rösten.", "Sahne erwärmen, Gorgonzola darin schmelzen.", "Birne würfeln, mit Nudeln und Sauce mischen, mit Walnüssen bestreuen."], [], False),
    ("Lasagne-Suppe", "250 g Lasagneplatten", ["400 g Rinderhackfleisch", "1 Zwiebel", "800 g stückige Tomaten", "1 l Gemüsebrühe", "125 g Mozzarella", "2 EL Tomatenmark"],
     ["Hackfleisch mit Zwiebel anbraten, Tomatenmark mitrösten.", "Tomaten und Brühe zugeben, Lasagneplatten in Stücke brechen und darin 12 Minuten garen.", "Mit Mozzarella und Basilikum servieren."], ["One-Pot", "Rind"], True),
    ("One-Pot-Pasta mit Tomate und Spinat", "500 g Spaghetti", ["400 g Kirschtomaten", "1 Zwiebel", "2 Knoblauchzehen", "200 g Babyspinat", "1 l Gemüsebrühe", "50 g Parmesan"],
     ["Nudeln, halbierte Tomaten, Zwiebel- und Knoblauchwürfel mit Brühe in einen großen Topf geben.", "Aufkochen und unter häufigem Rühren 10–12 Minuten kochen, bis die Flüssigkeit fast weg ist.", "Spinat und Parmesan unterheben."], ["One-Pot"], True),
    ("Käsespätzle-Nudeln mit Röstzwiebeln", "500 g Hörnchennudeln", ["200 g Bergkäse", "2 Zwiebeln", "2 EL Butter", "1 Bund Schnittlauch"],
     ["Zwiebeln in Ringe schneiden und in Butter langsam goldbraun braten.", "Nudeln abgießen und lagenweise mit geriebenem Käse in eine Schüssel geben.", "Mit Röstzwiebeln und Schnittlauch servieren."], ["Klassiker"], True),
    ("Mac and Cheese", "500 g Makkaroni", ["40 g Butter", "40 g Mehl", "600 ml Milch", "200 g Cheddar", "1 TL Senf"],
     ["Butter schmelzen, Mehl einrühren und anschwitzen.", "Milch nach und nach einrühren und 5 Minuten köcheln lassen.", "Käse und Senf einrühren, Nudeln untermischen. Nach Belieben mit Käse bestreut 10 Minuten überbacken."], ["Amerikanisch"], True),
    ("Pasta Primavera", "500 g Penne", ["1 Bund grüner Spargel", "200 g Erbsen", "1 Zucchini", "1 Bio-Zitrone", "100 g Crème fraîche"],
     ["Gemüse in Stücke schneiden und in Öl 5 Minuten braten.", "Crème fraîche, Zitronenabrieb und etwas Kochwasser zugeben.", "Nudeln unterheben und mit Parmesan servieren."], ["Frühling"], False),
    ("Pasta mit Hähnchen und Paprika-Sahne", "500 g Penne", ["400 g Hähnchenbrust", "2 rote Paprika", "200 ml Sahne", "1 EL Paprikapulver edelsüß"],
     ["Hähnchen in Streifen schneiden und anbraten.", "Paprika in Streifen zugeben und mitbraten.", "Mit Sahne ablöschen, würzen und Nudeln unterheben."], ["Hähnchen"], True),
    ("Asia-Nudelsalat mit Erdnussdressing", "250 g Soba- oder Mie-Nudeln", ["1 Gurke", "2 Möhren", "1 rote Paprika", "3 EL Erdnussbutter", "3 EL Sojasauce", "1 Limette"],
     ["Nudeln kochen und kalt abschrecken.", "Gemüse in feine Streifen schneiden.", "Erdnussbutter, Sojasauce, Limettensaft und etwas Wasser verrühren und alles mischen."], ["Asiatisch", "Meal-Prep"], True),
    ("Pasta alla Norma", "500 g Rigatoni", ["2 Auberginen", "800 g stückige Tomaten", "2 Knoblauchzehen", "100 g Ricotta salata oder Feta", "1 Bund Basilikum"],
     ["Auberginen würfeln und in reichlich Öl goldbraun braten.", "Knoblauch und Tomaten zugeben und 15 Minuten köcheln lassen.", "Nudeln untermischen, Käse darüberreiben und mit Basilikum servieren."], ["Italienisch"], False),
    ("Tortellini in Schinken-Sahne-Sauce", "500 g Tortellini (Kühlregal)", ["150 g Kochschinken", "200 ml Sahne", "100 g TK-Erbsen", "30 g Parmesan"],
     ["Schinken würfeln und kurz anbraten.", "Sahne und Erbsen zugeben und 3 Minuten köcheln.", "Tortellini garen, in der Sauce schwenken und mit Parmesan servieren."], ["Schwein"], True),
    ("Spaghetti mit Zitronen-Ricotta", "500 g Spaghetti", ["250 g Ricotta", "1 Bio-Zitrone", "50 g Parmesan", "1 Handvoll Basilikum"],
     ["Ricotta mit Zitronenabrieb, -saft, Parmesan und etwas Kochwasser cremig rühren.", "Nudeln abgießen und sofort mit der Creme mischen.", "Mit Basilikum und Pfeffer servieren."], [], True),
    ("Nudeln mit Rahmspinat und Ei", "500 g Bandnudeln", ["450 g Rahmspinat (TK)", "4 Eier", "1 Knoblauchzehe"],
     ["Rahmspinat mit Knoblauch erhitzen.", "Eier 6–7 Minuten wachsweich kochen.", "Nudeln mit Spinat mischen und mit halbierten Eiern servieren."], ["günstig"], True),
]


def pasta(book: Book):
    for name, base, ing, steps, tags, kids in PASTA:
        all_steps = [f"{base.split(' ', 2)[-1]} in reichlich Salzwasser nach Packungsanweisung bissfest garen. Etwas Kochwasser auffangen."] + steps
        book.add(name, "Pasta", [base] + ing + ["Salz", "Pfeffer"], all_steps,
                 description="Nudeln gehen immer – diese Variante ist schnell gemacht.",
                 keywords=["Pasta"] + tags, prep=10, cook=20, kids=kids)


SALADS = [
    ("Griechischer Salat", ["1 Gurke", "4 Tomaten", "1 grüne Paprika", "1 rote Zwiebel", "200 g Feta", "100 g Kalamata-Oliven"], "oregano", ["Griechisch", "Sommer"]),
    ("Kartoffelsalat mit Gurke", ["1 kg festkochende Kartoffeln", "1 Gurke", "1 Zwiebel", "1 Bund Dill"], "essig-brühe", ["Klassiker", "Grillen", "Party"]),
    ("Nudelsalat mit Pesto und Tomaten", ["400 g Fusilli", "250 g Kirschtomaten", "125 g Mozzarella-Kugeln", "4 EL Pesto", "1 Handvoll Rucola"], "pesto", ["Party", "Grillen"]),
    ("Linsensalat mit Feta", ["250 g Belugalinsen", "1 rote Paprika", "1 rote Zwiebel", "150 g Feta", "1 Bund Petersilie"], "senf", ["Hülsenfrüchte", "Meal-Prep"]),
    ("Couscous-Salat", ["250 g Couscous", "1 Gurke", "250 g Kirschtomaten", "1 Bund Minze", "1 Bund Petersilie", "1 Zitrone"], "zitrone", ["Orientalisch", "Meal-Prep"]),
    ("Caesar Salad mit Hähnchen", ["2 Römersalatherzen", "400 g Hähnchenbrust", "2 Scheiben Toastbrot", "50 g Parmesan"], "caesar", ["Hähnchen"]),
    ("Krautsalat", ["1/2 Weißkohl", "2 Möhren", "1 TL Kümmel"], "essig-öl", ["Klassiker", "Grillen", "günstig"]),
    ("Gurkensalat mit Dill", ["2 Gurken", "1 Bund Dill", "150 g Schmand"], "schmand", ["Klassiker", "Sommer", "Beilage"]),
    ("Tomaten-Mozzarella-Salat", ["6 Tomaten", "2 Kugeln Mozzarella", "1 Bund Basilikum"], "balsamico", ["Italienisch", "Sommer"]),
    ("Rucola-Salat mit Birne und Walnuss", ["150 g Rucola", "2 Birnen", "60 g Walnüsse", "100 g Ziegenkäse"], "honig-senf", ["Herbst"]),
    ("Quinoa-Salat mit Avocado", ["200 g Quinoa", "2 Avocados", "1 Dose Mais", "1 Dose schwarze Bohnen", "1 rote Paprika", "1 Limette"], "limette", ["Bowl", "Meal-Prep"]),
    ("Bulgursalat (Taboulé-Art)", ["200 g Bulgur", "3 Bund Petersilie", "1 Bund Minze", "4 Tomaten", "4 Frühlingszwiebeln", "2 Zitronen"], "zitrone", ["Orientalisch"]),
    ("Möhren-Apfel-Rohkost", ["500 g Möhren", "2 Äpfel", "2 EL Rosinen", "1 Zitrone"], "zitrone", ["Rohkost", "günstig"]),
    ("Feldsalat mit Speck und Croutons", ["200 g Feldsalat", "100 g Speckwürfel", "2 Scheiben Brot", "1 Schalotte"], "senf", ["Winter", "Schwein"]),
    ("Wassermelonensalat mit Feta", ["1/2 Wassermelone", "200 g Feta", "1 Bund Minze", "1 rote Zwiebel"], "limette", ["Sommer"]),
    ("Thunfischsalat mit Ei und Bohnen", ["2 Dosen Thunfisch", "4 Eier", "1 Dose weiße Bohnen", "1 rote Zwiebel", "1 Kopfsalat"], "senf", ["Fisch & Meeresfrüchte"]),
    ("Brokkolisalat mit Cranberrys", ["2 Brokkoli", "60 g getrocknete Cranberrys", "50 g Sonnenblumenkerne", "1 rote Zwiebel"], "joghurt", ["Party"]),
    ("Rote-Bete-Salat mit Apfel", ["500 g Rote Bete (vorgegart)", "2 Äpfel", "1 rote Zwiebel", "50 g Walnüsse"], "honig-senf", ["Winter"]),
    ("Spinatsalat mit Erdbeeren", ["200 g Babyspinat", "300 g Erdbeeren", "100 g Feta", "40 g Mandelblättchen"], "balsamico", ["Sommer"]),
    ("Asiatischer Gurkensalat", ["2 Gurken", "2 Frühlingszwiebeln", "1 EL Sesam", "1 rote Chilischote"], "asia", ["Asiatisch", "Beilage"]),
    ("Reissalat mit Erbsen und Mais", ["250 g Langkornreis", "200 g TK-Erbsen", "1 Dose Mais", "1 rote Paprika", "150 g Kochschinken"], "joghurt", ["Party", "Grillen"]),
    ("Bohnensalat", ["500 g grüne Bohnen", "1 Dose Kidneybohnen", "1 rote Zwiebel", "1 Bund Bohnenkraut"], "essig-öl", ["Grillen", "Hülsenfrüchte"]),
    ("Eiersalat", ["8 Eier", "4 Gewürzgurken", "1 Bund Schnittlauch"], "mayo", ["Brotzeit", "Klassiker"]),
    ("Kichererbsensalat mit Paprika", ["2 Dosen Kichererbsen", "2 Paprika", "1 Gurke", "1 rote Zwiebel", "1 Bund Petersilie"], "zitrone", ["Hülsenfrüchte", "Meal-Prep"]),
    ("Waldorfsalat", ["1/2 Knollensellerie", "2 Äpfel", "80 g Walnüsse", "150 g Weintrauben"], "joghurt", ["Klassiker"]),
    ("Glasnudelsalat mit Hähnchen", ["200 g Glasnudeln", "300 g Hähnchenbrust", "2 Möhren", "1 Gurke", "1 Bund Koriander"], "asia", ["Asiatisch", "Hähnchen"]),
    ("Panzanella", ["300 g altbackenes Weißbrot", "600 g Tomaten", "1 Gurke", "1 rote Zwiebel", "1 Bund Basilikum"], "balsamico", ["Italienisch", "Resteverwertung"]),
    ("Fenchel-Orangen-Salat", ["2 Fenchelknollen", "3 Orangen", "50 g schwarze Oliven"], "zitrone", ["Winter"]),
    ("Grüner Salat mit Joghurtdressing", ["1 Kopfsalat", "1/2 Gurke", "1 Bund Radieschen"], "joghurt", ["Beilage", "günstig"]),
    ("Schichtsalat", ["1 Eisbergsalat", "1 Dose Mais", "4 Eier", "200 g Kochschinken", "200 g TK-Erbsen", "150 g Gouda"], "mayo", ["Party", "Klassiker"]),
]
DRESSINGS = {
    "oregano": (["5 EL Olivenöl", "2 EL Rotweinessig", "1 TL Oregano"], "Öl, Essig und Oregano verrühren"),
    "essig-brühe": (["150 ml heiße Gemüsebrühe", "4 EL Weißweinessig", "4 EL Öl", "1 TL Senf", "1 Prise Zucker"], "Brühe, Essig, Senf, Zucker und Öl verrühren und warm über die Kartoffeln gießen, mindestens 30 Minuten ziehen lassen"),
    "pesto": (["3 EL Olivenöl", "2 EL heller Balsamico"], "Pesto mit Öl und Essig glatt rühren"),
    "senf": (["4 EL Olivenöl", "2 EL Weißweinessig", "1 TL Dijon-Senf", "1 TL Honig"], "Senf, Essig, Honig und Öl kräftig verquirlen"),
    "zitrone": (["5 EL Olivenöl", "1 Zitrone (Saft)", "1 TL Kreuzkümmel"], "Zitronensaft, Öl und Kreuzkümmel verrühren"),
    "caesar": (["3 EL Mayonnaise", "1 Knoblauchzehe", "1 EL Zitronensaft", "1 TL Worcestersauce"], "Mayonnaise, gepressten Knoblauch, Zitronensaft und Worcestersauce verrühren"),
    "essig-öl": (["4 EL Öl", "3 EL Apfelessig", "1 TL Zucker"], "Essig, Zucker, Salz und Öl verrühren und gut einmassieren"),
    "schmand": (["1 EL Weißweinessig", "1 Prise Zucker"], "Schmand mit Essig, Zucker und Dill verrühren"),
    "balsamico": (["4 EL Olivenöl", "2 EL Balsamico"], "Balsamico und Öl verrühren"),
    "honig-senf": (["4 EL Walnuss- oder Olivenöl", "2 EL Apfelessig", "1 EL Honig", "1 TL Senf"], "Honig, Senf, Essig und Öl verrühren"),
    "limette": (["4 EL Olivenöl", "2 Limetten (Saft)", "1 Prise Chili"], "Limettensaft, Öl und Chili verrühren"),
    "joghurt": (["200 g Naturjoghurt", "1 EL Zitronensaft", "1 TL Honig"], "Joghurt mit Zitronensaft und Honig glatt rühren"),
    "asia": (["3 EL Reisessig", "2 EL Sojasauce", "1 EL Sesamöl", "1 TL Zucker"], "Reisessig, Sojasauce, Sesamöl und Zucker verrühren"),
    "mayo": (["4 EL Mayonnaise", "4 EL Naturjoghurt", "1 TL Senf"], "Mayonnaise, Joghurt und Senf verrühren"),
}


def salads(book: Book):
    for name, ing, dressing, tags in SALADS:
        ding, dstep = DRESSINGS[dressing]
        steps = ["Alle Zutaten waschen bzw. vorbereiten; Nudeln, Reis, Getreide, Kartoffeln, Eier oder Fleisch falls nötig garen und abkühlen lassen.",
                 "Gemüse, Obst und Käse in mundgerechte Stücke schneiden und in eine große Schüssel geben.",
                 f"Für das Dressing {dstep}. Mit Salz und Pfeffer abschmecken.",
                 "Dressing unter den Salat heben, kurz durchziehen lassen und servieren."]
        book.add(name, "Salate", ing + ding + ["Salz", "Pfeffer"], steps,
                 description="Frischer Salat – als Beilage oder leichte Hauptmahlzeit.",
                 keywords=["Salat"] + tags, prep=20, cook=10 if any(k in " ".join(ing) for k in ["Nudel", "Fusilli", "Reis", "Kartoffel", "Eier", "Quinoa", "Couscous", "Bulgur", "Linsen", "Hähnchen", "Glasnudeln"]) else 0,
                 kids=any(t in tags for t in ["Party", "Klassiker"]))


BOWL_BASES = [("Reis", "300 g Reis"), ("Quinoa", "250 g Quinoa"), ("Süßkartoffel", "2 große Süßkartoffeln"), ("Couscous", "250 g Couscous")]
BOWL_TOPS = [
    ("Teriyaki-Lachs", ["4 Lachsfilets", "4 EL Teriyakisauce"], "Lachs mit Teriyakisauce bestreichen und 12 Minuten bei 200 °C im Ofen garen", ["Fisch & Meeresfrüchte"]),
    ("Falafel", ["1 Packung Falafel (ca. 16 Stück)", "200 g Hummus"], "Falafel nach Packungsanweisung knusprig backen", ["Orientalisch"]),
    ("Knusper-Tofu", ["400 g fester Tofu", "2 EL Sojasauce", "2 EL Speisestärke"], "Tofu würfeln, mit Sojasauce und Stärke mischen und in Öl rundum knusprig braten", ["Tofu"]),
    ("Hähnchen-Gyros", ["500 g Hähnchenbrust", "2 TL Gyrosgewürz", "150 g Tzatziki"], "Hähnchen in Streifen schneiden, würzen und scharf anbraten", ["Hähnchen", "Griechisch"]),
    ("Halloumi", ["2 Packungen Halloumi"], "Halloumi in Scheiben schneiden und ohne Fett goldbraun braten", []),
]


def bowls(book: Book):
    veg_sets = [["1 Avocado", "1 Gurke", "2 Möhren", "100 g Rotkohl"], ["1 Avocado", "200 g Edamame", "1 Mango", "2 Frühlingszwiebeln"],
                ["250 g Kirschtomaten", "1 Gurke", "1 rote Zwiebel", "100 g Babyspinat"], ["1 Dose Mais", "1 rote Paprika", "1 Avocado", "1 Handvoll Radieschen"]]
    for bi, (bname, bmain) in enumerate(BOWL_BASES):
        for ti, (tname, ting, tstep, ttags) in enumerate(BOWL_TOPS):
            veg = veg_sets[(bi + ti) % len(veg_sets)]
            name = f"{tname}-Bowl mit {bname}"
            prep_base = ("Süßkartoffeln würfeln, mit Öl mischen und 25 Minuten bei 200 °C rösten." if bname == "Süßkartoffel"
                         else f"{bname} nach Packungsanweisung garen.")
            steps = [prep_base, f"{tstep}.", "Gemüse waschen und in Scheiben, Streifen oder Würfel schneiden.",
                     "Für das Dressing Joghurt oder Tahin mit Zitronensaft, Salz und etwas Wasser verrühren.",
                     f"{bname} auf Schalen verteilen, Gemüse und {tname} darauf anrichten, Dressing darübergeben und mit Sesam bestreuen."]
            book.add(name, "Bowls", [bmain] + ting + veg + ["3 EL Tahin oder Naturjoghurt", "1 Zitrone", "1 EL Sesam", "Salz"],
                     steps, description="Bunte Schüssel – jeder stellt sich seine Bowl selbst zusammen.",
                     keywords=["Bowl", "Meal-Prep", "bunt"] + ttags, prep=20, cook=25 if bname == "Süßkartoffel" else 15,
                     kids=tname in ("Hähnchen-Gyros", "Falafel"))


def risotto(book: Book):
    items = [
        ("Pilzrisotto", ["400 g Champignons oder Steinpilze", "1 Zweig Thymian"], ["Herbst"]),
        ("Kürbisrisotto", ["500 g Hokkaido-Kürbis", "4 Salbeiblätter"], ["Herbst"]),
        ("Spargelrisotto", ["500 g grüner Spargel", "1 Bio-Zitrone"], ["Frühling", "Spargel"]),
        ("Erbsenrisotto mit Minze", ["300 g TK-Erbsen", "1 Bund Minze"], ["Frühling"]),
        ("Tomatenrisotto", ["400 g Kirschtomaten", "2 EL Tomatenmark", "1 Bund Basilikum"], ["Sommer"]),
        ("Rote-Bete-Risotto", ["300 g Rote Bete (vorgegart)", "100 g Ziegenfrischkäse"], ["Winter"]),
        ("Zitronenrisotto mit Garnelen", ["300 g Garnelen", "1 Bio-Zitrone"], ["Fisch & Meeresfrüchte"]),
        ("Risotto mit Spinat und Gorgonzola", ["200 g Babyspinat", "100 g Gorgonzola"], []),
        ("Ofenrisotto mit Paprika", ["2 rote Paprika", "1 Zucchini"], ["Ofen"]),
        ("Lauch-Risotto mit Speck", ["2 Stangen Lauch", "100 g Speckwürfel"], ["Schwein"]),
    ]
    for name, extra, tags in items:
        ing = ["300 g Risottoreis", "1 Zwiebel", "100 ml Weißwein (oder Brühe)", "1 l heiße Gemüsebrühe", "50 g Parmesan", "30 g Butter", "2 EL Olivenöl"] + extra + ["Salz", "Pfeffer"]
        steps = ["Zwiebel fein würfeln und in Olivenöl glasig dünsten. Die Hauptzutaten vorbereiten und in kleine Stücke schneiden.",
                 "Reis zugeben und unter Rühren glasig werden lassen, mit Weißwein ablöschen.",
                 "Nach und nach heiße Brühe angießen und unter häufigem Rühren etwa 18 Minuten garen.",
                 f"Die Zutaten ({', '.join(e.split(' ', 2)[-1] for e in extra)}) je nach Garzeit in den letzten 5–10 Minuten zugeben (Fleisch und Garnelen vorher separat anbraten).",
                 "Butter und Parmesan unterrühren, 2 Minuten ruhen lassen und abschmecken."]
        book.add(name, "Hauptgerichte", ing, steps, description="Cremiges Risotto – Rühren lohnt sich.",
                 keywords=["Risotto", "Italienisch"] + tags, prep=10, cook=30, kids=name in ("Erbsenrisotto mit Minze", "Tomatenrisotto"))


def pizzas(book: Book):
    tops = [
        ("Pizza Margherita", ["400 g passierte Tomaten", "2 Kugeln Mozzarella", "1 Bund Basilikum"], ["Klassiker"], True),
        ("Pizza Salami", ["400 g passierte Tomaten", "150 g Salami", "200 g geriebener Mozzarella"], ["Schwein"], True),
        ("Pizza Schinken-Champignon", ["400 g passierte Tomaten", "150 g Kochschinken", "200 g Champignons", "200 g geriebener Mozzarella"], ["Schwein"], True),
        ("Pizza Gemüse", ["400 g passierte Tomaten", "1 Zucchini", "1 Paprika", "1 rote Zwiebel", "200 g geriebener Mozzarella"], [], True),
        ("Pizza Hawaii", ["400 g passierte Tomaten", "150 g Kochschinken", "1 kleine Dose Ananas", "200 g geriebener Mozzarella"], ["Schwein"], True),
        ("Pizza Tonno", ["400 g passierte Tomaten", "2 Dosen Thunfisch", "1 rote Zwiebel", "200 g geriebener Mozzarella"], ["Fisch & Meeresfrüchte"], False),
        ("Pizza Bianca mit Kartoffeln und Rosmarin", ["200 g Crème fraîche", "400 g festkochende Kartoffeln", "2 Zweige Rosmarin", "100 g Parmesan"], [], False),
        ("Pizza mit Spinat und Feta", ["400 g passierte Tomaten", "200 g Blattspinat", "200 g Feta", "1 Knoblauchzehe"], [], False),
        ("Flammkuchen Elsässer Art", ["200 g Schmand", "150 g Speckwürfel", "2 Zwiebeln"], ["Klassiker", "Schwein"], True),
        ("Flammkuchen mit Birne und Ziegenkäse", ["200 g Schmand", "2 Birnen", "150 g Ziegenkäse", "2 EL Honig", "1 Handvoll Walnüsse"], ["Herbst"], False),
        ("Flammkuchen mit Lachs und Lauch", ["200 g Schmand", "150 g Räucherlachs", "1 Stange Lauch", "1 Bund Dill"], ["Fisch & Meeresfrüchte"], False),
        ("Flammkuchen mit Kürbis und Feta", ["200 g Schmand", "300 g Hokkaido-Kürbis", "150 g Feta", "1 rote Zwiebel"], ["Herbst"], False),
        ("Pizza Diavolo", ["400 g passierte Tomaten", "150 g scharfe Salami", "2 Peperoni", "200 g geriebener Mozzarella"], ["scharf", "Schwein"], False),
        ("Pizza Quattro Formaggi", ["400 g passierte Tomaten", "100 g Mozzarella", "100 g Gorgonzola", "80 g Parmesan", "100 g Fontina oder Gouda"], [], False),
    ]
    for name, ing, tags, kids in tops:
        flamm = name.startswith("Flammkuchen")
        dough = (["250 g Mehl", "125 ml Wasser", "2 EL Öl", "1 Prise Salz"] if flamm
                 else ["500 g Mehl (Type 00 oder 405)", "1/2 Würfel Hefe", "320 ml lauwarmes Wasser", "2 EL Olivenöl", "1 TL Salz"])
        steps = ([f"Mehl, Wasser, Öl und Salz zu einem glatten Teig kneten und 15 Minuten ruhen lassen.",
                  "Backofen mit Blech auf höchster Stufe (mind. 250 °C) vorheizen.",
                  "Teig sehr dünn ausrollen und auf Backpapier legen, mit Schmand bestreichen.",
                  "Belag vorbereiten, in dünne Scheiben bzw. Stücke schneiden und gleichmäßig verteilen.",
                  "Auf dem heißen Blech 10–12 Minuten knusprig backen."] if flamm else
                 ["Hefe im Wasser auflösen, mit Mehl, Öl und Salz 10 Minuten kneten und abgedeckt 1 Stunde gehen lassen.",
                  "Backofen auf höchster Stufe (mind. 250 °C) vorheizen.",
                  "Teig halbieren, dünn ausrollen und auf zwei Bleche legen. Tomaten mit Salz und Oregano würzen und daraufstreichen.",
                  "Belag vorbereiten und verteilen, Käse zum Schluss.",
                  "Pizzen nacheinander 10–12 Minuten backen, bis der Rand braun ist."])
        book.add(name, "Pizza & Flammkuchen", dough + ing + ["Salz", "Pfeffer"] + ([] if flamm else ["1 TL Oregano"]), steps,
                 description="Selbst gemacht schmeckt es am besten – die Kinder belegen mit.",
                 keywords=["Pizza" if not flamm else "Flammkuchen", "Ofen", "Wochenende"] + tags,
                 prep=20 if flamm else 80, cook=12, kids=kids)


def breakfast(book: Book):
    porridge = [
        ("Apfel-Zimt-Porridge", ["1 Apfel", "1 TL Zimt", "1 EL Rosinen"]),
        ("Beeren-Porridge", ["200 g gemischte Beeren", "1 EL Honig"]),
        ("Bananen-Erdnuss-Porridge", ["1 Banane", "2 EL Erdnussbutter"]),
        ("Schoko-Porridge", ["1 EL Kakao", "1 Banane", "1 EL Ahornsirup"]),
        ("Karotten-Kuchen-Porridge", ["1 Möhre", "1 TL Zimt", "2 EL Walnüsse", "1 EL Rosinen"]),
        ("Birnen-Ingwer-Porridge", ["1 Birne", "1 Msp. gemahlener Ingwer", "1 EL Honig"]),
        ("Kokos-Mango-Porridge", ["1/2 Mango", "2 EL Kokosraspeln"]),
        ("Pflaumen-Porridge", ["4 Pflaumen", "1 Prise Zimt"]),
    ]
    for name, extra in porridge:
        book.add(name, "Frühstück", ["100 g zarte Haferflocken", "400 ml Milch oder Haferdrink", "1 Prise Salz"] + extra,
                 ["Haferflocken mit Milch und Salz in einem Topf aufkochen.", "Unter Rühren 3–5 Minuten köcheln lassen, bis ein cremiger Brei entsteht.",
                  "Obst klein schneiden; einen Teil mitkochen, den Rest als Topping verwenden.", "In Schalen füllen und mit den übrigen Zutaten garnieren."],
                 description="Warmes Frühstück, das lange satt macht.", keywords=["Porridge", "Haferflocken"], yield_=2, prep=5, cook=8, kids=True)
    oats = [
        ("Overnight Oats mit Himbeeren", ["150 g Himbeeren", "1 EL Chiasamen"]),
        ("Overnight Oats Apfelstrudel", ["1 Apfel", "1 TL Zimt", "1 EL Mandelblättchen"]),
        ("Overnight Oats Schoko-Banane", ["1 Banane", "1 EL Kakao"]),
        ("Overnight Oats Mango-Kokos", ["1/2 Mango", "2 EL Kokosjoghurt"]),
        ("Overnight Oats Erdnuss-Heidelbeere", ["1 EL Erdnussbutter", "100 g Heidelbeeren"]),
        ("Overnight Oats Lebkuchen", ["1 TL Lebkuchengewürz", "1 EL Ahornsirup", "1 Orange"]),
    ]
    for name, extra in oats:
        book.add(name, "Frühstück", ["80 g kernige Haferflocken", "150 g Naturjoghurt", "150 ml Milch"] + extra,
                 ["Haferflocken mit Joghurt und Milch in zwei Gläsern verrühren.", "Die übrigen Zutaten teils unterrühren, teils als Schicht obenauf geben.",
                  "Über Nacht abgedeckt im Kühlschrank quellen lassen und morgens direkt genießen."],
                 description="Am Abend vorbereitet, morgens fertig.", keywords=["Haferflocken", "Meal-Prep", "ohne Kochen"], yield_=2, prep=5, cook=0, kids=True)
    smoothies = [
        ("Grüner Smoothie mit Spinat und Banane", ["1 Handvoll Babyspinat", "1 Banane", "1 Apfel", "200 ml Wasser"]),
        ("Beeren-Smoothie", ["250 g TK-Beeren", "1 Banane", "200 g Naturjoghurt", "100 ml Milch"]),
        ("Mango-Lassi", ["1 Mango", "300 g Naturjoghurt", "100 ml Milch", "1 Prise Kardamom"]),
        ("Erdbeer-Bananen-Smoothie", ["250 g Erdbeeren", "1 Banane", "250 ml Milch"]),
        ("Tropischer Smoothie", ["1/2 Ananas", "1 Mango", "1 Orange (Saft)", "100 ml Kokoswasser"]),
        ("Schoko-Bananen-Shake", ["2 Bananen", "1 EL Kakao", "400 ml Milch", "1 TL Honig"]),
        ("Pfirsich-Melba-Smoothie", ["2 Pfirsiche", "100 g Himbeeren", "200 g Joghurt"]),
        ("Karotten-Orangen-Smoothie", ["2 Möhren", "2 Orangen", "1 Stück Ingwer", "1 Apfel"]),
        ("Blaubeer-Hafer-Smoothie", ["150 g Heidelbeeren", "3 EL Haferflocken", "300 ml Haferdrink", "1 Banane"]),
        ("Kiwi-Gurken-Smoothie", ["3 Kiwis", "1/2 Gurke", "1 Apfel", "1 Limette (Saft)"]),
    ]
    for name, ing in smoothies:
        book.add(name, "Getränke", ing,
                 ["Obst und Gemüse waschen, schälen und grob schneiden.", "Alles im Mixer etwa 1 Minute fein pürieren.",
                  "Bei Bedarf mit etwas Wasser oder Milch verdünnen und sofort servieren."],
                 description="In fünf Minuten fertig – Vitamine zum Trinken.", keywords=["Smoothie", "ohne Kochen", "Sommer"], yield_=2, prep=5, cook=0, kids=True)
    eggs = [
        ("Rührei mit Schnittlauch", ["1 Bund Schnittlauch", "1 EL Butter"]),
        ("Rührei mit Tomate und Feta", ["2 Tomaten", "100 g Feta"]),
        ("Omelett mit Käse und Schinken", ["50 g Kochschinken", "50 g geriebener Gouda"]),
        ("Gemüse-Omelett", ["1 Paprika", "2 Frühlingszwiebeln", "50 g Babyspinat"]),
        ("Shakshuka", ["800 g stückige Tomaten", "1 rote Paprika", "1 Zwiebel", "1 TL Kreuzkümmel", "1 TL Paprikapulver"]),
        ("Pilz-Omelett mit Kräutern", ["200 g Champignons", "1 Bund Petersilie"]),
        ("Spanische Tortilla", ["500 g festkochende Kartoffeln", "1 Zwiebel", "6 EL Olivenöl"]),
        ("Frittata mit Zucchini", ["2 Zucchini", "50 g Parmesan", "1 Bund Basilikum"]),
    ]
    for name, extra in eggs:
        n_eggs = "8 Eier" if name in ("Spanische Tortilla", "Frittata mit Zucchini") else "6 Eier"
        if name == "Shakshuka":
            steps = ["Zwiebel und Paprika würfeln und in Öl weich dünsten, Gewürze kurz mitrösten.", "Tomaten zugeben und 10 Minuten einköcheln lassen, salzen.",
                     "Mit einem Löffel Mulden formen, Eier hineinschlagen und zugedeckt 6–8 Minuten stocken lassen.", "Mit Petersilie und Fladenbrot servieren."]
        else:
            steps = ["Eier mit 4 EL Milch, Salz und Pfeffer verquirlen.", "Die übrigen Zutaten klein schneiden; Gemüse oder Kartoffeln in der Pfanne vorgaren.",
                     "Eiermasse in die Pfanne gießen und bei mittlerer Hitze stocken lassen (für Rührei dabei mit dem Pfannenwender zusammenschieben).",
                     "Mit den restlichen Zutaten bestreuen und warm servieren."]
        book.add(name, "Frühstück", [n_eggs, "4 EL Milch", "1 EL Öl oder Butter", "Salz", "Pfeffer"] + extra, steps,
                 description="Eiergericht für ein gemütliches Frühstück oder ein schnelles Abendessen.",
                 keywords=["Eier", "Brunch"], prep=10, cook=25 if name == "Spanische Tortilla" else 10, kids=name.startswith(("Rührei", "Omelett")))
    pancakes = [
        ("Pfannkuchen mit Apfelmus", ["Apfelmus zum Servieren"], ["Klassiker"]),
        ("Bananen-Pancakes", ["2 reife Bananen"], ["amerikanisch"]),
        ("Blaubeer-Pancakes", ["150 g Heidelbeeren", "1 TL Backpulver"], ["amerikanisch"]),
        ("Buttermilch-Pancakes mit Ahornsirup", ["1 TL Backpulver", "Ahornsirup zum Servieren"], ["amerikanisch"]),
        ("Kaiserschmarrn", ["2 EL Rosinen", "2 EL Puderzucker", "Apfelmus zum Servieren"], ["Österreichisch", "Klassiker"]),
        ("Herzhafte Pfannkuchen mit Käse und Schinken", ["100 g Kochschinken", "100 g geriebener Gouda"], []),
        ("Dinkel-Pfannkuchen mit Beeren", ["200 g gemischte Beeren"], []),
        ("Zimt-Zucker-Crêpes", ["2 EL Zucker", "1 TL Zimt"], ["Französisch"]),
    ]
    for name, extra, tags in pancakes:
        flour = "250 g Dinkelmehl" if "Dinkel" in name else "250 g Mehl"
        milk = "400 ml Buttermilch" if "Buttermilch" in name else "500 ml Milch"
        book.add(name, "Frühstück", [flour, milk, "3 Eier", "1 Prise Salz", "1 EL Zucker", "Butter zum Braten"] + extra,
                 ["Mehl, Milch, Eier, Salz und Zucker (ggf. Backpulver) zu einem glatten Teig verrühren und 10 Minuten quellen lassen.",
                  "Die übrigen Zutaten je nach Rezept unter den Teig heben oder bereitstellen (Bananen zerdrücken).",
                  "Etwas Butter in einer Pfanne erhitzen und portionsweise Teig hineingeben; von beiden Seiten goldbraun backen.",
                  "Warm mit den Toppings servieren."],
                 description="Fluffig aus der Pfanne – Wochenendfrühstück oder süßes Mittagessen.",
                 keywords=["Pfannkuchen", "süß", "Wochenende"] + tags, prep=10, cook=20, kids=True)
    granola = [("Knuspermüsli mit Nüssen", ["100 g gemischte Nüsse", "3 EL Honig"]), ("Schoko-Granola", ["2 EL Kakao", "50 g Zartbitterschokolade", "3 EL Ahornsirup"]),
               ("Zimt-Apfel-Granola", ["50 g getrocknete Apfelringe", "1 TL Zimt", "3 EL Ahornsirup"]), ("Kokos-Granola", ["50 g Kokoschips", "3 EL Kokosöl", "3 EL Agavendicksaft"])]
    for name, extra in granola:
        book.add(name, "Frühstück", ["300 g kernige Haferflocken", "50 g Sonnenblumenkerne", "3 EL Öl", "1 Prise Salz"] + extra,
                 ["Backofen auf 160 °C Umluft vorheizen.", "Alle Zutaten (außer Schokolade und Trockenobst) gut vermischen und dünn auf einem Blech verteilen.",
                  "20–25 Minuten rösten, dabei zweimal wenden.", "Abkühlen lassen, Schokolade bzw. Trockenobst untermischen und luftdicht aufbewahren."],
                 description="Selbst geröstetes Müsli – hält sich wochenlang.", keywords=["Müsli", "Vorrat", "Meal-Prep"], yield_=10, prep=10, cook=25, kids=True)


def muffins(book: Book):
    items = [
        ("Schoko-Muffins", ["3 EL Kakao", "100 g Schokotropfen"]), ("Blaubeer-Muffins", ["200 g Heidelbeeren"]),
        ("Bananen-Muffins", ["2 reife Bananen", "1 TL Zimt"]), ("Apfel-Zimt-Muffins", ["2 Äpfel", "2 TL Zimt"]),
        ("Zitronen-Muffins", ["2 Bio-Zitronen", "100 g Puderzucker für den Guss"]), ("Himbeer-Joghurt-Muffins", ["150 g Himbeeren", "100 g Joghurt"]),
        ("Karotten-Muffins", ["2 Möhren", "50 g gehackte Walnüsse", "1 TL Zimt"]), ("Marmorkuchen-Muffins", ["2 EL Kakao"]),
        ("Stracciatella-Muffins", ["100 g Zartbitterschokolade (gehackt)"]), ("Kirsch-Schoko-Muffins", ["1 Glas Kirschen (abgetropft)", "2 EL Kakao"]),
        ("Kürbis-Muffins", ["200 g Kürbispüree", "1 TL Lebkuchengewürz"]), ("Herzhafte Käse-Schinken-Muffins", ["150 g Kochschinken", "100 g Gouda", "1 Bund Schnittlauch"]),
        ("Pizza-Muffins", ["100 g Salami", "100 g Mozzarella", "2 EL Tomatenmark", "1 TL Oregano"]), ("Gemüse-Muffins mit Feta", ["1 Zucchini", "1 Paprika", "150 g Feta"]),
    ]
    for name, extra in items:
        savory = name.startswith(("Herzhafte", "Pizza", "Gemüse"))
        base = (["250 g Mehl", "2 TL Backpulver", "2 Eier", "200 ml Milch", "80 ml Öl", "1/2 TL Salz"] if savory
                else ["250 g Mehl", "2 TL Backpulver", "120 g Zucker", "2 Eier", "200 ml Milch", "100 ml Öl", "1 Prise Salz"])
        book.add(name, "Muffins", base + extra,
                 ["Backofen auf 180 °C Ober-/Unterhitze vorheizen und ein 12er-Muffinblech mit Förmchen auslegen.",
                  "Trockene Zutaten (Mehl, Backpulver, ggf. Zucker, Salz, Kakao) in einer Schüssel mischen.",
                  "Eier, Milch und Öl verquirlen, kurz unter die trockenen Zutaten rühren – nur so lange, bis alles feucht ist.",
                  "Die übrigen Zutaten klein schneiden und unterheben.", "Teig auf die Förmchen verteilen und 20–25 Minuten backen (Stäbchenprobe)."],
                 description="Zwölf Muffins für Brotdose, Kindergeburtstag oder Kaffeetafel.",
                 keywords=["Muffins", "Brotdose", "Kindergeburtstag"] + (["herzhaft"] if savory else ["süß"]), yield_=12, prep=15, cook=25, tools=["Muffinblech"], kids=True)


def bakes(book: Book):
    trays = [("Apfel", "1,5 kg Äpfel"), ("Pflaumen", "1,5 kg Zwetschgen"), ("Rhabarber", "1 kg Rhabarber"), ("Kirsch", "2 Gläser Schattenmorellen"),
             ("Aprikosen", "1 kg Aprikosen"), ("Stachelbeer", "800 g Stachelbeeren"), ("Mirabellen", "1 kg Mirabellen"), ("Birnen", "1,2 kg Birnen")]
    for fruit, amount in trays:
        name = f"{fruit}kuchen vom Blech mit Streuseln"
        book.add(name, "Kuchen & Torten", ["Teig: 400 g Mehl", "200 g weiche Butter", "150 g Zucker", "3 Eier", "1 Päckchen Backpulver", "100 ml Milch",
                                            amount, "Streusel: 200 g Mehl", "130 g Zucker", "130 g kalte Butter", "1 TL Zimt"],
                 ["Backofen auf 180 °C Ober-/Unterhitze vorheizen, Blech mit Backpapier auslegen.",
                  "Butter und Zucker schaumig schlagen, Eier einzeln unterrühren, Mehl mit Backpulver und Milch unterrühren.",
                  "Teig auf das Blech streichen.", "Obst waschen, entsteinen bzw. schälen, in Stücke schneiden und dicht auf dem Teig verteilen.",
                  "Für die Streusel alle Zutaten mit den Fingern zu Krümeln verreiben und über das Obst streuen.", "40–45 Minuten backen und abkühlen lassen."],
                 description=f"Saftiger {fruit}kuchen für die große Kaffeetafel.", keywords=["Blechkuchen", "Kaffeetafel", "Obst"], yield_=20, prep=30, cook=45, tools=["Backblech"], kids=True)
    loaves = [("Zitronenkuchen", ["2 Bio-Zitronen", "150 g Puderzucker"]), ("Marmorkuchen", ["3 EL Kakao", "2 EL Milch"]),
              ("Schokoladenkuchen", ["100 g Zartbitterschokolade", "3 EL Kakao"]), ("Nusskuchen", ["200 g gemahlene Haselnüsse", "1 TL Zimt"]),
              ("Rotweinkuchen", ["125 ml Rotwein", "2 EL Kakao", "1 TL Zimt", "100 g Schokoraspel"]), ("Eierlikörkuchen", ["250 ml Eierlikör"]),
              ("Bananenbrot", ["3 sehr reife Bananen", "1 TL Zimt", "50 g Walnüsse"]), ("Mohnkuchen", ["150 g Mohnback", "1 Bio-Zitrone"]),
              ("Joghurt-Gugelhupf", ["150 g Naturjoghurt", "1 Bio-Orange"]), ("Kokoskuchen", ["100 g Kokosraspeln", "200 ml Kokosmilch"])]
    for name, extra in loaves:
        book.add(name, "Kuchen & Torten", ["250 g weiche Butter", "200 g Zucker", "4 Eier", "300 g Mehl", "1 Päckchen Backpulver", "1 Prise Salz"] + extra,
                 ["Backofen auf 175 °C Ober-/Unterhitze vorheizen, Kasten- oder Gugelhupfform fetten und mehlen.",
                  "Butter und Zucker cremig schlagen, Eier nacheinander unterrühren.",
                  "Mehl mit Backpulver und Salz mischen und abwechselnd mit den flüssigen Zutaten unterrühren.",
                  "Die übrigen Zutaten unterheben (für Marmorkuchen ein Drittel des Teigs mit Kakao färben und spiralförmig durchziehen).",
                  "Teig einfüllen und 50–60 Minuten backen (Stäbchenprobe). In der Form etwas abkühlen lassen, stürzen und nach Belieben glasieren."],
                 description="Rührkuchen, der auch am nächsten Tag noch saftig ist.", keywords=["Rührkuchen", "Kaffeetafel"], yield_=16, prep=20, cook=60,
                 tools=["Kastenform oder Gugelhupfform"], kids=name not in ("Rotweinkuchen", "Eierlikörkuchen"))
    cookies = [("Butterplätzchen", ["1 Eigelb zum Bestreichen", "bunte Streusel"], ["Weihnachten"]), ("Schoko-Cookies", ["150 g Schokotropfen", "1 TL Natron"], ["amerikanisch"]),
               ("Haferkekse", ["150 g Haferflocken", "50 g Rosinen"], []), ("Vanillekipferl", ["100 g gemahlene Mandeln", "2 Päckchen Vanillezucker", "Puderzucker"], ["Weihnachten", "Klassiker"]),
               ("Zimtsterne", ["250 g gemahlene Mandeln", "2 TL Zimt", "2 Eiweiß"], ["Weihnachten"]), ("Erdnussbutter-Kekse", ["150 g Erdnussbutter"], []),
               ("Spitzbuben", ["150 g Johannisbeergelee", "Puderzucker"], ["Weihnachten"]), ("Kokosmakronen", ["200 g Kokosraspeln", "3 Eiweiß"], ["Weihnachten"]),
               ("Nussecken", ["200 g gehackte Haselnüsse", "100 g Zartbitterkuvertüre", "3 EL Aprikosenkonfitüre"], ["Klassiker"]),
               ("Lebkuchenmänner", ["2 TL Lebkuchengewürz", "100 g Honig", "Zuckerschrift"], ["Weihnachten"])]
    for name, extra, tags in cookies:
        book.add(name, "Kekse & Plätzchen", ["250 g Mehl", "125 g Zucker", "150 g kalte Butter", "1 Ei", "1 Prise Salz"] + extra,
                 ["Mehl, Zucker, Salz, Butter in Stücken und Ei schnell zu einem Teig verkneten; die übrigen Teigzutaten einarbeiten.",
                  "Teig in Folie gewickelt 30 Minuten kalt stellen.", "Backofen auf 180 °C Ober-/Unterhitze vorheizen.",
                  "Teig ausrollen und ausstechen bzw. zu Kugeln, Kipferln oder Häufchen formen und auf Backpapier setzen.",
                  "10–12 Minuten hell backen und nach Rezept verzieren oder füllen."],
                 description="Plätzchen zum gemeinsamen Backen – die Kinder helfen gern beim Ausstechen.",
                 keywords=["Kekse", "Plätzchen", "zusammen backen"] + tags, yield_=40, prep=45, cook=12, tools=["Backblech", "Ausstecher"], kids=True)


def spreads(book: Book):
    items = [
        ("Hummus", ["1 Dose Kichererbsen", "3 EL Tahin", "1 Zitrone", "1 Knoblauchzehe", "3 EL Olivenöl", "1 TL Kreuzkümmel"]),
        ("Kräuterquark", ["500 g Magerquark", "100 ml Milch", "2 Bund gemischte Kräuter", "1 Knoblauchzehe"]),
        ("Guacamole", ["3 reife Avocados", "1 Limette", "1 Tomate", "1 kleine rote Zwiebel", "1/2 Bund Koriander"]),
        ("Tzatziki", ["500 g griechischer Joghurt", "1 Gurke", "2 Knoblauchzehen", "1 EL Olivenöl", "1 EL Dill"]),
        ("Paprika-Frischkäse-Dip", ["200 g Frischkäse", "1 geröstete rote Paprika (Glas)", "1 TL geräuchertes Paprikapulver"]),
        ("Rote-Bete-Hummus", ["1 Dose Kichererbsen", "200 g Rote Bete (vorgegart)", "2 EL Tahin", "1 Zitrone"]),
        ("Obatzda", ["200 g reifer Camembert", "50 g weiche Butter", "1 kleine Zwiebel", "1 TL Paprikapulver edelsüß", "1 Prise Kümmel"]),
        ("Linsen-Aufstrich", ["150 g rote Linsen", "1 EL Tomatenmark", "1 TL Currypulver", "2 EL Olivenöl"]),
        ("Kürbiskern-Pesto", ["80 g Kürbiskerne", "1 Bund Petersilie", "50 g Parmesan", "100 ml Rapsöl"]),
        ("Bärlauch-Pesto", ["100 g Bärlauch", "50 g Pinienkerne", "50 g Parmesan", "120 ml Olivenöl"]),
        ("Baba Ganoush", ["2 Auberginen", "2 EL Tahin", "1 Zitrone", "1 Knoblauchzehe"]),
        ("Schoko-Nuss-Aufstrich", ["200 g Haselnüsse", "2 EL Kakao", "3 EL Ahornsirup", "100 ml Milch", "1 Prise Salz"]),
        ("Thunfisch-Creme", ["1 Dose Thunfisch", "150 g Frischkäse", "1 EL Kapern", "1 Zitrone"]),
        ("Ei-Aufstrich mit Kresse", ["4 Eier", "2 EL Mayonnaise", "1 Schale Kresse", "1 TL Senf"]),
    ]
    for name, ing in items:
        book.add(name, "Dips & Aufstriche", ing + ["Salz", "Pfeffer"],
                 ["Zutaten vorbereiten: Gemüse rösten bzw. garen (Auberginen im Ofen bei 220 °C 40 Minuten, Linsen 12 Minuten kochen, Eier hart kochen), Nüsse rösten, Kräuter hacken.",
                  "Alles im Mixer oder mit der Gabel zu einer cremigen bzw. stückigen Masse verarbeiten.", "Mit Salz, Pfeffer und ggf. Zitronensaft abschmecken.",
                  "In ein Glas füllen; hält sich gekühlt 3–4 Tage."],
                 description="Zum Brot, zum Gemüse-Dippen oder für die Brotdose.", keywords=["Dip", "Aufstrich", "Brotzeit", "Party"], yield_=6, prep=15,
                 cook=40 if "Ganoush" in name else (12 if name.startswith(("Linsen", "Ei-")) else 0), kids=name in ("Kräuterquark", "Schoko-Nuss-Aufstrich", "Hummus"))


def casseroles(book: Book):
    items = [
        ("Nudelauflauf mit Schinken und Brokkoli", ["400 g Penne", "200 g Kochschinken", "1 Brokkoli"], "sahne", ["Schwein"], True),
        ("Kartoffelgratin", ["1,2 kg festkochende Kartoffeln", "1 Knoblauchzehe", "1 Prise Muskat"], "sahne", ["Klassiker", "Beilage"], True),
        ("Gemüseauflauf mit Käsekruste", ["2 Zucchini", "2 Paprika", "1 Aubergine", "250 g Kirschtomaten"], "tomate", [], False),
        ("Hackfleisch-Kartoffel-Auflauf", ["1 kg Kartoffeln", "500 g Rinderhackfleisch", "1 Zwiebel"], "tomate", ["Rind"], True),
        ("Blumenkohl-Brokkoli-Gratin", ["1 Blumenkohl", "1 Brokkoli"], "béchamel", [], True),
        ("Lasagne Bolognese", ["12 Lasagneplatten", "500 g Rinderhackfleisch", "1 Zwiebel", "800 g stückige Tomaten"], "béchamel", ["Italienisch", "Klassiker", "Rind"], True),
        ("Gemüselasagne", ["12 Lasagneplatten", "2 Zucchini", "2 Möhren", "300 g Spinat", "800 g stückige Tomaten"], "béchamel", ["Italienisch"], True),
        ("Spinat-Ricotta-Cannelloni", ["250 g Cannelloni", "450 g Blattspinat (TK)", "250 g Ricotta"], "tomate", ["Italienisch"], False),
        ("Ofenkartoffeln mit Kräuterquark", ["8 große Kartoffeln", "500 g Kräuterquark", "1 Bund Schnittlauch"], "keine", ["günstig"], True),
        ("Lachs-Spinat-Lasagne", ["12 Lasagneplatten", "400 g Lachsfilet", "450 g Blattspinat (TK)"], "béchamel", ["Fisch & Meeresfrüchte"], False),
        ("Kartoffel-Lauch-Auflauf", ["1 kg Kartoffeln", "2 Stangen Lauch", "150 g Speckwürfel"], "sahne", ["Schwein"], True),
        ("Süßkartoffel-Auflauf mit Feta", ["1 kg Süßkartoffeln", "200 g Feta", "1 rote Zwiebel"], "sahne", [], False),
        ("Moussaka", ["2 Auberginen", "500 g Kartoffeln", "500 g Lammhackfleisch", "400 g stückige Tomaten", "1 TL Zimt"], "béchamel", ["Griechisch", "Lamm"], False),
        ("Zucchini-Hack-Auflauf", ["3 Zucchini", "400 g Rinderhackfleisch", "1 Zwiebel"], "tomate", ["Low Carb", "Rind"], False),
        ("Hähnchen-Reis-Auflauf", ["250 g Reis", "500 g Hähnchenbrust", "1 Paprika", "1 Dose Mais"], "sahne", ["Hähnchen"], True),
        ("Tortellini-Auflauf", ["500 g Tortellini", "200 g Kochschinken", "200 g Erbsen"], "tomate", ["Schwein"], True),
        ("Ofen-Gnocchi mit Kürbis", ["800 g Gnocchi", "600 g Hokkaido-Kürbis", "200 g Feta", "8 Salbeiblätter"], "keine", ["Herbst"], False),
        ("Chicorée-Schinken-Gratin", ["6 Chicorée", "6 Scheiben Kochschinken"], "béchamel", ["Schwein", "Winter"], False),
    ]
    sauces = {
        "sahne": (["300 ml Sahne", "200 ml Milch", "2 Eier", "200 g geriebener Gouda"], "Sahne, Milch und Eier verquirlen, kräftig würzen und über die Zutaten gießen"),
        "tomate": (["400 g passierte Tomaten", "1 TL Oregano", "200 g geriebener Mozzarella"], "Passierte Tomaten mit Oregano, Salz und Pfeffer würzen und darüber verteilen"),
        "béchamel": (["50 g Butter", "50 g Mehl", "700 ml Milch", "1 Prise Muskat", "150 g geriebener Gouda"], "Für die Béchamel Butter schmelzen, Mehl anschwitzen, Milch einrühren, 5 Minuten köcheln und mit Muskat würzen; abwechselnd mit den Zutaten in die Form schichten"),
        "keine": (["3 EL Olivenöl"], "Mit Öl beträufeln und gut würzen"),
    }
    for name, ing, sauce, tags, kids in items:
        sing, sstep = sauces[sauce]
        steps = ["Backofen auf 200 °C Ober-/Unterhitze vorheizen, eine Auflaufform fetten.",
                 "Zutaten vorbereiten: Nudeln oder Reis knapp garen, Kartoffeln schälen und in dünne Scheiben schneiden, Gemüse putzen und zerkleinern, Fleisch bzw. Hack würzen und anbraten.",
                 "Alles in die Form geben bzw. schichten.", f"{sstep}.",
                 "Mit Käse bestreuen (falls vorhanden) und 30–45 Minuten goldbraun backen."]
        book.add(name, "Aufläufe & Gratins", ing + sing + ["Salz", "Pfeffer"], steps,
                 description="Aus dem Ofen auf den Tisch – ideal für große Runden.", keywords=["Auflauf", "Ofen"] + tags, prep=25, cook=40, tools=["Auflaufform"], kids=kids)


def stews(book: Book):
    items = [
        ("Chili con Carne", ["500 g Rinderhackfleisch", "2 Dosen Kidneybohnen", "1 Dose Mais", "800 g stückige Tomaten", "2 Paprika", "1 TL Kreuzkümmel", "1 TL Chiliflocken"], ["Mexikanisch", "Rind"], True),
        ("Chili sin Carne", ["2 Dosen Kidneybohnen", "1 Dose schwarze Bohnen", "1 Dose Mais", "800 g stückige Tomaten", "1 Süßkartoffel", "1 TL Kreuzkümmel", "1 TL Kakao"], ["Mexikanisch", "Hülsenfrüchte"], True),
        ("Linseneintopf mit Würstchen", ["300 g Tellerlinsen", "3 Kartoffeln", "2 Möhren", "1/4 Sellerie", "4 Wiener Würstchen", "2 EL Essig"], ["Klassiker", "Schwein", "Hülsenfrüchte"], True),
        ("Gulaschsuppe", ["600 g Rindergulasch", "3 Zwiebeln", "2 Paprika", "3 Kartoffeln", "2 EL Paprikapulver edelsüß", "2 EL Tomatenmark"], ["Klassiker", "Rind", "Party"], False),
        ("Kartoffelsuppe mit Würstchen", ["1 kg Kartoffeln", "2 Möhren", "1 Stange Lauch", "4 Wiener Würstchen", "1 TL Majoran"], ["Klassiker", "Schwein", "günstig"], True),
        ("Erbseneintopf", ["400 g getrocknete Schälerbsen", "3 Kartoffeln", "2 Möhren", "200 g Kassler", "1 TL Majoran"], ["Klassiker", "Schwein", "Hülsenfrüchte"], False),
        ("Minestrone", ["2 Möhren", "2 Stangen Staudensellerie", "1 Zucchini", "1 Dose weiße Bohnen", "400 g stückige Tomaten", "100 g kleine Nudeln", "50 g Parmesan"], ["Italienisch"], True),
        ("Hühnersuppe mit Nudeln", ["1 Suppenhuhn oder 4 Hähnchenschenkel", "3 Möhren", "1/4 Sellerie", "1 Stange Lauch", "150 g Suppennudeln", "1 Bund Petersilie"], ["Klassiker", "Hähnchen", "Erkältung"], True),
        ("Weißkohleintopf mit Hack", ["1/2 Weißkohl", "400 g Hackfleisch", "4 Kartoffeln", "1 TL Kümmel"], ["Klassiker", "Winter"], False),
        ("Wirsingeintopf", ["1 Wirsing", "4 Kartoffeln", "2 Möhren", "200 g Mettenden"], ["Winter", "Schwein"], False),
        ("Afrikanischer Erdnusseintopf", ["2 Süßkartoffeln", "1 Dose Kichererbsen", "400 g stückige Tomaten", "4 EL Erdnussbutter", "100 g Spinat", "1 Stück Ingwer"], ["Hülsenfrüchte"], False),
        ("Bohneneintopf mit Speck", ["500 g grüne Bohnen", "4 Kartoffeln", "150 g Speck", "1 Bund Bohnenkraut"], ["Klassiker", "Schwein"], False),
        ("Kürbis-Kichererbsen-Eintopf", ["1 Hokkaido-Kürbis", "1 Dose Kichererbsen", "400 g stückige Tomaten", "1 TL Ras el Hanout"], ["Herbst", "Orientalisch"], False),
        ("Tomatensuppe mit Reis", ["1 kg Tomaten", "100 g Reis", "1 Zwiebel", "1 Bund Basilikum"], ["günstig"], True),
        ("Pichelsteiner Eintopf", ["300 g Rindfleisch", "300 g Schweinefleisch", "4 Kartoffeln", "3 Möhren", "1 Stange Lauch", "1/4 Wirsing"], ["Klassiker"], False),
        ("Möhreneintopf", ["1 kg Möhren", "4 Kartoffeln", "4 Wiener Würstchen", "1 Bund Petersilie"], ["Klassiker", "günstig"], True),
        ("Ungarische Gemüsesuppe mit Paprika", ["3 Paprika", "3 Kartoffeln", "2 Zwiebeln", "1 TL Rosenpaprika", "2 EL Tomatenmark", "100 g Schmand"], [], False),
        ("Ramen mit Ei und Gemüse", ["250 g Ramen-Nudeln", "4 Eier", "2 Pak Choi", "200 g Champignons", "3 EL Miso-Paste", "2 EL Sojasauce"], ["Asiatisch"], True),
    ]
    for name, ing, tags, kids in items:
        steps = ["Zwiebeln, Knoblauch und Gemüse schälen bzw. putzen und würfeln; Fleisch in Stücke schneiden.",
                 "In einem großen Topf etwas Öl erhitzen, Fleisch bzw. Hack (falls vorhanden) kräftig anbraten, dann Zwiebeln und Gewürze kurz mitrösten.",
                 "Gemüse und Hülsenfrüchte zugeben, mit Brühe auffüllen, bis alles gut bedeckt ist.",
                 "Zugedeckt köcheln lassen, bis alles weich ist (Gemüse ca. 25 Minuten, Gulasch bzw. Suppenhuhn 90 Minuten, getrocknete Erbsen 60 Minuten). Nudeln, Würstchen und Spinat erst in den letzten Minuten zugeben.",
                 "Kräftig mit Salz, Pfeffer und ggf. einem Schuss Essig abschmecken."]
        long = any(k in name for k in ["Gulasch", "Hühner", "Erbsen", "Pichel"])
        book.add(name, "Suppen & Eintöpfe", ing + ["1 Zwiebel", "2 Knoblauchzehen", "2 EL Öl", "1,5 l Brühe", "Salz", "Pfeffer"], steps,
                 description="Herzhafter Eintopf – schmeckt aufgewärmt noch besser.", keywords=["Eintopf", "One-Pot", "Meal-Prep"] + tags,
                 prep=20, cook=90 if long else 35, kids=kids)


def wraps(book: Book):
    items = [
        ("Hähnchen-Wraps mit Joghurtsauce", ["400 g Hähnchenbrust", "1 Eisbergsalat", "2 Tomaten", "150 g Naturjoghurt"], ["Hähnchen"]),
        ("Falafel-Wraps", ["16 Falafel", "200 g Hummus", "1 Gurke", "100 g Rotkohl"], ["Orientalisch"]),
        ("Tacos mit Rinderhack", ["8 Taco-Schalen", "500 g Rinderhackfleisch", "1 Dose Mais", "1 Eisbergsalat", "150 g Cheddar", "150 g Schmand"], ["Mexikanisch", "Rind"]),
        ("Quesadillas mit Bohnen und Käse", ["1 Dose schwarze Bohnen", "1 Dose Mais", "200 g geriebener Cheddar", "1 Paprika"], ["Mexikanisch"]),
        ("Burritos mit Reis und Bohnen", ["200 g Reis", "1 Dose Kidneybohnen", "1 Avocado", "150 g Salsa", "150 g geriebener Käse"], ["Mexikanisch"]),
        ("Fajitas mit Paprika und Hähnchen", ["500 g Hähnchenbrust", "3 Paprika", "2 Zwiebeln", "1 TL Kreuzkümmel", "150 g Schmand"], ["Mexikanisch", "Hähnchen"]),
        ("Lachs-Wraps mit Frischkäse", ["200 g Räucherlachs", "200 g Frischkäse", "1 Gurke", "1 Handvoll Rucola"], ["Fisch & Meeresfrüchte"]),
        ("Gemüse-Halloumi-Wraps", ["1 Halloumi", "1 Zucchini", "1 Paprika", "150 g Tzatziki"], []),
        ("Fischtacos mit Krautsalat", ["500 g Kabeljaufilet", "8 kleine Tortillas", "1/4 Rotkohl", "2 Limetten", "150 g Schmand"], ["Mexikanisch", "Fisch & Meeresfrüchte"]),
        ("Pulled-Jackfruit-Wraps", ["2 Dosen Jackfruit", "150 ml Barbecuesauce", "1/4 Weißkohl", "1 Möhre"], ["Barbecue"]),
        ("Döner-Teller selbst gemacht", ["500 g Hähnchenschenkel ohne Knochen", "2 TL Dönergewürz", "4 Fladenbrote", "1/4 Rotkohl", "2 Tomaten", "200 g Knoblauchjoghurt"], ["Hähnchen", "Streetfood"]),
        ("Gyros-Pita", ["500 g Schweinegeschnetzeltes", "2 TL Gyrosgewürz", "4 Pita-Brote", "1 rote Zwiebel", "200 g Tzatziki"], ["Griechisch", "Schwein"]),
    ]
    for name, ing, tags in items:
        tort = [] if any(x in " ".join(ing) for x in ["Taco-Schalen", "Tortillas", "Fladenbrote", "Pita"]) else ["8 Weizentortillas"]
        book.add(name, "Wraps & Tacos", tort + ing + ["1 EL Öl", "Salz", "Pfeffer"],
                 ["Fleisch, Fisch, Halloumi oder Füllung würzen und in einer Pfanne braten bzw. erhitzen.",
                  "Gemüse und Salat waschen und in Streifen schneiden.", "Tortillas bzw. Brote kurz in einer trockenen Pfanne oder im Ofen erwärmen.",
                  "Alles in Schälchen auf den Tisch stellen – jeder füllt und rollt selbst."],
                 description="Mitmach-Essen: Jeder baut sich seinen eigenen.", keywords=["Mitmach-Essen", "Fingerfood"] + tags, prep=20, cook=15, kids=True)


def patties(book: Book):
    items = [
        ("Frikadellen", ["500 g gemischtes Hackfleisch", "1 Brötchen vom Vortag", "1 Zwiebel", "1 Ei", "1 TL Senf"], ["Klassiker"], True),
        ("Gemüsebratlinge", ["3 Möhren", "1 Zucchini", "100 g Haferflocken", "2 Eier", "50 g Käse"], [], True),
        ("Linsenbratlinge", ["200 g rote Linsen", "1 Möhre", "50 g Paniermehl", "1 TL Kreuzkümmel"], ["Hülsenfrüchte"], False),
        ("Kichererbsen-Falafel", ["250 g getrocknete Kichererbsen (eingeweicht)", "1 Bund Petersilie", "1 Bund Koriander", "2 Knoblauchzehen", "1 TL Kreuzkümmel"], ["Orientalisch"], False),
        ("Hamburger klassisch", ["600 g Rinderhackfleisch", "4 Burger-Brötchen", "4 Scheiben Cheddar", "1 Tomate", "Salatblätter", "Ketchup und Senf"], ["Amerikanisch", "Grillen"], True),
        ("Lachsfrikadellen", ["400 g Lachsfilet", "1 Ei", "40 g Paniermehl", "1 Bund Dill", "1 Zitrone"], ["Fisch & Meeresfrüchte"], True),
        ("Zucchinipuffer", ["3 Zucchini", "2 Eier", "60 g Mehl", "60 g Feta"], ["Sommer"], True),
        ("Hähnchen-Nuggets aus dem Ofen", ["600 g Hähnchenbrust", "100 g Cornflakes", "2 Eier", "50 g Mehl", "1 TL Paprikapulver"], ["Hähnchen", "Ofen"], True),
        ("Spinat-Käse-Taler", ["300 g Blattspinat", "200 g Ricotta", "1 Ei", "80 g Paniermehl", "50 g Parmesan"], [], True),
        ("Bohnenburger", ["2 Dosen Kidneybohnen", "1 Zwiebel", "60 g Haferflocken", "1 TL Paprikapulver", "4 Burger-Brötchen"], ["Hülsenfrüchte", "Grillen"], False),
        ("Fischstäbchen selbst gemacht", ["600 g Seelachsfilet", "2 Eier", "50 g Mehl", "100 g Paniermehl"], ["Fisch & Meeresfrüchte"], True),
        ("Grünkernbratlinge", ["200 g Grünkernschrot", "500 ml Gemüsebrühe", "1 Zwiebel", "1 Ei", "1 TL Majoran"], ["Klassiker"], False),
    ]
    for name, ing, tags, kids in items:
        book.add(name, "Hauptgerichte", ing + ["Öl zum Braten", "Salz", "Pfeffer"],
                 ["Zutaten vorbereiten: Gemüse raspeln und ausdrücken, Linsen bzw. Grünkern garen und abkühlen lassen, Brötchen einweichen, Fisch oder Fleisch klein schneiden.",
                  "Alles gut vermengen und kräftig würzen. Ist die Masse zu weich, etwas Paniermehl oder Haferflocken zugeben.",
                  "Mit feuchten Händen flache Taler oder Patties formen; Nuggets und Fischstäbchen in Mehl, Ei und Panade wenden.",
                  "In einer Pfanne mit Öl von beiden Seiten 4–5 Minuten goldbraun braten oder auf einem Blech bei 200 °C 20 Minuten backen.",
                  "Mit Salat, Kartoffelsalat oder im Brötchen servieren."],
                 description="Lieblingsessen in Talerform – auch kalt fürs Picknick.", keywords=["Bratlinge", "Picknick"] + tags, prep=25, cook=20, kids=kids)


def fish(book: Book):
    items = [
        ("Lachs aus dem Ofen mit Zitronen-Kartoffeln", ["4 Lachsfilets", "1 kg kleine Kartoffeln", "1 Bio-Zitrone", "1 Bund Dill"]),
        ("Seelachs in Senfsauce", ["600 g Seelachsfilet", "2 EL mittelscharfer Senf", "200 ml Sahne", "1 Bund Dill"]),
        ("Kabeljau mit Kräuterkruste", ["4 Kabeljaufilets", "50 g Paniermehl", "50 g weiche Butter", "1 Bund Petersilie", "1 Zitrone"]),
        ("Fischcurry mit Kokos", ["600 g festes weißes Fischfilet", "400 ml Kokosmilch", "1 EL Currypaste", "1 Paprika", "200 g Zuckerschoten"]),
        ("Gebratene Forelle Müllerin Art", ["4 Forellen (küchenfertig)", "60 g Mehl", "80 g Butter", "1 Zitrone", "1 Bund Petersilie"]),
        ("Fisch in Tomatensauce mit Oliven", ["600 g Kabeljaufilet", "400 g stückige Tomaten", "60 g Oliven", "1 EL Kapern", "2 Knoblauchzehen"]),
        ("Matjes Hausfrauenart", ["8 Matjesfilets", "2 Äpfel", "1 Zwiebel", "4 Gewürzgurken", "200 g Schmand", "100 g Joghurt"]),
        ("Lachs-Gemüse-Päckchen", ["4 Lachsfilets", "1 Zucchini", "2 Möhren", "1 Stange Lauch", "1 Bio-Zitrone"]),
        ("Fischfrikassee", ["600 g Seelachsfilet", "300 g Champignons", "200 g Erbsen", "30 g Butter", "30 g Mehl", "200 ml Sahne"]),
        ("Garnelen in Knoblauchöl", ["500 g Garnelen", "6 Knoblauchzehen", "1 Chilischote", "100 ml Olivenöl", "1 Baguette"]),
        ("Thunfisch-Steak mit Sesam", ["4 Thunfischsteaks", "4 EL Sesam", "3 EL Sojasauce", "1 Limette"]),
        ("Zander auf Rahmlinsen", ["4 Zanderfilets", "200 g Berglinsen", "1 Möhre", "100 ml Sahne", "1 EL Senf"]),
    ]
    for name, ing in items:
        book.add(name, "Fisch", ing + ["2 EL Öl", "Salz", "Pfeffer"],
                 ["Fisch kalt abspülen, trocken tupfen, mit Zitronensaft beträufeln, salzen und pfeffern.",
                  "Beilagen und Gemüse vorbereiten und vorgaren (Kartoffeln 15 Minuten kochen bzw. vorrösten, Linsen 25 Minuten garen).",
                  "Sauce bzw. Kruste nach Rezept zubereiten.",
                  "Fisch in der Pfanne 2–3 Minuten pro Seite braten, in der Sauce gar ziehen lassen oder im Ofen bei 200 °C 12–15 Minuten garen.",
                  "Mit frischen Kräutern bestreut servieren."],
                 description="Fisch, der gelingt – saftig und unkompliziert.", keywords=["Fisch & Meeresfrüchte"], prep=15, cook=25,
                 kids=name.startswith(("Lachs", "Seelachs", "Fischfrikassee", "Kabeljau")))


def drinks(book: Book):
    items = [
        ("Zitronenlimonade", ["4 Zitronen", "80 g Zucker", "1 l Mineralwasser", "1 Bund Minze"], ["Sommer"]),
        ("Eistee Pfirsich", ["4 Beutel schwarzer Tee", "1 l Wasser", "2 Pfirsiche", "3 EL Honig"], ["Sommer"]),
        ("Heiße Schokolade", ["800 ml Milch", "100 g Zartbitterschokolade", "2 EL Zucker", "1 Prise Zimt"], ["Winter"]),
        ("Kinderpunsch", ["1 l Apfelsaft", "500 ml roter Traubensaft", "1 Orange", "2 Zimtstangen", "3 Nelken"], ["Weihnachten", "Winter"]),
        ("Ingwer-Zitronen-Tee", ["1 Stück Ingwer (5 cm)", "1 Zitrone", "2 EL Honig", "1 l Wasser"], ["Erkältung", "Winter"]),
        ("Erdbeer-Milchshake", ["300 g Erdbeeren", "600 ml kalte Milch", "2 Kugeln Vanilleeis"], ["Sommer"]),
        ("Gurken-Minz-Wasser", ["1/2 Gurke", "1 Bund Minze", "1 Limette", "1,5 l Wasser"], ["Sommer"]),
        ("Goldene Milch", ["800 ml Milch oder Haferdrink", "1 TL Kurkuma", "1/2 TL Zimt", "1 Msp. Ingwer", "1 EL Honig"], ["Winter"]),
        ("Rhabarberschorle", ["500 g Rhabarber", "80 g Zucker", "500 ml Wasser", "1 l Mineralwasser"], ["Frühling"]),
        ("Holunderblüten-Limo", ["150 ml Holunderblütensirup", "1 Zitrone", "1 l Mineralwasser", "Minze"], ["Sommer"]),
    ]
    for name, ing, tags in items:
        book.add(name, "Getränke", ing,
                 ["Obst bzw. Gewürze vorbereiten (waschen, schneiden, auspressen).",
                  "Für warme Getränke alles im Topf erhitzen und 5–10 Minuten ziehen lassen; für kalte Getränke Sirup bzw. Tee ansetzen und abkühlen lassen.",
                  "Mit den restlichen Zutaten auffüllen bzw. mixen, abschmecken.", "Warm in Tassen oder kalt mit Eiswürfeln servieren."],
                 description="Selbst gemacht statt gekauft.", keywords=["Getränk"] + tags, yield_=4, prep=10, cook=10, kids=True)


def desserts(book: Book):
    items = [
        ("Schokopudding", ["500 ml Milch", "40 g Speisestärke", "50 g Zucker", "2 EL Kakao", "50 g Zartbitterschokolade"], "koch"),
        ("Vanillepudding", ["500 ml Milch", "40 g Speisestärke", "50 g Zucker", "1 Vanilleschote", "1 Eigelb"], "koch"),
        ("Grießbrei mit Kirschen", ["750 ml Milch", "80 g Weichweizengrieß", "40 g Zucker", "1 Glas Kirschen"], "koch"),
        ("Milchreis mit Zimt und Zucker", ["250 g Milchreis", "1 l Milch", "40 g Zucker", "1 Prise Salz", "Zimt und Zucker"], "koch"),
        ("Rote Grütze mit Vanillesoße", ["500 g gemischte Beeren", "250 ml Kirschsaft", "30 g Speisestärke", "60 g Zucker", "500 ml Vanillesoße"], "koch"),
        ("Quarkspeise mit Mandarinen", ["500 g Quark", "200 g Sahne", "1 Dose Mandarinen", "3 EL Zucker", "1 Päckchen Vanillezucker"], "kalt"),
        ("Tiramisu", ["250 g Mascarpone", "250 g Quark", "200 g Löffelbiskuits", "300 ml kalter Espresso", "3 EL Zucker", "2 EL Kakao"], "kalt"),
        ("Erdbeer-Tiramisu", ["250 g Mascarpone", "250 g Quark", "200 g Löffelbiskuits", "500 g Erdbeeren", "200 ml Orangensaft", "3 EL Zucker"], "kalt"),
        ("Apfelcrumble", ["1 kg Äpfel", "1 TL Zimt", "150 g Mehl", "100 g Butter", "100 g Zucker", "50 g Haferflocken"], "ofen"),
        ("Beeren-Crumble", ["600 g gemischte Beeren", "150 g Mehl", "100 g Butter", "100 g brauner Zucker", "50 g gehackte Mandeln"], "ofen"),
        ("Bratäpfel mit Nussfüllung", ["4 große Äpfel", "50 g gehackte Walnüsse", "2 EL Rosinen", "2 EL Honig", "1 TL Zimt", "Vanillesoße"], "ofen"),
        ("Panna Cotta mit Himbeersoße", ["500 ml Sahne", "60 g Zucker", "1 Vanilleschote", "4 Blatt Gelatine", "250 g Himbeeren"], "koch"),
        ("Mousse au Chocolat", ["200 g Zartbitterschokolade", "3 Eier", "200 ml Sahne", "1 EL Zucker"], "kalt"),
        ("Obstsalat mit Joghurt", ["2 Äpfel", "2 Bananen", "2 Orangen", "200 g Weintrauben", "2 Kiwis", "200 g Joghurt", "1 EL Honig"], "kalt"),
        ("Bananeneis ohne Eismaschine", ["4 reife Bananen (gefroren)", "2 EL Erdnussbutter", "50 ml Milch"], "kalt"),
        ("Joghurt-Eis am Stiel mit Beeren", ["500 g Joghurt", "200 g Beeren", "3 EL Honig"], "kalt"),
        ("Kaiserschmarrn-Muffins", ["3 Eier", "250 ml Milch", "125 g Mehl", "2 EL Zucker", "2 EL Rosinen", "Puderzucker"], "ofen"),
        ("Schoko-Lava-Küchlein", ["100 g Zartbitterschokolade", "100 g Butter", "2 Eier", "2 Eigelb", "60 g Zucker", "30 g Mehl"], "ofen"),
        ("Zwetschgenröster mit Grießschnitten", ["500 g Zwetschgen", "50 g Zucker", "1 Zimtstange", "500 ml Milch", "100 g Grieß", "1 Ei"], "koch"),
        ("Arme Ritter", ["8 Scheiben altbackenes Weißbrot", "2 Eier", "250 ml Milch", "1 TL Zimt", "2 EL Zucker", "Butter zum Braten"], "pfanne"),
        ("Apfelküchle", ["4 Äpfel", "150 g Mehl", "200 ml Milch", "2 Eier", "1 EL Zucker", "Zimt und Zucker"], "pfanne"),
        ("Dampfnudeln mit Vanillesoße", ["500 g Mehl", "1 Würfel Hefe", "250 ml Milch", "60 g Butter", "1 Ei", "50 g Zucker", "500 ml Vanillesoße"], "pfanne"),
        ("Chia-Pudding mit Mango", ["60 g Chiasamen", "400 ml Kokosmilch", "1 Mango", "1 EL Ahornsirup"], "kalt"),
        ("Zitronen-Quark-Creme mit Keksen", ["500 g Quark", "200 g Sahne", "1 Bio-Zitrone", "80 g Zucker", "100 g Butterkekse"], "kalt"),
    ]
    stepmap = {
        "koch": ["Etwas Milch bzw. Saft mit Stärke (falls vorhanden) glatt rühren.", "Restliche Flüssigkeit mit Zucker und Aromen aufkochen, Stärke einrühren bzw. Getreide einrieseln lassen und unter Rühren garen, bis die Masse eindickt (Milchreis 30 Minuten quellen lassen).",
                 "Gelatine (falls verwendet) einweichen und in der heißen Masse auflösen.", "In Schalen füllen, abkühlen lassen und mit Obst bzw. Soße servieren."],
        "kalt": ["Alle Zutaten bereitstellen, Obst waschen und klein schneiden.", "Cremige Zutaten mit Zucker glatt rühren, Sahne steif schlagen und unterheben (Schokolade vorher schmelzen).",
                 "In Gläser oder eine Form schichten bzw. pürieren und einfrieren (bei Eis 4 Stunden).", "Mindestens 1 Stunde kalt stellen und gekühlt servieren."],
        "ofen": ["Backofen auf 180 °C Ober-/Unterhitze vorheizen, eine Form fetten.", "Obst bzw. Teig vorbereiten und in die Form geben.",
                 "Streusel, Füllung oder Teig nach Rezept zubereiten und verteilen.", "20–35 Minuten backen, bis alles goldbraun ist, und warm servieren."],
        "pfanne": ["Teig bzw. Eiermilch aus den Zutaten anrühren (Hefeteig 1 Stunde gehen lassen).", "Äpfel in Ringe schneiden bzw. Brot einweichen.",
                   "In einer Pfanne mit Butter von beiden Seiten goldbraun braten (Dampfnudeln zugedeckt mit etwas Milch 20 Minuten garen).", "Mit Zimt und Zucker oder Vanillesoße servieren."],
    }
    for name, ing, kind in items:
        book.add(name, "Desserts", ing, stepmap[kind], description="Süßer Abschluss – oder süße Hauptmahlzeit.",
                 keywords=["Dessert", "süß"] + (["Ofen"] if kind == "ofen" else []) + (["ohne Kochen"] if kind == "kalt" else []),
                 prep=15, cook={"koch": 15, "kalt": 0, "ofen": 30, "pfanne": 20}[kind] + (30 if "Milchreis" in name else 0), kids="Tiramisu" not in name or "Erdbeer" in name)


def sides(book: Book):
    items = [
        ("Kartoffelpüree", ["1 kg mehligkochende Kartoffeln", "200 ml Milch", "50 g Butter", "1 Prise Muskat"], 25),
        ("Bratkartoffeln mit Zwiebeln", ["1 kg festkochende Kartoffeln (vom Vortag gekocht)", "2 Zwiebeln", "3 EL Butterschmalz"], 20),
        ("Rotkohl nach Omas Art", ["1 Rotkohl", "2 Äpfel", "1 Zwiebel", "3 EL Rotweinessig", "2 EL Zucker", "2 Lorbeerblätter", "3 Nelken"], 60),
        ("Ofenpommes", ["1 kg festkochende Kartoffeln", "3 EL Öl", "1 TL Paprikapulver"], 35),
        ("Süßkartoffel-Pommes", ["1 kg Süßkartoffeln", "2 EL Speisestärke", "3 EL Öl"], 30),
        ("Petersilienkartoffeln", ["1 kg kleine festkochende Kartoffeln", "30 g Butter", "1 Bund Petersilie"], 25),
        ("Rahmwirsing", ["1 Wirsing", "200 ml Sahne", "1 Zwiebel", "1 Prise Muskat"], 20),
        ("Glasierte Möhren", ["750 g Möhren", "30 g Butter", "1 EL Honig", "1 Bund Petersilie"], 15),
        ("Kartoffelknödel", ["1 kg mehligkochende Kartoffeln", "100 g Kartoffelstärke", "1 Ei", "1 Prise Muskat"], 30),
        ("Semmelknödel", ["6 Brötchen vom Vortag", "250 ml Milch", "2 Eier", "1 Zwiebel", "1 Bund Petersilie"], 25),
        ("Spätzle selbst gemacht", ["400 g Mehl", "4 Eier", "150 ml Wasser", "1 TL Salz"], 20),
        ("Sauerkraut mit Apfel", ["800 g Sauerkraut", "1 Apfel", "1 Zwiebel", "1 Lorbeerblatt", "5 Wacholderbeeren"], 30),
        ("Gebratener grüner Spargel", ["1 kg grüner Spargel", "2 EL Olivenöl", "1 Zitrone", "30 g Parmesan"], 10),
        ("Rosmarinkartoffeln", ["1 kg Drillinge", "3 Zweige Rosmarin", "4 EL Olivenöl", "4 Knoblauchzehen"], 35),
        ("Reis mit Erbsen und Kurkuma", ["300 g Basmatireis", "150 g TK-Erbsen", "1 TL Kurkuma", "1 EL Butter"], 20),
        ("Rahmkohlrabi", ["3 Kohlrabi", "150 ml Sahne", "1 EL Butter", "1 Prise Muskat"], 20),
        ("Kartoffelrösti", ["1 kg festkochende Kartoffeln", "1 Ei", "2 EL Mehl", "Öl zum Braten"], 25),
        ("Grüne Bohnen im Speckmantel", ["500 g grüne Bohnen", "8 Scheiben Bacon"], 20),
        ("Ofengemüse-Couscous", ["250 g Couscous", "1 Zucchini", "1 Paprika", "1 rote Zwiebel", "2 EL Olivenöl"], 25),
        ("Maiskolben vom Grill mit Kräuterbutter", ["4 Maiskolben", "60 g Kräuterbutter"], 20),
    ]
    for name, ing, cook in items:
        book.add(name, "Beilagen", ing + ["Salz", "Pfeffer"],
                 ["Zutaten waschen, schälen und nach Bedarf schneiden oder raspeln.",
                  "Je nach Beilage kochen, braten, dünsten oder im Ofen bei 200 °C garen, bis alles gar und ggf. goldbraun ist.",
                  "Mit Butter, Kräutern bzw. Gewürzen verfeinern.", "Mit Salz und Pfeffer abschmecken und heiß servieren."],
                 description="Die passende Beilage für viele Hauptgerichte.", keywords=["Beilage"] + (["Klassiker"] if any(k in name for k in ["Püree", "Knödel", "Rotkohl", "Spätzle", "Bratkartoffel"]) else []),
                 prep=15, cook=cook, kids=any(k in name for k in ["Püree", "Pommes", "Spätzle", "Petersilienkartoffeln", "Möhren", "Mais", "Reis"]))


def breads(book: Book):
    items = [
        ("Schnelles Joghurtbrot", ["500 g Dinkelmehl", "500 g Naturjoghurt", "1 Päckchen Backpulver", "100 g Saaten", "1,5 TL Salz"], 60),
        ("Körnerbrötchen über Nacht", ["500 g Dinkelmehl Type 630", "5 g frische Hefe", "350 ml kaltes Wasser", "80 g Körnermischung", "10 g Salz"], 25),
        ("Pizzabrötchen", ["400 g Mehl", "1/2 Würfel Hefe", "250 ml Wasser", "100 g Salami", "100 g Käse", "2 EL Tomatenmark"], 20),
        ("Zimtschnecken", ["500 g Mehl", "1 Würfel Hefe", "250 ml Milch", "80 g Butter", "80 g Zucker", "1 Ei", "Füllung: 80 g Butter, 100 g brauner Zucker, 2 EL Zimt"], 25),
        ("Hefezopf", ["500 g Mehl", "1 Würfel Hefe", "200 ml Milch", "80 g Butter", "80 g Zucker", "1 Ei", "1 Eigelb zum Bestreichen", "Hagelzucker"], 35),
        ("Laugenbrezeln", ["500 g Mehl", "1/2 Würfel Hefe", "300 ml Wasser", "30 g Butter", "1 l Wasser mit 4 EL Natron", "grobes Salz"], 18),
        ("Focaccia mit Rosmarin", ["500 g Mehl", "1/2 Würfel Hefe", "400 ml Wasser", "80 ml Olivenöl", "2 Zweige Rosmarin", "Meersalz"], 25),
        ("Fladenbrot", ["500 g Mehl", "1/2 Würfel Hefe", "300 ml Wasser", "2 EL Öl", "1 Eigelb", "1 EL Sesam", "1 TL Schwarzkümmel"], 20),
        ("Kürbisbrot", ["500 g Mehl", "300 g Kürbispüree", "1/2 Würfel Hefe", "100 ml Milch", "1 TL Salz", "Kürbiskerne"], 35),
        ("Knäckebrot mit Saaten", ["100 g Haferflocken", "100 g Sonnenblumenkerne", "50 g Leinsamen", "50 g Sesam", "250 ml Wasser", "1 TL Salz"], 60),
    ]
    for name, ing, cook in items:
        book.add(name, "Brot & Brötchen", ing,
                 ["Trockene Zutaten mischen, Hefe (falls verwendet) in der lauwarmen Flüssigkeit auflösen und alles 8–10 Minuten zu einem glatten Teig kneten.",
                  "Teig abgedeckt gehen lassen, bis er sich verdoppelt hat (1 Stunde, bei Übernacht-Teigen im Kühlschrank 8–12 Stunden).",
                  "Formen, belegen bzw. füllen und auf ein Blech mit Backpapier setzen; nochmals 20 Minuten gehen lassen.",
                  f"Im vorgeheizten Ofen bei 200–220 °C etwa {cook} Minuten backen, bis alles goldbraun ist."],
                 description="Frisch gebacken duftet die ganze Wohnung.", keywords=["Backen", "Brot", "Wochenende"], yield_=10, prep=30 if cook < 60 else 15, cook=cook,
                 kids=name in ("Pizzabrötchen", "Zimtschnecken", "Hefezopf", "Laugenbrezeln"))


def snacks(book: Book):
    items = [
        ("Gemüsesticks mit Joghurt-Dip", ["2 Möhren", "1 Gurke", "1 Paprika", "200 g Joghurt", "1 TL Kräuter"]),
        ("Apfelchips aus dem Ofen", ["4 Äpfel", "1 TL Zimt"]),
        ("Energiebällchen mit Datteln", ["200 g Datteln", "100 g Haferflocken", "50 g Mandeln", "2 EL Kakao"]),
        ("Popcorn selbst gemacht", ["100 g Popcornmais", "2 EL Kokosöl", "1 EL Zucker oder Salz"]),
        ("Käse-Spieße mit Trauben", ["200 g Gouda", "200 g Weintrauben", "Holzspieße"]),
        ("Müsliriegel", ["200 g Haferflocken", "100 g Honig", "50 g Butter", "50 g getrocknete Aprikosen", "50 g Nüsse"]),
        ("Geröstete Kichererbsen", ["2 Dosen Kichererbsen", "2 EL Olivenöl", "1 TL Paprikapulver"]),
        ("Mini-Pizzen aus Toast", ["8 Scheiben Toast", "4 EL Tomatenmark", "100 g Kochschinken", "100 g geriebener Käse"]),
        ("Gefüllte Eier", ["6 Eier", "2 EL Mayonnaise", "1 TL Senf", "Paprikapulver"]),
        ("Käsestangen aus Blätterteig", ["1 Rolle Blätterteig", "100 g Bergkäse", "1 Eigelb", "1 TL Paprika"]),
        ("Frucht-Spieße mit Schokolade", ["1 Ananas", "250 g Erdbeeren", "2 Bananen", "100 g Zartbitterschokolade"]),
        ("Würstchen im Schlafrock", ["1 Rolle Blätterteig", "8 Wiener Würstchen", "1 Eigelb"]),
        ("Gemüse-Chips", ["2 Rote Bete", "2 Pastinaken", "1 Süßkartoffel", "2 EL Öl"]),
        ("Frozen Joghurt-Bites", ["300 g griechischer Joghurt", "150 g Beeren", "2 EL Honig"]),
    ]
    for name, ing in items:
        book.add(name, "Snacks", ing,
                 ["Zutaten vorbereiten: Obst und Gemüse waschen und schneiden, Eier kochen, Teig ausrollen.",
                  "Je nach Rezept mischen, formen, aufspießen oder belegen.",
                  "Bei Bedarf im Ofen bei 180–200 °C backen bzw. trocknen (Chips 1–2 Stunden bei 100 °C), im Topf poppen oder im Kühlschrank fest werden lassen.",
                  "Gut abkühlen lassen und luftdicht aufbewahren oder sofort naschen."],
                 description="Für zwischendurch, die Brotdose oder den Filmabend.", keywords=["Snack", "Brotdose", "Fingerfood"],
                 prep=15, cook=90 if "Chips" in name else (25 if any(k in name for k in ["Blätterteig", "Käsestangen", "Würstchen", "Kichererbsen", "Mini-Pizzen", "Müsliriegel"]) else 5), kids=True)


def quiches(book: Book):
    items = [("Quiche Lorraine", ["200 g Speckwürfel", "1 Zwiebel", "150 g Gruyère"]), ("Lauch-Quiche", ["3 Stangen Lauch", "100 g Bergkäse"]),
             ("Spinat-Feta-Quiche", ["400 g Blattspinat", "200 g Feta"]), ("Tomaten-Ziegenkäse-Tarte", ["400 g Kirschtomaten", "150 g Ziegenkäse", "1 TL Thymian"]),
             ("Brokkoli-Lachs-Quiche", ["1 Brokkoli", "200 g Lachsfilet"]), ("Zwiebelkuchen", ["1 kg Zwiebeln", "150 g Speckwürfel", "1 TL Kümmel"]),
             ("Kürbis-Quiche", ["600 g Hokkaido-Kürbis", "100 g Feta", "1 TL Rosmarin"]), ("Spargel-Quiche", ["500 g grüner Spargel", "100 g Parmesan"])]
    for name, ing in items:
        book.add(name, "Herzhaft gebacken", ["250 g Mehl", "125 g kalte Butter", "1 Ei (Teig)", "3 EL kaltes Wasser", "Guss: 200 g Schmand", "200 ml Milch", "3 Eier", "1 Prise Muskat"] + ing + ["Salz", "Pfeffer"],
                 ["Mehl, Butter, 1 Ei, Wasser und eine Prise Salz rasch zu einem Mürbeteig verkneten und 30 Minuten kühlen.",
                  "Backofen auf 200 °C Ober-/Unterhitze vorheizen. Teig ausrollen und eine Tarteform (28 cm) damit auslegen, Rand hochziehen.",
                  "Füllung vorbereiten: Gemüse putzen und anbraten bzw. blanchieren, Speck auslassen, Käse zerbröseln.",
                  "Füllung auf dem Teig verteilen, Schmand, Milch und Eier verquirlen, würzen und darübergießen.",
                  "35–40 Minuten goldbraun backen, kurz ruhen lassen und anschneiden."],
                 description="Lauwarm oder kalt ein Genuss – auch fürs Buffet.", keywords=["Quiche", "Ofen", "Buffet"], yield_=6, prep=45, cook=40, tools=["Tarteform"],
                 kids=name in ("Quiche Lorraine", "Zwiebelkuchen"))


FAMILIES = [cream_soups, wok, curries, sheet_pans, pasta, salads, bowls, risotto, pizzas, breakfast, muffins, bakes,
            spreads, casseroles, stews, wraps, patties, fish, drinks, desserts, sides, breads, snacks, quiches]


def build() -> Book:
    book = Book()
    load_text(book, os.path.join(HERE, "klassiker.txt"))
    for fam in FAMILIES:
        fam(book)
    return book


def safe_folder(name: str) -> str:
    return re.sub(r'[\\/:*?"<>|]', "-", name).strip(" .")


def main(argv):
    if len(argv) < 2:
        print(__doc__)
        return 1
    target = argv[1]
    limit = None
    if "--limit" in argv:
        limit = int(argv[argv.index("--limit") + 1])
    book = build()
    recipes = book.recipes[:limit] if limit else book.recipes
    base = datetime(2026, 1, 1, tzinfo=timezone.utc)
    os.makedirs(target, exist_ok=True)
    for i, r in enumerate(recipes):
        r = dict(r)
        stamp = (base + timedelta(hours=i * 7)).isoformat()
        r["dateCreated"] = stamp
        r["dateModified"] = stamp
        folder = os.path.join(target, safe_folder(r["name"]))
        os.makedirs(folder, exist_ok=True)
        with open(os.path.join(folder, "recipe.json"), "w", encoding="utf-8") as fh:
            json.dump(r, fh, ensure_ascii=False, indent=2)
    cats: dict[str, int] = {}
    for r in recipes:
        cats[r["recipeCategory"]] = cats.get(r["recipeCategory"], 0) + 1
    print(f"{len(recipes)} Rezepte geschrieben nach {target}")
    for c, n in sorted(cats.items(), key=lambda x: -x[1]):
        print(f"  {n:4d}  {c}")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv))
