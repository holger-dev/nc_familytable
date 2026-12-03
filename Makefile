# Release-Archiv für custom_apps/ bzw. den Nextcloud App Store
app_name := familytable
version := $(shell sed -n 's:.*<version>\(.*\)</version>.*:\1:p' appinfo/info.xml)
build := build
archive := $(build)/$(app_name)-$(version).tar.gz
# Privater Schlüssel des App-Store-Zertifikats (nie ins Repo!)
key ?= $(HOME)/.nextcloud/certificates/$(app_name).key

.PHONY: dist sign test lint clean

# Nur was zur laufenden App gehört: kein docker/, tests/, vendor/, screenshots/
dist: clean
	mkdir -p $(build)/stage/$(app_name)
	cp -r appinfo lib templates js css img CHANGELOG.md README.md LICENSE $(build)/stage/$(app_name)/
	tar --owner=0 --group=0 --sort=name -czf $(archive) -C $(build)/stage $(app_name)
	@echo "Erstellt: $(archive)"

# Signatur für den App Store (wird beim Hochladen der Release angegeben)
sign: dist
	openssl dgst -sha512 -sign $(key) $(archive) | openssl base64 -A > $(archive).sig
	@echo "Signatur: $(archive).sig"

test:
	vendor/bin/phpunit -c tests/phpunit.xml

lint:
	find appinfo lib templates tests -name '*.php' -print0 | xargs -0 -n1 php -l
	node --check js/main.js

clean:
	rm -rf $(build)
