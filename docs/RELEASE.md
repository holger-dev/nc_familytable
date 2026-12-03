# Veröffentlichen im Nextcloud App Store

Der App Store nimmt nur Archive an, die mit einem von Nextcloud signierten Zertifikat unterschrieben sind. Das Zertifikat gehört zur App-ID `familytable` und wird **einmal** eingerichtet. Danach reicht für jede neue Version ein Git-Tag.

## Einmalig: Zertifikat und Registrierung

Diese Schritte brauchen deine Konten (GitHub, apps.nextcloud.com) und deinen privaten Schlüssel. Sie laufen auf deinem Mac.

### 1. Schlüssel und Zertifikatsanfrage erzeugen

```sh
mkdir -p ~/.nextcloud/certificates && cd ~/.nextcloud/certificates
openssl req -nodes -newkey rsa:4096 -keyout familytable.key -out familytable.csr -subj "/CN=familytable"
chmod 600 familytable.key
```

`familytable.key` ist geheim: nie ins Repo, nie weitergeben. Leg eine Sicherung davon an (z. B. im Passwortmanager). Ohne den Schlüssel kannst du keine Updates mehr veröffentlichen.

### 2. Zertifikat bei Nextcloud beantragen

1. In deinem GitHub-Profil die E-Mail-Adresse öffentlich anzeigen (Settings → Public profile → Public email). Nextcloud verlangt das.
2. https://github.com/nextcloud/app-certificate-requests forken.
3. Im Fork die Datei `familytable/familytable.csr` mit dem Inhalt deiner `familytable.csr` anlegen.
   Mit Git:
   ```sh
   git clone https://github.com/<dein-login>/app-certificate-requests
   cd app-certificate-requests
   mkdir familytable && cp ~/.nextcloud/certificates/familytable.csr familytable/
   git add familytable/familytable.csr
   git commit -s -m "Add familytable CSR"
   git push
   ```
   Wichtig ist `-s`: Nextcloud verlangt die DCO-Zeile `Signed-off-by: Dein Name <deine@mail>`, und zwar von dir selbst, nicht von einem KI-Werkzeug. Im GitHub-Webeditor schreibst du die Zeile ans Ende der Commit-Beschreibung.
4. Pull Request an `nextcloud/app-certificate-requests` öffnen. Die PR-Vorlage komplett stehen lassen und ausfüllen:
   - Link zur App: https://github.com/holger-dev/nc_familytable
   - Haken bei der DCO-Zeile setzen.
   - Haken bei „partly or fully generated using AI“ und „I have read … AI Contribution Policy“ (die App wurde mit KI-Hilfe gebaut).
5. Warten, bis alle Checks grün sind und Nextcloud `familytable/familytable.crt` in dein Verzeichnis legt (kann ein paar Tage dauern). Den Inhalt als `~/.nextcloud/certificates/familytable.crt` speichern, ohne Leerzeilen am Anfang und Ende.

### 3. App im App Store registrieren

1. Bei https://apps.nextcloud.com mit GitHub anmelden.
2. https://apps.nextcloud.com/developer/apps/new öffnen.
3. **Certificate:** Inhalt von `familytable.crt` einfügen.
4. **Signature:** Ausgabe von
   ```sh
   echo -n "familytable" | openssl dgst -sha512 -sign ~/.nextcloud/certificates/familytable.key | openssl base64
   ```

### 4. GitHub-Secrets für den Release-Workflow

Unter https://github.com/holger-dev/nc_familytable/settings/secrets/actions zwei Repository-Secrets anlegen:

- `APP_PRIVATE_KEY`: der komplette Inhalt von `familytable.key`. Auf dem Mac in die Zwischenablage:
  ```sh
  pbcopy < ~/.nextcloud/certificates/familytable.key
  ```
- `APPSTORE_TOKEN` (optional, dann lädt der Workflow die Version selbst hoch): Token von https://apps.nextcloud.com/account/token.

## Jede Version

1. `<version>` in `appinfo/info.xml` erhöhen und in `CHANGELOG.md` einen Abschnitt `## <Version> – <Datum>` schreiben.
2. Mergen, dann taggen und pushen:
   ```sh
   git checkout main && git pull
   git tag v0.7.0 && git push origin v0.7.0
   ```
3. Der Workflow „Release“ prüft Tag, CHANGELOG und info.xml, baut `familytable-<Version>.tar.gz`, signiert es, hängt beides an eine GitHub-Release und lädt es mit `APPSTORE_TOKEN` in den App Store.

Ohne `APPSTORE_TOKEN`: Auf https://apps.nextcloud.com/developer/apps/releases/new den Download-Link des Archivs aus der GitHub-Release und den Inhalt der `.sig`-Datei eintragen.

## Lokal bauen

```sh
make dist   # build/familytable-<Version>.tar.gz
make sign   # zusätzlich die Signatur mit ~/.nextcloud/certificates/familytable.key
```
