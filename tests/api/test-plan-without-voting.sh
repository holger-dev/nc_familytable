#!/usr/bin/env bash
# Ohne Abstimmung planen Eltern direkt, Kinder können nur vorschlagen.
. "$(dirname "$0")/lib.sh"

F=$(new_family admin 'Zu zweit')
api admin POST "/families/$F/members" '{"uid":"kind"}' >/dev/null
WEEK=$(date -d '+14 days' +%G-W%V)
DAY=$(date -d '+14 days' +%F)
plan() { api admin GET "/families/$F/plan?week=$WEEK" | json "$1"; }

expect 'Neue Familien stimmen ab' 'True voting' "$(plan 'str(d["voting"]) + " " + d["phase"]')"
expect 'Kinder dürfen das nicht umstellen' 403 "$(status kind PUT "/families/$F" '{"voting":false}')"
expect 'Einstellung wird gespeichert' False "$(api admin PUT "/families/$F" '{"voting":false}' | json 'd["voting"]')"
expect 'Ohne Abstimmung beginnt die Woche mit dem Planen' 'False deciding False' "$(plan 'str(d["voting"]) + " " + d["phase"] + " " + str(d["votingOpen"])')"

P=$(api kind POST "/families/$F/proposals" "{\"date\":\"$DAY\",\"meal\":0,\"title\":\"Pizza\"}" | json 'd["proposal"]["id"]')
expect 'Kinder schlagen vor, aber stimmen nicht ab' 403 "$(status kind POST "/families/$F/proposals/$P/vote")"

api admin POST "/families/$F/decisions" "{\"date\":\"$DAY\",\"meal\":1,\"title\":\"Suppe\"}" >/dev/null
expect 'Nach dem ersten Gericht geht es ans Einkaufen' shopping "$(plan 'd["phase"]')"

api admin PUT "/families/$F" '{"voting":true}' >/dev/null
expect 'Wieder einschalten geht' voting "$(plan 'd["phase"]')"
