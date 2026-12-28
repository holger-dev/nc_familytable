# Helfer für die API-Tests, wird von test-*.sh eingebunden.
# Braucht ein laufendes Nextcloud mit den Konten aus .github/workflows/ci.yml (admin, kind).
set -euo pipefail

NC_URL=${NC_URL:-http://localhost:8080}
OCC=${OCC:-php occ}
B=$NC_URL/index.php/apps/familytable/api/v1

# Passwort eines Testkontos
password() { [ "$1" = admin ] && echo admin || echo Test-Pass-123; }

# request KONTO METHODE URL [JSON] – gibt die Antwort aus, scheitert bei HTTP-Fehlern
request() {
	curl -fsS -u "$1:$(password "$1")" -H 'OCS-APIREQUEST: true' -H 'Accept: application/json' \
		-H 'Content-Type: application/json' -X "$2" "$3" -d "${4:-{\}}"
}

# api KONTO METHODE PFAD [JSON]
api() { request "$1" "$2" "$B$3" "${4:-{\}}"; }

# status KONTO METHODE PFAD [JSON] – nur der HTTP-Status
status() {
	curl -sS -o /dev/null -w '%{http_code}' -u "$1:$(password "$1")" -H 'OCS-APIREQUEST: true' \
		-H 'Content-Type: application/json' -X "$2" "$B$3" -d "${4:-{\}}"
}

# json AUSDRUCK – wertet einen Python-Ausdruck über die JSON-Antwort d von stdin aus
json() { python3 -c 'import json, sys; d = json.load(sys.stdin); print(eval(sys.argv[1]))' "$1"; }

# expect BESCHREIBUNG ERWARTET BEKOMMEN
expect() {
	if [ "$2" != "$3" ]; then
		echo "FEHLER: $1: erwartet „$2“, bekommen „$3“" >&2
		exit 1
	fi
	echo "ok: $1"
}

# new_family KONTO NAME – legt eine Familie an und gibt ihre ID aus
new_family() { api "$1" POST /families "{\"name\":\"$2\"}" | json 'd["id"]'; }

# new_user KONTO
new_user() { OC_PASS=$(password "$1") $OCC user:add --password-from-env "$1" >/dev/null; }

# Offene Artikel als „Name Menge“, sortiert
open_items() { api "$1" GET "/families/$2/shopping" | json '", ".join(sorted((i["name"] + " " + (i["display"]["quantity"] or "")).strip() for i in d["items"] if not i["done"]))'; }

# new_recipe KONTO NAME ZUTATEN(JSON-Liste) – legt ein Rezept im Kochbuch-Ordner an
new_recipe() {
	local dav="$NC_URL/remote.php/dav/files/$1" auth
	auth="$1:$(password "$1")"
	curl -sS -o /dev/null -u "$auth" -X MKCOL "$dav/Rezepte"
	curl -sS -o /dev/null -u "$auth" -X MKCOL "$dav/Rezepte/$2"
	curl -fsS -u "$auth" -X PUT "$dav/Rezepte/$2/recipe.json" -d "{\"name\":\"$2\",\"recipeIngredient\":$3}"
}

# recipe_id KONTO FAMILIE NAME
recipe_id() { api "$1" GET "/families/$2/cookbook/search?q=$3" | json 'd[0]["id"]'; }
