# Release-Archiv für custom_apps/ bzw. den Nextcloud App Store
app_name := familytable
version := $(shell sed -n 's:.*<version>\(.*\)</version>.*:\1:p' appinfo/info.xml)
build := build
archive := $(build)/$(app_name)-$(version).tar.gz

.PHONY: dist test lint clean

dist:
	mkdir -p $(build)/stage/$(app_name)
	rsync -a --delete appinfo lib templates js css img CHANGELOG.md README.md LICENSE $(build)/stage/$(app_name)/ 2>/dev/null || \
		cp -r appinfo lib templates js css img CHANGELOG.md README.md $(build)/stage/$(app_name)/
	tar -czf $(archive) -C $(build)/stage $(app_name)
	@echo "Erstellt: $(archive)"

test:
	vendor/bin/phpunit -c tests/phpunit.xml

lint:
	find appinfo lib templates tests -name '*.php' -print0 | xargs -0 -n1 php -l
	node --check js/main.js && node --check js/display.js

clean:
	rm -rf $(build)
