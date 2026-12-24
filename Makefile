# Release-Archiv für custom_apps/ bzw. den Nextcloud App Store
app_name := familytable
version := $(shell sed -n 's:.*<version>\(.*\)</version>.*:\1:p' appinfo/info.xml)
build := build
archive := $(build)/$(app_name)-$(version).tar.gz
# Privater Schlüssel des App-Store-Zertifikats (nie ins Repo!)
key ?= $(HOME)/.nextcloud/certificates/$(app_name).key

.PHONY: dist sign appstore test lint clean

# Nur was zur laufenden App gehört: kein docker/, tests/, vendor/, screenshots/
dist: clean
	mkdir -p $(build)/stage/$(app_name)
	cp -r appinfo lib l10n templates js css img CHANGELOG.md README.md LICENSE $(build)/stage/$(app_name)/
	tar --owner=0 --group=0 --sort=name -czf $(archive) -C $(build)/stage $(app_name)
	@echo "Erstellt: $(archive)"

# Signatur für den App Store (wird beim Hochladen der Release angegeben)
sign: dist
	openssl dgst -sha512 -sign $(key) $(archive) | openssl base64 -A > $(archive).sig
	@echo "Signatur: $(archive).sig"

# Für den Release-Workflow: Code-Signatur (appinfo/signature.json) mit occ, dann Archiv.
# Erwartet die Umgebungsvariablen app_private_key und app_public_crt und den Pfad zu occ.
occ ?= ../../occ
appstore_dir := $(build)/artifacts/appstore
appstore: clean
	@test -n "$$app_private_key" || { echo "app_private_key fehlt"; exit 1; }
	@test -n "$$app_public_crt" || { echo "app_public_crt fehlt"; exit 1; }
	mkdir -p $(build)/sign/$(app_name) $(appstore_dir) $(build)/cert
	cp -r appinfo lib l10n templates js css img CHANGELOG.md README.md LICENSE $(build)/sign/$(app_name)/
	@printf '%s\n' "$$app_private_key" > $(build)/cert/$(app_name).key
	@printf '%s\n' "$$app_public_crt" > $(build)/cert/$(app_name).crt
	php $(occ) integrity:sign-app --privateKey="$(CURDIR)/$(build)/cert/$(app_name).key" \
		--certificate="$(CURDIR)/$(build)/cert/$(app_name).crt" --path="$(CURDIR)/$(build)/sign/$(app_name)"
	rm -rf $(build)/cert
	tar --owner=0 --group=0 --sort=name -czf $(appstore_dir)/$(app_name).tar.gz -C $(build)/sign $(app_name)
	@echo "Erstellt: $(appstore_dir)/$(app_name).tar.gz"

test:
	vendor/bin/phpunit -c tests/phpunit.xml

lint:
	find appinfo lib templates tests -name '*.php' -print0 | xargs -0 -n1 php -l
	node --check js/main.js
	node tests/l10n.js

clean:
	rm -rf $(build)
