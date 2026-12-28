#!/usr/bin/env bash
# Eine gelöschte Familie ist für alle Mitglieder weg, Außenstehende sehen sie nie.
. "$(dirname "$0")/lib.sh"

F=$(new_family admin Löschtest)
expect 'Außenstehende bekommen 404' 404 "$(status kind GET "/families/$F/shopping")"
api admin POST "/families/$F/members" '{"uid":"kind"}' >/dev/null
expect 'Mitglied sieht die Familie' 200 "$(status kind GET "/families/$F")"
expect 'Nur wer sie angelegt hat, darf löschen' 403 "$(status kind DELETE "/families/$F")"
api admin DELETE "/families/$F" >/dev/null
expect 'Familie ist weg' 404 "$(status kind GET "/families/$F")"
