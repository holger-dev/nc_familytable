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

Wie bei familybudget-nc: unter https://github.com/holger-dev/nc_familytable/settings/environments ein Environment `release` anlegen und dort drei Secrets eintragen (Repository-Secrets unter Settings → Secrets and variables → Actions gehen auch):

- `APP_PRIVATE_KEY`: Inhalt von `familytable.key` (`pbcopy < ~/.nextcloud/certificates/familytable.key`)
- `APP_PUBLIC_CRT`: Inhalt von `familytable.crt` (`pbcopy < ~/.nextcloud/certificates/familytable.crt`)
- `APPSTORE_TOKEN`: Token von https://apps.nextcloud.com/account/token

## Jede Version: Release auf GitHub veröffentlichen

1. `<version>` in `appinfo/info.xml` erhöhen und in `CHANGELOG.md` einen Abschnitt `## <Version> – <Datum>` schreiben, mergen.
2. Auf https://github.com/holger-dev/nc_familytable/releases/new eine Release mit Tag `v<Version>` (z. B. `v0.7.0`) auf `main` anlegen und veröffentlichen. Den Text kannst du aus dem CHANGELOG übernehmen.
3. Der Workflow „Build and publish app release“ läuft los: Er prüft Tag, CHANGELOG, Secrets und info.xml, signiert den Code (`appinfo/signature.json`), baut `familytable-v<Version>.tar.gz`, hängt es an die Release und lädt es in den App Store. Nach ein paar Minuten ist die Version dort.

Eine Release mit „Set as a pre-release“ geht als Nightly in den App Store.

## Lokal bauen

```sh
make dist   # build/familytable-<Version>.tar.gz
make sign   # zusätzlich die Archiv-Signatur mit ~/.nextcloud/certificates/familytable.key
```
