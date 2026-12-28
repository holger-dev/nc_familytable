#!/usr/bin/env bash
# Wird ein Gericht aufgehoben, bleiben Mengen aus anderen Quellen auf der Einkaufsliste.
. "$(dirname "$0")/lib.sh"

DAY1=$(date -d tomorrow +%F)
DAY2=$(date -d '2 days' +%F)
new_recipe admin Testbrot '["500 g Mehl"]'
new_recipe admin Testkuchen '["250 g Mehl"]'

# decide FAMILIE TAG REZEPT – festlegen, abgleichen, Vorschläge übernehmen, gibt die Festlegung aus
decide() {
	api admin POST "/families/$1/decisions" "{\"date\":\"$2\",\"meal\":0,\"recipeId\":\"$(recipe_id admin "$1" "$3")\"}" | json 'd["decision"]["id"]'
	api admin POST "/families/$1/shopping/sync" >/dev/null
	api admin POST "/families/$1/shopping/suggestions/accept-all" >/dev/null
}
cancel() {
	api admin DELETE "/families/$1/decisions/$2" >/dev/null
	api admin POST "/families/$1/shopping/sync" >/dev/null
}

F=$(new_family admin 'Nur ein Gericht')
D=$(decide "$F" "$DAY1" Testbrot)
cancel "$F" "$D"
expect 'Zutaten nur aus dem Gericht verschwinden' '' "$(open_items admin "$F")"

F=$(new_family admin 'Erst Gericht, dann selbst')
D=$(decide "$F" "$DAY1" Testbrot)
api admin POST "/families/$F/shopping/items" '{"name":"Mehl","quantity":1,"unit":"kg"}' >/dev/null
cancel "$F" "$D"
expect 'Selbst eingetragenes Mehl bleibt' 'Mehl 1,5 kg' "$(open_items admin "$F")"

F=$(new_family admin 'Zwei Gerichte')
D=$(decide "$F" "$DAY1" Testbrot)
decide "$F" "$DAY2" Testkuchen >/dev/null
cancel "$F" "$D"
expect 'Mehl für das zweite Gericht bleibt' 'Mehl 750 g' "$(open_items admin "$F")"

F=$(new_family admin 'Nachträglich zusammengeführt')
D=$(decide "$F" "$DAY1" Testbrot)
api admin POST "/families/$F/shopping/items" '{"name":"Mehl","quantity":1,"unit":"kg","merge":false}' >/dev/null
open_items admin "$F" >/dev/null
cancel "$F" "$D"
expect 'Auch nach dem Aufräumen von Doppelten bleibt es' 'Mehl 1,5 kg' "$(open_items admin "$F")"
