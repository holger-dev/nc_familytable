#!/usr/bin/env bash
# Artikel, die schon auf einer Liste stehen, kommen beim Verknüpfen mit nach Groceries.
. "$(dirname "$0")/lib.sh"

if ! $OCC app:enable groceries >/dev/null 2>&1 && ! $OCC app:install groceries >/dev/null 2>&1; then
	echo 'übersprungen: Groceries lässt sich hier nicht installieren'
	exit 0
fi
G=$NC_URL/ocs/v2.php/apps/groceries/api/v1
GID=$(request admin POST "$G/lists" '{"name":"Drogerie"}' | json 'd["ocs"]["data"]["id"]')
in_groceries() { request admin GET "$G/lists/$GID/changes" | json '", ".join(sorted(i["name"] for i in d["ocs"]["data"]["items"]))'; }

F=$(new_family admin 'Groceries')
L=$(api admin POST "/families/$F/shopping/lists" '{"name":"Drogerie","categories":["drogerie"]}' | json 'd["id"]')
api admin POST "/families/$F/shopping/items" '{"name":"Zahnpasta","listId":"auto"}' >/dev/null
api admin POST "/families/$F/shopping/items" '{"name":"Milch","listId":"auto"}' >/dev/null
api admin PUT "/families/$F/shopping/lists/$L" "{\"groceriesListId\":$GID}" >/dev/null

expect 'Zahnpasta liegt jetzt in Groceries' 'Zahnpasta' "$(in_groceries)"
expect 'Andere Listen bleiben unberührt' 'Milch' "$(open_items admin "$F")"

# Doppelt abgeschickt (Doppelklick): Mengen dürfen sich nicht verdoppeln
F=$(new_family admin 'Doppelt verknüpft')
GID=$(request admin POST "$G/lists" '{"name":"Doppelt"}' | json 'd["ocs"]["data"]["id"]')
L=$(api admin POST "/families/$F/shopping/lists" '{"name":"Drogerie"}' | json 'd["id"]')
for i in 1 2 3 4 5 6 7 8; do api admin POST "/families/$F/shopping/items" "{\"name\":\"Artikel $i\",\"quantity\":1,\"parse\":false,\"listId\":$L}" >/dev/null; done
for _ in 1 2 3; do api admin PUT "/families/$F/shopping/lists/$L" "{\"groceriesListId\":$GID}" >/dev/null & done
wait
expect 'Jeder Artikel kommt genau einmal an' '8 x 1' "$(request admin GET "$G/lists/$GID/changes" | json 'str(len(d["ocs"]["data"]["items"])) + " x " + "/".join(sorted({i["quantity"] for i in d["ocs"]["data"]["items"]}))')"
