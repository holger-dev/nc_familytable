#!/usr/bin/env bash
# Derselbe Request (gleiche clientId) zählt nur einmal, auch wenn der Artikel zusammengeführt wurde.
. "$(dirname "$0")/lib.sh"

F=$(new_family admin 'Wiederholt')
add() { api admin POST "/families/$F/shopping/items" "$1"; }

add '{"name":"Milch","quantity":1,"unit":"l"}' >/dev/null
for _ in 1 2 3; do
	N=$(add '{"name":"Milch","quantity":1,"unit":"l","clientId":"a"}' | json 'd["display"]["quantity"]')
	expect 'Antwort zeigt den Artikel' '2 l' "$N"
done
expect 'Zusammengeführt wird nur einmal' 'Milch 2 l' "$(open_items admin "$F")"

for _ in 1 2; do add '{"name":"Eier","quantity":6,"clientId":"b"}' >/dev/null; done
expect 'Neuer Artikel nur einmal' 'Eier 6, Milch 2 l' "$(open_items admin "$F")"

ID=$(add '{"name":"Brot","clientId":"c"}' | json 'd["id"]')
api admin DELETE "/families/$F/shopping/items/$ID" >/dev/null
expect 'Wiederholung nach dem Löschen legt nichts neu an' "$ID" "$(add '{"name":"Brot","clientId":"c"}' | json 'd["id"]')"
expect 'Brot bleibt gelöscht' 'Eier 6, Milch 2 l' "$(open_items admin "$F")"

expect 'Ungültiger Request scheitert' 400 "$(status admin POST "/families/$F/shopping/items" '{"name":"","clientId":"d"}')"
add '{"name":"Salz","clientId":"d"}' >/dev/null
expect 'und verbraucht die clientId nicht' 'Eier 6, Milch 2 l, Salz' "$(open_items admin "$F")"

for _ in 1 2 3 4 5 6; do add '{"name":"Mehl","quantity":1,"unit":"kg","clientId":"e"}' >/dev/null 2>&1 & done
wait
expect 'Gleichzeitige Wiederholungen zählen einmal' 'Eier 6, Mehl 1 kg, Milch 2 l, Salz' "$(open_items admin "$F")"

OK=0
for round in 1 2 3 4 5; do
	PIDS=()
	for i in 1 2 3 4 5 6; do add "{\"name\":\"Neu $round\",\"clientId\":\"n-$round-$i\"}" >/dev/null & PIDS+=($!); done
	for p in "${PIDS[@]}"; do wait "$p" && OK=$((OK + 1)); done
done
expect 'Derselbe neue Artikel von mehreren Personen gleichzeitig' 30 "$OK"

F2=$(new_family admin 'Andere Familie')
api admin POST "/families/$F2/shopping/items" '{"name":"Tee","clientId":"a"}' >/dev/null
expect 'clientId gilt pro Familie' 'Tee' "$(open_items admin "$F2")"
