#!/usr/bin/env bash
# Lokale Familytable-Testumgebung (Docker). Hilfe: ./dev.sh help
set -euo pipefail
cd "$(dirname "$0")"

export NC_VERSION="${NC_VERSION:-31}"
export NC_PORT="${NC_PORT:-8080}"
export DEMO_PASSWORD="${DEMO_PASSWORD:-demo}"

dc() { docker compose "$@"; }
occ() { dc exec -T -u www-data app php occ "$@"; }

# uid | Anzeigename | Gruppen (kommagetrennt)
USERS=(
  "mama|Anna Muster|familie-muster,grosseltern"
  "papa|Jonas Muster|familie-muster"
  "lena|Lena Muster (12)|familie-muster"
  "max|Max Muster (8)|familie-muster"
  "oma|Gisela Muster|grosseltern"
  "opa|Heinz Muster|grosseltern"
)

wait_ready() {
  echo "• Warte auf Nextcloud …"
  for _ in $(seq 1 180); do
    if dc exec -T app sh -c "curl -fs http://localhost/status.php | grep -q '\"installed\":true'" 2>/dev/null; then
      return 0
    fi
    sleep 2
  done
  echo "Nextcloud ist nicht hochgekommen – siehe ./dev.sh logs" >&2
  exit 1
}

install_cookbook() {
  if occ app:list --output=json | grep -q '"cookbook"'; then
    occ app:enable cookbook >/dev/null
    return
  fi
  echo "• Installiere Cookbook aus dem App Store …"
  if ! occ app:install cookbook; then
    echo "! Cookbook konnte nicht aus dem App Store installiert werden (kein Internet?)." >&2
    echo "  Familytable liest die Rezepte trotzdem direkt aus /Rezepte; nur die Cookbook-Oberfläche fehlt." >&2
  fi
}

cmd_up() {
  dc up -d
  wait_ready
  occ config:system:set skeletondirectory --value="" >/dev/null
  occ config:system:set default_language --value=de >/dev/null
  occ config:system:set default_locale --value=de_DE >/dev/null
  occ config:system:set default_phone_region --value=DE >/dev/null
  occ config:system:set debug --value=true --type=boolean >/dev/null
  occ config:system:set overwrite.cli.url --value="http://localhost:$NC_PORT" >/dev/null
  occ background:cron >/dev/null || true
  # Einfache Demo-Passwörter erlauben
  occ app:disable password_policy >/dev/null 2>&1 || true
  install_cookbook
  if ! occ app:enable familytable; then
    echo "! familytable konnte nicht aktiviert werden (App-Code im Repo-Wurzelverzeichnis bzw. APP_DIR?)" >&2
  fi
  echo
  echo "Nextcloud $NC_VERSION läuft: http://localhost:$NC_PORT  (admin / admin)"
}

cmd_users() {
  echo "• Demo-Gruppen und -Nutzer …"
  for g in familie-muster grosseltern; do
    occ group:add "$g" >/dev/null 2>&1 || true
  done
  occ group:add --display-name "Familie Muster" familie-muster >/dev/null 2>&1 || true
  for entry in "${USERS[@]}"; do
    IFS='|' read -r uid name groups <<<"$entry"
    if ! occ user:info "$uid" >/dev/null 2>&1; then
      dc exec -T -u www-data -e OC_PASS="$DEMO_PASSWORD" app php occ user:add --password-from-env --display-name "$name" "$uid" >/dev/null
    fi
    occ user:setting "$uid" core lang de
    occ user:setting "$uid" core locale de_DE
    IFS=',' read -ra gs <<<"$groups"
    for g in "${gs[@]}"; do
      occ group:adduser "$g" "$uid" >/dev/null 2>&1 || true
    done
  done
}

cmd_seed() {
  cmd_up
  cmd_users
  echo "• Erzeuge Rezepte im Kochbuch von mama …"
  dc run --rm seed recipes mama
  occ files:scan --path="/mama/files/Rezepte" >/dev/null
  for entry in "${USERS[@]}"; do
    uid="${entry%%|*}"
    occ user:setting "$uid" cookbook folder "/Rezepte"
  done
  dc run --rm seed demo
  cat <<EOF

Fertig! http://localhost:$NC_PORT
  Eltern:  mama, papa      Kinder: lena, max      Großeltern: oma, opa
  Passwort für alle: $DEMO_PASSWORD     Admin: admin / admin
EOF
}

case "${1:-help}" in
  up) cmd_up ;;
  seed) cmd_seed ;;
  users) cmd_up; cmd_users ;;
  recipes) dc run --rm seed recipes "${2:-mama}"; occ files:scan --path="/${2:-mama}/files/Rezepte" ;;
  down) dc down ;;
  reset) dc down -v; echo "Alle Daten gelöscht. Neu aufsetzen mit ./dev.sh seed" ;;
  logs) dc logs -f app ;;
  occ) shift; dc exec -u www-data app php occ "$@" ;;
  shell) dc exec -u www-data app bash ;;
  *)
    cat <<EOF
Familytable – lokale Testumgebung

  ./dev.sh up        Nextcloud starten, Cookbook installieren, familytable aktivieren
  ./dev.sh seed      wie up + Demo-Nutzer, ~500 Rezepte, Familien, Wochenplan, Einkaufsliste
  ./dev.sh down      stoppen (Daten bleiben)
  ./dev.sh reset     stoppen und ALLE Daten löschen
  ./dev.sh occ …     occ-Befehl ausführen, z. B. ./dev.sh occ app:list
  ./dev.sh logs      Nextcloud-Log verfolgen
  ./dev.sh shell     Shell im Nextcloud-Container

Variablen: NC_VERSION=29…33 (Standard 31), NC_PORT (8080), DEMO_PASSWORD (demo),
           APP_DIR (Pfad zur App, Standard: Repo-Wurzel), NC_EXTRA_DOMAIN (z. B. LAN-IP fürs iPhone)
EOF
    ;;
esac
