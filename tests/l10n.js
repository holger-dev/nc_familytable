#!/usr/bin/env node
/**
 * Prüft die Übersetzungen in l10n/ gegen die Texte im Code.
 *
 *   node tests/l10n.js          prüfen (fehlende/überflüssige Texte, Platzhalter, .js passt zu .json)
 *   node tests/l10n.js --write  l10n/*.js aus l10n/*.json neu erzeugen
 *
 * Quelltexte sind deutsch. de.json und de_DE.json sind absichtlich leer: Ohne die Dateien
 * hielte Nextcloud Deutsch für nicht verfügbar und zeigte die englische Übersetzung.
 */
'use strict'
const fs = require('fs')
const path = require('path')

const APP = 'familytable'
const root = path.join(__dirname, '..')
const read = (f) => fs.readFileSync(path.join(root, f), 'utf8')
const LIT = "'((?:[^'\\\\]|\\\\.)*)'"
const unquote = (s) => s.replace(/\\(['\\])/g, '$1')
const keys = new Set()
const collect = (src, re) => { for (const m of src.matchAll(re)) keys.add(unquote(m[1])) }

// Oberfläche: t('…') und n('…', '…')
const js = read('js/main.js')
collect(js, new RegExp('(?<![\\w.])t\\(' + LIT, 'g'))
for (const m of js.matchAll(new RegExp('(?<![\\w.])n\\(' + LIT + ',\\s*' + LIT, 'g'))) {
	keys.add('_' + unquote(m[1]) + '_::_' + unquote(m[2]) + '_')
}

// Server: $l->t('…') und die Meldungen aus WeekHelper (werden beim Weiterreichen übersetzt)
const php = (dir) => fs.readdirSync(path.join(root, dir), { withFileTypes: true })
	.flatMap(e => e.isDirectory() ? php(dir + '/' + e.name) : e.name.endsWith('.php') ? [dir + '/' + e.name] : [])
for (const f of [...php('lib'), ...php('templates')]) collect(read(f), new RegExp('\\bl->t\\(' + LIT, 'g'))
collect(read('lib/Service/WeekHelper.php'), new RegExp('InvalidArgumentException\\(' + LIT, 'g'))

// Feste Werte, die über Variablen übersetzt werden: Wochentage, Mahlzeiten, Hauptliste, Kategorien
const constant = (file, name) => read(file).match(new RegExp('const ' + name + ' = (\\[[\\s\\S]*?\\]|\'[^\']*\');'))[1]
for (const [file, name] of [
	['lib/Service/PlanService.php', 'WEEKDAYS'],
	['lib/Service/PlanService.php', 'WEEKDAYS_SHORT'],
	['lib/Service/FamilyService.php', 'DEFAULT_MEALS'],
	['lib/Service/ListService.php', 'MAIN_NAME'],
]) collect(constant(file, name), new RegExp(LIT, 'g'))
const categories = read('lib/Service/Catalog.php').match(/const CATEGORIES = \[([\s\S]*?)\n\t\];/)[1]
collect(categories, new RegExp('=> \\[' + LIT, 'g'))

// Einheiten: gespeichert wird deutsch, angezeigt übersetzt mit Einzahl/Mehrzahl
for (const m of js.match(/const UNITS = \[(.*)\]/)[1].matchAll(new RegExp(LIT, 'g'))) keys.add('_' + m[1] + '_::_' + m[1] + '_')

const render = (d) => 'OC.L10N.register(\n    "' + APP + '",\n'
	+ JSON.stringify(d.translations, null, 4).replace(/\n/g, '\n    ').replace(/^/, '    ')
	+ ',\n"' + d.pluralForm + '");\n'
const placeholders = (s) => (s.match(/{\w+}|%n|%s/g) || []).sort().join(' ')

const errors = []
for (const file of fs.readdirSync(path.join(root, 'l10n')).filter(f => f.endsWith('.json')).sort()) {
	const lang = file.slice(0, -5)
	const data = JSON.parse(read('l10n/' + file))
	const jsFile = 'l10n/' + lang + '.js'
	if (process.argv.includes('--write')) fs.writeFileSync(path.join(root, jsFile), render(data))
	if (!fs.existsSync(path.join(root, jsFile)) || read(jsFile) !== render(data)) errors.push(jsFile + ' passt nicht zu ' + file + ' (node tests/l10n.js --write)')
	if (lang === 'de' || lang === 'de_DE') continue
	for (const k of keys) if (!(k in data.translations)) errors.push(lang + ': fehlt: ' + k)
	for (const [k, v] of Object.entries(data.translations)) {
		if (!keys.has(k)) errors.push(lang + ': überflüssig: ' + k)
		const plural = k.match(/^_([\s\S]*)_::_([\s\S]*)_$/)
		if (plural ? !Array.isArray(v) || v.length !== 2 : typeof v !== 'string' || !v) { errors.push(lang + ': falsche Form: ' + k); continue }
		const pairs = plural ? [[plural[1], v[0]], [plural[2], v[1]]] : [[k, v]]
		for (const [a, b] of pairs) if (placeholders(a) !== placeholders(b)) errors.push(lang + ': Platzhalter: ' + k)
	}
}
if (process.argv.includes('--keys')) console.log([...keys].join('\n'))
else if (errors.length) { console.error(errors.join('\n')); process.exit(1) } else console.log('Übersetzungen vollständig (' + keys.size + ' Texte)')
