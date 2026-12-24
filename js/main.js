/**
 * Familytable – Oberfläche in reinem JavaScript ohne Build-Schritt.
 * Spricht dieselbe JSON-API wie die iOS-App (siehe docs/API.md).
 */
(function () {
	'use strict'

	const APP = 'familytable'
	const POLL_MS = 30000
	const WEEKDAYS = ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag']

	/** Einheiten, wie der Server sie speichert (deutsch); angezeigt wird die Übersetzung */
	const UNITS = ['EL', 'TL', 'Msp', 'Prise', 'Stück', 'Becher', 'Dose', 'Pck.', 'Bund', 'Zehe', 'Scheibe', 'Tasse', 'Glas', 'Handvoll', 'Flasche', 'Würfel', 'Kopf', 'Stange', 'Zweig', 'Blatt', 'Tropfen', 'Schuss', 'Netz', 'Tüte', 'Kiste', 'Rolle']
	/** Italienische und englische Einheiten in der Schnelleingabe (siehe lib/Service/Units.php) */
	const FOREIGN_UNITS = 'tablespoons|confezione|confezioni|cucchiaini|cucchiaino|scatoletta|scatolette|tablespoon|barattoli|barattolo|bottiglia|bottiglie|cucchiaio|pacchetti|pacchetto|sacchetti|sacchetto|teaspoons|cassetta|cassette|cucchiai|handfuls|manciata|manciate|mazzetti|mazzetto|packages|pizzichi|spicchio|teaspoon|bottles|bunches|bustina|bustine|cubetti|cubetto|fettina|fettine|handful|lattina|lattine|package|packets|pinches|pizzico|pounds?|rametti|rametto|scatola|scatole|spicchi|vasetti|vasetto|bottle|cloves|crates|dashes|foglia|foglie|goccia|goccio|grammi|leaves|liters|litres|pacchi|packet|pieces|retina|retine|rotoli|rotolo|slices|splash|sprigs|stalks|sticks|bunch|busta|buste|cassa|casse|cespi|cespo|clove|crate|cubes|cucch|drops|fetta|fette|gambi|gambo|gocce|gocci|grams|heads|litri|litro|mazzi|mazzo|pacco|packs|pezzi|pezzo|piece|pinch|rolls|slice|sprig|stalk|stick|tazza|tazze|tbsps|testa|teste|bags|bott|cans|conf|cube|cups|dash|drop|head|jars|lbs?|leaf|nets|pack|pkgs|pots|rete|reti|roll|tbsp|tins|tsps|tubs|bag|can|cup|jar|net|pcs|pot|tin|tsp|tub|oz|pc|pz'
	const QUICK = new RegExp('^\\s*(\\d+(?:[.,]\\d+)?|\\d+\\/\\d+|[½¼¾])\\s*(kg|g|mg|l|ml|cl|dl|stk\\.?|stück|pck\\.?|dose|dosen|becher|bund|flasche|flaschen|glas|tüte|kiste|el|tl|x|' + FOREIGN_UNITS + ')?\\.?\\s+(.+)$', 'i')

	const state = {
		me: null,
		families: [],
		familyId: null,
		family: null,
		tab: 'plan',
		week: null,
		plan: null,
		shopping: null,
		shoppingList: null, // gewählte Einkaufsliste (Zahl, 0 = Hauptliste) oder null = alle
		groups: [],
		showDone: false,
		showPast: false, // vergangene Tage der laufenden Woche zeigen
		openForm: null, // z. B. 'propose:2026-12-07:1', 'edit:12', 'partial:5', 'deadline'
		openSlot: null, // aufgeklappte Mahlzeit im Wochenplan, z. B. '2026-12-07:1'
		catalog: null, // Kategorien und Artikel (GET /catalog)
		frequent: null, // „Oft gekauft“ (GET …/shopping/suggest ohne Suchtext)
		quick: '', // Text in der Schnelleingabe
		quickResults: null,
		keepQuickFocus: false,
		editFrequent: false,
		busy: false,
		error: null,
	}

	let root = null
	let pollTimer = null

	// ---------- Übersetzung ----------
	// Quelltexte sind deutsch, Übersetzungen liegen in l10n/. Eingesetzte Werte landen immer
	// in Textknoten bzw. Attributen, deshalb hier kein HTML-Escaping durch Nextcloud.

	const RAW = { escape: false, sanitize: false }

	function fill(text, vars) {
		return vars ? text.replace(/{(\w+)}/g, (m, k) => (vars[k] === undefined ? m : String(vars[k]))) : text
	}

	/** Übersetzen, Platzhalter als {name} */
	function t(text, vars) {
		return fill(typeof window.t === 'function' ? window.t(APP, text, undefined, undefined, RAW) : text, vars)
	}

	/** Übersetzen mit Einzahl/Mehrzahl, %n = Anzahl */
	function n(one, many, count, vars) {
		const text = typeof window.n === 'function'
			? window.n(APP, one, many, count, undefined, RAW)
			: (count === 1 ? one : many)
		return fill(text.replace(/%n/g, String(count)), vars)
	}

	/** Sprache der Oberfläche, wie der Server sie für diese App gewählt hat (siehe templates/main.php) */
	function locale() {
		const lang = (root && root.lang) || 'de'
		return lang === 'en' ? 'en-GB' : lang
	}

	// ---------- Hilfen ----------

	function store(key, value) {
		try {
			if (value === undefined) return window.localStorage.getItem(APP + ':' + key)
			if (value === null) window.localStorage.removeItem(APP + ':' + key)
			else window.localStorage.setItem(APP + ':' + key, String(value))
		} catch (e) { /* privater Modus */ }
		return null
	}

	function baseUrl() {
		if (window.OC && typeof window.OC.generateUrl === 'function') {
			return window.OC.generateUrl('/apps/' + APP + '/api/v1')
		}
		return (window.OC && window.OC.webroot ? window.OC.webroot : '') + '/index.php/apps/' + APP + '/api/v1'
	}

	function requestToken() {
		return (window.OC && window.OC.requestToken) || document.head.dataset.requesttoken || ''
	}

	async function api(method, path, body) {
		const opts = {
			method,
			headers: { requesttoken: requestToken(), Accept: 'application/json' },
			credentials: 'same-origin',
		}
		if (body !== undefined) {
			opts.headers['Content-Type'] = 'application/json'
			opts.body = JSON.stringify(body)
		}
		const res = await fetch(baseUrl() + path, opts)
		let data = null
		try { data = await res.json() } catch (e) { data = null }
		if (!res.ok) {
			const msg = (data && (data.error || data.message)) || t('Fehler {status}', { status: res.status })
			const err = new Error(msg)
			err.status = res.status
			throw err
		}
		return data
	}

	function fam() { return '/families/' + state.familyId }

	function h(tag, attrs, ...children) {
		const el = document.createElement(tag)
		if (attrs) {
			for (const [k, v] of Object.entries(attrs)) {
				if (v === null || v === undefined || v === false) continue
				if (k === 'class') el.className = v
				else if (k.startsWith('on') && typeof v === 'function') el.addEventListener(k.slice(2), v)
				else if (k === 'value') el.value = v
				else if (k === 'checked') el.checked = !!v
				else el.setAttribute(k, v === true ? '' : v)
			}
		}
		for (const c of children.flat(Infinity)) {
			if (c === null || c === undefined || c === false) continue
			el.appendChild(c instanceof Node ? c : document.createTextNode(String(c)))
		}
		return el
	}

	function parseDate(ymd) {
		const [y, m, d] = ymd.split('-').map(Number)
		return new Date(y, m - 1, d)
	}

	function dm(ymd) {
		return new Intl.DateTimeFormat(locale(), { day: '2-digit', month: '2-digit' }).format(parseDate(ymd))
	}

	/** ISO-Zeitpunkt in Familien-Zeitzone als „Fr 04.12., 18:00“ */
	function when(iso) {
		if (!iso) return ''
		const d = new Date(iso)
		const tz = state.family ? state.family.timezone : undefined
		try {
			const part = (opts) => new Intl.DateTimeFormat(locale(), Object.assign({ timeZone: tz }, opts)).format(d)
			return part({ weekday: 'short' }).replace('.', '') + ' ' + part({ day: '2-digit', month: '2-digit' }) + ', ' + part({ hour: '2-digit', minute: '2-digit', hourCycle: 'h23' })
		} catch (e) {
			return d.toLocaleString(locale())
		}
	}

	/** ISO-Zeitpunkt als Wert für <input type="datetime-local"> in Familien-Zeitzone */
	function toLocalInput(iso) {
		const d = iso ? new Date(iso) : new Date(Date.now() + 2 * 86400000)
		const tz = state.family ? state.family.timezone : undefined
		try {
			const p = Object.fromEntries(new Intl.DateTimeFormat('en-CA', { timeZone: tz, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).formatToParts(d).map(x => [x.type, x.value]))
			return p.year + '-' + p.month + '-' + p.day + 'T' + p.hour + ':' + p.minute
		} catch (e) {
			return d.toISOString().slice(0, 16)
		}
	}

	function num(n) {
		if (n === null || n === undefined) return ''
		const s = String(Math.round(n * 1000) / 1000)
		return locale().startsWith('en') ? s : s.replace('.', ',')
	}

	/** Menge mit Einheit in der Schreibweise der Sprache (display vom Server ist immer deutsch) */
	function amount(count, unit) {
		return (num(Math.round(count * 100) / 100) + ' ' + unitLabel(unit, count)).trim()
	}

	/** Einheit in der Sprache der Oberfläche; Unbekanntes bleibt, wie es ist */
	function unitLabel(unit, count) {
		return UNITS.includes(unit) ? n(unit, unit, count) : (unit || '')
	}

	function toast(msg, isError) {
		if (window.OCP && window.OCP.Toast) {
			if (isError) window.OCP.Toast.error(msg)
			else window.OCP.Toast.success(msg)
			return
		}
		state.error = isError ? msg : null
		render()
	}

	async function act(fn, success) {
		if (state.busy) return
		state.busy = true
		try {
			await fn()
			if (success) toast(success)
		} catch (e) {
			toast(e.message || t('Unbekannter Fehler'), true)
		} finally {
			state.busy = false
		}
	}

	function isTyping() {
		const a = document.activeElement
		return !!(a && root && root.contains(a) && (a.tagName === 'INPUT' || a.tagName === 'TEXTAREA' || a.tagName === 'SELECT'))
	}

	// ---------- Laden ----------

	async function loadAll() {
		state.me = state.me || await api('GET', '/me')
		state.families = await api('GET', '/families')
		if (state.families.length === 0) {
			state.familyId = null
			state.family = null
			state.groups = await api('GET', '/groups')
			return
		}
		const saved = Number(store('family'))
		if (!state.families.some(f => f.id === state.familyId)) {
			state.familyId = state.families.some(f => f.id === saved) ? saved : state.families[0].id
		}
		await loadFamily()
	}

	async function loadFamily() {
		const savedList = store('list:' + state.familyId)
		state.shoppingList = savedList === null || savedList === '' ? null : Number(savedList)
		state.family = await api('GET', fam())
		await loadTab()
	}

	async function loadTab() {
		if (state.tab === 'plan') {
			state.plan = await api('GET', fam() + '/plan' + (state.week ? '?week=' + encodeURIComponent(state.week) : ''))
			state.week = state.plan.week
		} else if (state.tab === 'shopping') {
			if (!state.catalog) state.catalog = await api('GET', '/catalog')
			const [shopping, frequent] = await Promise.all([
				api('GET', fam() + '/shopping' + (state.shoppingList !== null ? '?list=' + state.shoppingList : '')).catch(e => {
					// Liste gelöscht? Dann wieder alle zeigen
					if (state.shoppingList === null) throw e
					state.shoppingList = null
					return api('GET', fam() + '/shopping')
				}),
				api('GET', fam() + '/shopping/suggest?limit=24'),
			])
			state.shopping = shopping
			state.frequent = frequent
			state.family.counts = state.shopping.counts
		} else if (state.tab === 'settings') {
			if (!state.catalog) state.catalog = await api('GET', '/catalog')
			const [groups, lists, groceries] = await Promise.all([
				api('GET', '/groups'),
				api('GET', fam() + '/shopping/lists'),
				api('GET', fam() + '/groceries/lists').catch(() => ({ available: false, lists: [] })),
			])
			state.groups = groups
			state.listAdmin = lists
			state.groceries = groceries
		}
		if (state.tab !== 'shopping') {
			const f = state.families.find(x => x.id === state.familyId)
			if (f) state.family.counts = f.counts
		}
	}

	async function refresh() {
		await loadTab()
		render()
	}

	async function poll() {
		if (document.hidden || isTyping() || state.openForm || state.busy || !state.familyId) return
		try {
			state.families = await api('GET', '/families')
			const f = state.families.find(x => x.id === state.familyId)
			if (f && state.family) state.family.counts = f.counts
			await loadTab()
			if (!isTyping() && !state.openForm) render()
		} catch (e) { /* still weiter versuchen */ }
	}

	// ---------- Rendering ----------

	function render() {
		const scroll = root.scrollTop
		root.innerHTML = ''
		root.appendChild(state.familyId ? renderApp() : renderSetup())
		root.scrollTop = scroll
		const focus = root.querySelector('[data-autofocus]')
		if (focus) focus.focus()
	}

	function renderSetup() {
		return h('div', { class: 'ft-setup' },
			h('h2', null, t('Willkommen beim Familytable')),
			h('p', null, t('Lege eure Familie an. Wer sie anlegt, wird automatisch Elternteil und kann danach weitere Nextcloud-Konten (z. B. die Kinder) als Mitglieder hinzufügen.')),
			renderCreateFamily(true),
			state.error ? h('p', { class: 'ft-error' }, state.error) : null,
		)
	}

	/** Neue Familie: nur mit Namen oder aus einer Nextcloud-Gruppe (deren Mitglieder werden übernommen) */
	function renderCreateFamily(primary) {
		const groups = state.groups || []
		const name = h('input', { type: 'text', class: 'ft-input', maxlength: '128', placeholder: t('z. B. Familie Muster'), 'aria-label': t('Name der neuen Familie') })
		const created = async (f) => {
			state.familyId = f.id
			store('family', f.id)
			state.tab = 'plan'
			state.week = null
			await loadAll()
			render()
		}
		return h('div', { class: 'ft-create' },
			h('form', {
				class: 'ft-form',
				onsubmit: (e) => {
					e.preventDefault()
					if (!name.value.trim()) return
					act(async () => created(await api('POST', '/families', { name: name.value.trim() })), t('Familie angelegt'))
				},
			}, h('div', { class: 'ft-row' }, name, h('button', { class: 'ft-btn' + (primary ? ' primary' : ''), type: 'submit' }, t('Familie anlegen')))),
			groups.length ? h('div', { class: 'ft-groups' },
				h('p', { class: 'ft-hint' }, t('Oder aus einer Nextcloud-Gruppe anlegen, dann sind alle Gruppenmitglieder gleich dabei:')),
				groups.map(g => h('button', {
					class: 'ft-btn small',
					onclick: () => act(async () => created(await api('POST', '/families', { groupId: g.id })), t('Familie angelegt')),
				}, g.displayName + ' (' + g.memberCount + ')'))) : null,
		)
	}

	function renderApp() {
		const counts = (state.family && state.family.counts) || { badge: 0 }
		return h('div', { class: 'ft-shell' },
			h('header', { class: 'ft-header' },
				state.families.length > 1
					? h('select', {
						class: 'ft-family-select',
						'aria-label': t('Familie wählen'),
						onchange: (e) => act(async () => {
							state.familyId = Number(e.target.value)
							store('family', state.familyId)
							state.week = null
							state.openForm = null
							await loadFamily()
							render()
						}),
					}, state.families.map(f => h('option', { value: f.id, selected: f.id === state.familyId ? 'selected' : null }, f.name)))
					: h('h2', { class: 'ft-family-name' }, state.family ? state.family.name : ''),
				h('nav', { class: 'ft-tabs', role: 'tablist' },
					tabButton('plan', t('Wochenplan')),
					tabButton('shopping', t('Einkauf'), counts.badge),
					tabButton('settings', t('Einstellungen')),
				),
			),
			state.error ? h('p', { class: 'ft-error' }, state.error) : null,
			h('main', { class: 'ft-main' },
				state.tab === 'plan' && state.plan ? renderPlan() : null,
				state.tab === 'shopping' && state.shopping ? renderShopping() : null,
				state.tab === 'settings' && state.family ? renderSettings() : null,
			),
		)
	}

	function tabButton(id, label, badge) {
		return h('button', {
			class: 'ft-tab' + (state.tab === id ? ' active' : ''),
			role: 'tab',
			'aria-selected': state.tab === id ? 'true' : 'false',
			onclick: () => act(async () => {
				state.tab = id
				state.openForm = null
				store('tab', id)
				await refresh()
			}),
		}, label, badge ? h('span', { class: 'ft-badge', 'aria-label': t('{count} offen', { count: badge }) }, badge) : null)
	}

	// ----- Wochenplan -----

	function renderPlan() {
		const p = state.plan
		const goWeek = (w, slide) => act(async () => { state.week = w; state.slide = slide || null; state.openForm = null; state.openSlot = null; state.showPast = false; await refresh() })
		state.goWeek = goWeek
		const slide = state.slide
		state.slide = null
		const proposals = p.days.reduce((n, d) => n + d.meals.reduce((k, m) => k + m.proposals.length, 0), 0)
		const today = p.days.find(d => d.isToday)
		// In der laufenden Woche sind vergangene Tage eingeklappt
		const past = today ? p.days.filter(d => d.date < today.date) : []
		const shown = state.showPast ? p.days : p.days.filter(d => !past.includes(d))
		// Wischen: nach links = nächste Woche, nach rechts = vorige Woche
		let sx = null, sy = null
		return h('div', {
			class: 'ft-plan',
			ontouchstart: (e) => {
				if (e.touches.length !== 1 || e.target.closest('input, textarea, select, .ft-slot-detail')) { sx = null; return }
				sx = e.touches[0].clientX; sy = e.touches[0].clientY
			},
			ontouchend: (e) => {
				if (sx === null) return
				const dx = e.changedTouches[0].clientX - sx, dy = e.changedTouches[0].clientY - sy
				sx = null
				if (Math.abs(dx) < 70 || Math.abs(dx) < Math.abs(dy) * 1.8) return
				if (dx < 0) goWeek(p.nextWeek, 'next')
				else goWeek(p.previousWeek, 'prev')
			},
		},
			h('div', { class: 'ft-weeknav' },
				h('button', { class: 'ft-btn icon', title: t('Vorige Woche (←)'), 'aria-label': t('Vorige Woche'), onclick: () => goWeek(p.previousWeek, 'prev') }, '‹'),
				h('div', { class: 'ft-weektitle' },
					h('strong', null, p.week === p.currentWeek ? t('Diese Woche') : p.week === nextWeekOf(p) ? t('Nächste Woche') : t('KW {week}', { week: p.weekNumber })),
					h('span', { class: 'ft-muted' }, ' ' + t('KW {week}', { week: p.weekNumber }) + ' · ' + dm(p.start) + '–' + dm(p.end)),
				),
				h('button', { class: 'ft-btn icon', title: t('Nächste Woche (→)'), 'aria-label': t('Nächste Woche'), onclick: () => goWeek(p.nextWeek, 'next') }, '›'),
				p.week !== p.currentWeek ? h('button', { class: 'ft-btn small', onclick: () => goWeek(p.currentWeek) }, t('Heute')) : null,
			),
			renderPhase(p, goWeek, proposals),
			renderSyncBar(p.shoppingSync),
			past.length ? h('button', {
				class: 'ft-btn ghost small ft-past-toggle',
				onclick: () => { state.showPast = !state.showPast; render() },
			}, state.showPast ? t('Vergangene Tage ausblenden') : t('{days} vorbei · anzeigen', { days: t(past[0].weekdayShort) + (past.length > 1 ? '–' + t(past[past.length - 1].weekdayShort) : '') })) : null,
			h('div', { class: 'ft-days' + (slide ? ' ft-slide-' + slide : '') }, shown.map(renderDayCard)),
		)
	}

	/** Bei der aktuellen Woche ist nextWeek die „nächste Woche“ */
	function nextWeekOf(p) {
		return p.currentWeek === p.previousWeek ? p.week : null
	}

	/**
	 * Ablauf einer Woche: 1 Abstimmen (alle, bis zum Stichtag) → 2 Festlegen (Eltern)
	 * → 3 Einkaufen (Einkaufsliste mit dem Plan abgleichen).
	 */
	function renderPhase(p, goWeek, proposals) {
		const steps = [['voting', t('Abstimmen')], ['deciding', t('Festlegen')], ['shopping', t('Einkaufen')]]
		const idx = p.phase === 'past' ? 3 : steps.findIndex(s => s[0] === p.phase)
		const st = p.stats || { slots: 0, decided: 0, undecidedWithLeader: 0 }
		const leaders = st.undecidedWithLeader
		const next = state.family && state.family.nextShopping
		let text
		const actions = []
		const leaderButton = (primary) => h('button', {
			class: 'ft-btn small' + (primary ? ' primary' : ''),
			onclick: () => act(async () => {
				const r = await api('POST', fam() + '/plan/decide-leaders', { week: p.week })
				await refresh()
				toast(r.decided ? n('%n Mahlzeit festgelegt', '%n Mahlzeiten festgelegt', r.decided) : t('Nichts zu übernehmen'))
			}),
		}, t('Spitzenreiter übernehmen ({count})', { count: leaders }))
		if (p.phase === 'voting') {
			text = '🗳️ ' + t('Alle schlagen bis {when} Gerichte vor und stimmen ab', { when: when(p.voteDeadline) }) +
				(proposals ? ' · ' + n('%n Vorschlag', '%n Vorschläge', proposals) : '') + '. ' + t('Danach legen die Eltern fest.')
			if (p.canDecide && leaders) actions.push(leaderButton(false))
		} else if (p.phase === 'deciding') {
			if (!p.canDecide) text = '✋ ' + t('Abstimmung beendet. Die Eltern legen jetzt fest, was es gibt.') + (p.canPropose ? ' ' + t('Vorschlagen kannst du weiterhin.') : '')
			else if (leaders) text = '✋ ' + n('Abstimmung beendet. Bei %n Mahlzeit steht ein Favorit fest, der noch übernommen werden muss.',
				'Abstimmung beendet. Bei %n Mahlzeiten steht ein Favorit fest, der noch übernommen werden muss.', leaders)
			else text = '✋ ' + t('Abstimmung beendet, aber noch nichts festgelegt. Tippe auf eine Mahlzeit, um festzulegen.')
			if (p.canDecide && leaders) actions.push(leaderButton(true))
		} else if (p.phase === 'shopping') {
			text = '🛒 ' + t('Der Plan steht ({decided} von {slots} Mahlzeiten festgelegt).', { decided: st.decided, slots: st.slots }) +
				(next ? ' ' + t('Nächster Einkauf: {when}', { when: when(next) }) + '.' : '')
		} else {
			text = t('Diese Woche ist vorbei.')
			if (p.week !== p.currentWeek) actions.push(h('button', { class: 'ft-btn small primary', onclick: () => goWeek(p.currentWeek) }, t('Zur aktuellen Woche')))
		}
		if (p.phase !== 'voting' && !p.canDecide && p.week === p.currentWeek) {
			actions.push(h('button', { class: 'ft-btn small', onclick: () => goWeek(p.nextWeek) }, t('Nächste Woche ›')))
		}
		return h('div', { class: 'ft-phase' },
			h('ol', { class: 'ft-steps', 'aria-label': t('Ablauf der Woche') }, steps.map(([id, label], i) => h('li', {
				class: 'ft-step' + (i < idx ? ' done' : '') + (i === idx ? ' active' : ''),
				'aria-current': i === idx ? 'step' : null,
			}, h('span', { class: 'ft-step-num' }, i < idx ? '✓' : String(i + 1)), h('span', null, label)))),
			h('div', { class: 'ft-phase-text' }, h('span', null, text), actions.length ? h('span', { class: 'ft-actions' }, actions) : null),
		)
	}

	/** Hinweis „Einkaufsliste nicht aktuell“ mit Knopf zum Abgleichen */
	function renderSyncBar(sync) {
		if (!sync || !sync.pending) return null
		const parts = []
		if (sync.newDishes) parts.push(n('%n neues Gericht', '%n neue Gerichte', sync.newDishes))
		if (sync.removedDishes) parts.push(n('%n Gericht entfällt', '%n Gerichte entfallen', sync.removedDishes))
		return h('div', { class: 'ft-sync', role: 'status' },
			h('span', null, '🔄 ' + t('Einkaufsliste nicht aktuell: {changes}.', { changes: parts.join(', ') })),
			h('button', {
				class: 'ft-btn small primary',
				onclick: () => act(async () => {
					const r = await api('POST', fam() + '/shopping/sync', {})
					await refresh()
					const msg = []
					if (r.added) msg.push(n('%n Zutaten zum Prüfen unter Einkauf', '%n Zutaten zum Prüfen unter Einkauf', r.added))
					if (r.removed) msg.push(n('%n Artikel entfernt', '%n Artikel entfernt', r.removed))
					toast(msg.length ? msg.join(', ') : t('Einkaufsliste ist aktuell'))
				}),
			}, t('Einkaufsliste aktualisieren')))
	}

	function slotId(day, meal) { return day.date + ':' + meal.index }

	/** Vorschlagen dürfen Kinder auch nach dem Stichtag (nur nicht für vergangene Tage) */
	function canPropose(day) { return day.canPropose !== undefined ? day.canPropose : state.plan.canEdit }

	/** Ein Tag als Karte, darin eine Zeile pro Mahlzeit mit klarem Status */
	function renderDayCard(day) {
		const past = state.plan.days.some(d => d.isToday) && !day.isToday && day.date < state.plan.days.find(d => d.isToday).date
		return h('section', { class: 'ft-day' + (day.isToday ? ' today' : '') + (past ? ' past' : '') + (day.isWeekend ? ' weekend' : ''), 'aria-label': t(day.weekday) + ' ' + dm(day.date) },
			h('h3', { class: 'ft-day-head' },
				h('span', null, t(day.weekday)),
				h('span', { class: 'ft-date' }, dm(day.date)),
				day.isToday ? h('span', { class: 'ft-today' }, t('Heute')) : null),
			day.meals.map(meal => {
				const open = state.openSlot === slotId(day, meal)
				return [renderMealRow(day, meal, open), open ? h('div', { class: 'ft-slot-detail' }, renderSlotDetail(day, meal)) : null]
			}),
		)
	}

	function renderMealRow(day, meal, open) {
		const p = state.plan
		const id = slotId(day, meal)
		const ds = decisionsOf(meal)
		const d = ds[0]
		const top = meal.proposals[0]
		let cls = 'ft-mrow'
		let title, sub, badge
		if (d) {
			cls += ' decided'
			title = ds.map(x => x.title).join(' + ')
			badge = h('span', { class: 'ft-badge-status decided' }, '✓ ' + t('Fest'))
			sub = shoppingHint(ds)
		} else if (top) {
			cls += ' proposed'
			const count = meal.proposals.length
			title = top.title
			badge = h('span', { class: 'ft-badge-status votes', title: n('%n Stimmen', '%n Stimmen', top.votes) }, '👍 ' + top.votes)
			sub = (count > 1 ? t('vorne von {count} Vorschlägen', { count }) : n('%n Vorschlag', '%n Vorschläge', 1)) + (meal.proposals.some(x => x.myVote) ? ' · ' + t('du hast abgestimmt') : p.canEdit ? ' · ' + t('noch nicht abgestimmt') : '')
		} else {
			cls += ' empty'
			title = t('Noch frei')
			badge = canPropose(day) ? h('span', { class: 'ft-badge-status add', 'aria-hidden': 'true' }, '+') : null
		}
		if (open) cls += ' open'
		return h('button', {
			class: cls,
			'aria-expanded': open ? 'true' : 'false',
			onclick: () => {
				state.openSlot = open ? null : id
				state.openForm = !open && !d && !top && canPropose(day) ? 'propose:' + id : null
				render()
			},
		},
		h('span', { class: 'ft-mrow-meal' }, meal.name),
		h('span', { class: 'ft-mrow-main' },
			h('span', { class: 'ft-mrow-title' }, title),
			sub ? h('span', { class: 'ft-mrow-sub' }, sub) : null),
		badge)
	}

	/** Alle festgelegten Gerichte einer Mahlzeit (ältere Server liefern nur decision) */
	function decisionsOf(meal) {
		return meal.decisions || (meal.decision ? [meal.decision] : [])
	}

	/** Kurzer Hinweis, ob die Gerichte schon auf der Einkaufsliste sind */
	function shoppingHint(ds) {
		// Ältere Server kennen nur onShoppingList (nur bei Rezepten)
		const relevant = ds.filter(d => d.shoppingSynced !== undefined || d.recipeId)
		if (!relevant.length) return null
		const recipes = ds.filter(d => d.recipeId).length
		const kind = recipes === ds.length ? '📖 ' + (recipes === 1 ? t('Rezept') : n('%n Rezept', '%n Rezepte', recipes)) : recipes ? '📖 ' + t('Rezept + Gericht ohne Rezept') : '✏️ ' + t('ohne Rezept')
		const synced = relevant.every(d => d.shoppingSynced !== undefined ? d.shoppingSynced : d.onShoppingList)
		return kind + ' · ' + (synced ? t('auf der Einkaufsliste') : t('noch nicht auf der Einkaufsliste'))
	}

	function renderSlotDetail(day, meal) {
		const p = state.plan
		const formId = 'propose:' + slotId(day, meal)
		const addId = 'add:' + slotId(day, meal)
		const ds = decisionsOf(meal)
		const undecided = meal.proposals.filter(pr => !pr.isDecided)
		return h('div', { class: 'ft-meal' },
			ds.length ? h('ul', { class: 'ft-decisions' }, ds.map(d => h('li', { class: 'ft-decision' },
				h('span', { class: 'ft-check', 'aria-hidden': 'true' }, '✓'),
				h('span', { class: 'ft-decision-title' }, d.title,
					!d.recipeId ? h('span', { class: 'ft-decision-sub' }, t('ohne Rezept – kommt als Erinnerung auf die Einkaufsliste')) : null),
				d.recipeUrl ? h('a', { class: 'ft-recipe', href: d.recipeUrl, target: '_blank', rel: 'noopener', title: t('Rezept im Kochbuch öffnen') }, '📖') : null,
				p.canDecide ? h('button', {
					class: 'ft-btn icon small danger',
					title: t('Gericht herausnehmen'),
					'aria-label': t('{title} herausnehmen', { title: d.title }),
					onclick: () => act(async () => {
						await api('DELETE', fam() + '/decisions/' + d.id)
						await refresh()
					}, t('{title} herausgenommen', { title: d.title })),
				}, '✕') : null,
			))) : null,
			ds.length && p.canDecide
				? (state.openForm === addId ? renderProposeForm(day, meal, true) : h('button', { class: 'ft-btn ghost', onclick: () => { state.openForm = addId; render() } }, '+ ' + t('Weiteres Gericht (z. B. Beilage)')))
				: null,
			ds.length && undecided.length
				? h('details', { class: 'ft-more', open: p.canDecide ? true : null }, h('summary', null, n('%n weiterer Vorschlag', '%n weitere Vorschläge', undecided.length)), renderProposals(meal, undecided))
				: ds.length ? null : renderProposals(meal, meal.proposals),
			(!ds.length || !p.canDecide) && canPropose(day)
				? (state.openForm === formId ? renderProposeForm(day, meal) : h('button', { class: 'ft-btn ghost', onclick: () => { state.openForm = formId; render() } }, '+ ' + (ds.length ? t('Noch etwas vorschlagen') : t('Gericht vorschlagen'))))
				: null,
		)
	}

	function renderProposals(meal, proposals) {
		if (!proposals.length) return decisionsOf(meal).length ? null : h('p', { class: 'ft-empty' }, t('Noch keine Vorschläge'))
		const p = state.plan
		const decided = decisionsOf(meal).length > 0
		return h('ul', { class: 'ft-proposals' }, proposals.map(pr => h('li', { class: 'ft-proposal' + (pr.isLeader ? ' leader' : '') },
			h('span', { class: 'ft-proposal-title', title: t('Vorgeschlagen von {name}', { name: pr.createdByDisplayName }) },
				pr.title,
				h('span', { class: 'ft-voters' }, pr.voters.map(v => v.displayName).join(', '))),
			pr.recipeUrl ? h('a', { class: 'ft-recipe', href: pr.recipeUrl, target: '_blank', rel: 'noopener', title: t('Rezept im Kochbuch öffnen') }, '📖') : null,
			h('button', {
				class: 'ft-vote' + (pr.myVote ? ' mine' : ''),
				disabled: p.canEdit ? null : 'disabled',
				title: pr.voters.map(v => v.displayName).join(', ') || t('Noch keine Stimmen'),
				'aria-pressed': pr.myVote ? 'true' : 'false',
				'aria-label': (pr.myVote ? t('Stimme zurücknehmen') : t('Dafür stimmen')) + ', ' + n('%n Stimmen', '%n Stimmen', pr.votes),
				onclick: () => act(async () => {
					await api(pr.myVote ? 'DELETE' : 'POST', fam() + '/proposals/' + pr.id + '/vote')
					await refresh()
				}),
			}, '👍 ' + pr.votes),
			p.canDecide && !pr.isDecided ? h('button', {
				class: 'ft-btn small primary',
				title: decided ? t('Zusätzlich zu den festgelegten Gerichten') : null,
				onclick: () => act(async () => {
					const r = await api('POST', fam() + '/decisions', { proposalId: pr.id, add: true })
					await refresh()
					toast(decided ? t('Dazugenommen – kommt mit „Einkaufsliste aktualisieren“ auf die Liste') : t('Festgelegt – kommt mit „Einkaufsliste aktualisieren“ auf die Liste'))
				}),
			}, decided ? t('Dazunehmen') : t('Festlegen')) : null,
			pr.canDelete ? h('button', {
				class: 'ft-btn icon small danger',
				title: t('Vorschlag löschen'),
				'aria-label': t('Vorschlag löschen'),
				onclick: () => act(async () => {
					await api('DELETE', fam() + '/proposals/' + pr.id)
					await refresh()
				}),
			}, '✕') : null,
		)))
	}

	/** Vorschlagen – oder mit direct (nur Eltern) ein weiteres Gericht direkt festlegen */
	function renderProposeForm(day, meal, direct) {
		let recipe = null
		let searchTimer = null
		const list = h('ul', { class: 'ft-suggest' })
		const input = h('input', {
			type: 'text',
			class: 'ft-input',
			placeholder: t('Gericht oder Rezept suchen …'),
			'aria-label': t('Gericht für {day} {meal}', { day: t(day.weekday), meal: meal.name }),
			maxlength: '255',
			'data-autofocus': true,
			oninput: () => {
				recipe = null
				clearTimeout(searchTimer)
				const q = input.value.trim()
				if (q.length < 2) { list.innerHTML = ''; return }
				searchTimer = setTimeout(async () => {
					try {
						const hits = await api('GET', fam() + '/cookbook/search?q=' + encodeURIComponent(q) + '&limit=8')
						list.innerHTML = ''
						hits.forEach(r => list.appendChild(h('li', null, h('button', {
							type: 'button',
							class: 'ft-suggest-item',
							onclick: () => { recipe = r; input.value = r.name; list.innerHTML = ''; input.focus() },
						}, '📖 ' + r.name))))
					} catch (e) { list.innerHTML = '' }
				}, 250)
			},
			onkeydown: (e) => { if (e.key === 'Escape') { state.openForm = null; render() } },
		})
		return h('form', {
			class: 'ft-form',
			onsubmit: (e) => {
				e.preventDefault()
				const title = input.value.trim()
				if (!title) return
				act(async () => {
					const body = { date: day.date, meal: meal.index, title }
					if (recipe && recipe.name === title) body.recipeId = recipe.id
					if (direct) {
						body.add = true
						await api('POST', fam() + '/decisions', body)
						state.openForm = null
						await refresh()
						toast(t('Dazugenommen: {title}', { title }))
						return
					}
					const r = await api('POST', fam() + '/proposals', body)
					state.openForm = null
					await refresh()
					if (!state.plan.canEdit) toast(r.merged ? t('Gab es schon – die Eltern entscheiden') : t('Vorgeschlagen – die Eltern entscheiden'))
					else if (r.merged) toast(t('Gab es schon – deine Stimme wurde gezählt'))
				})
			},
		},
		h('div', { class: 'ft-row' }, input,
			h('button', { class: 'ft-btn primary', type: 'submit' }, direct ? t('Dazunehmen') : t('Vorschlagen')),
			h('button', { class: 'ft-btn', type: 'button', onclick: () => { state.openForm = null; render() } }, t('Abbrechen'))),
		list)
	}

	// ----- Einkaufsliste -----

	function qtyText(it) {
		if (it.quantity === null) return ''
		if (it.display.have) return t('{open} von {total}', { open: amount(it.openQuantity, it.unit), total: amount(it.quantity, it.unit) })
		return amount(it.quantity, it.unit)
	}

	function categoryName(id) {
		const c = state.catalog && state.catalog.categories.find(x => x.id === id)
		return c ? c.icon + ' ' + t(c.name) : ''
	}

	function categoryOrder(id) {
		const c = state.catalog && state.catalog.categories.find(x => x.id === id)
		return c ? c.order : 99
	}

	/** „2 l Milch“ → { qty: '2', unit: 'l', name: 'Milch' } (grob, für die Suche) */
	function splitQuick(text) {
		const m = text.match(QUICK)
		if (!m) return { qty: null, unit: null, name: text.trim() }
		const unit = m[2] && m[2].toLowerCase() !== 'x' ? m[2] : null
		// „2 confezioni di latte“, „2 cups of milk“
		const name = unit ? m[3].replace(/^(?:(?:di|of)\s+|d['’]\s*)(?=\S)/i, '') : m[3]
		return { qty: m[1], unit, name: name.trim() }
	}

	async function addQuick(body, label) {
		const s = state.shopping
		if (!s.canAdd) { toast(t('Der Einkaufstermin ist vorbei. Nur noch Eltern können eintragen.'), true); return }
		await act(async () => {
			const r = await api('POST', fam() + '/shopping/items', Object.assign({ listId: targetList() }, body))
			state.quick = ''
			state.quickResults = null
			state.keepQuickFocus = true
			await refresh()
			if (r.forwarded) { toast(t('{name} → Groceries „{list}“', { name: label || r.name, list: groceriesName(r.list) })); return }
			if (r.listId !== undefined && state.shoppingList === null && r.listId !== 0) { toast((label || r.name) + ' → ' + listName(r.listId)); return }
			toast(r.merged ? (r.quantity !== null ? t('{name} stand schon auf der Liste – jetzt {quantity}', { name: r.name, quantity: amount(r.quantity, r.unit) }) : t('{name} stand schon auf der Liste', { name: r.name })) : t('{name} eingetragen', { name: label || r.name }))
		})
	}

	/** Wohin kommen neue Artikel? Gewählte Liste, sonst nach Kategorie */
	function targetList() {
		return state.shoppingList === null ? 'auto' : state.shoppingList
	}

	function shoppingLists() {
		return (state.shopping && state.shopping.lists) || []
	}

	function listName(id) {
		const l = shoppingLists().find(x => x.id === id)
		return l ? listLabel(l) : ''
	}

	/** Symbol und Name; nur die Hauptliste hat einen festen Namen, der übersetzt wird */
	function listLabel(l) {
		return (l.icon ? l.icon + ' ' : '') + (l.isMain ? t(l.name) : l.name)
	}

	function groceriesName(l) {
		return (l && l.groceries && l.groceries.name) || (l ? l.name : 'Groceries')
	}

	function groceriesUrl() {
		return window.OC && typeof window.OC.generateUrl === 'function' ? window.OC.generateUrl('/apps/groceries/') : '/index.php/apps/groceries/'
	}

	function acceptToast(r, name) {
		if (r && r.forwarded) toast(t('{name} → Groceries „{list}“', { name, list: groceriesName(r.list) }))
		else if (r && r.item && state.shoppingList === null && r.item.listId) toast(name + ' → ' + listName(r.item.listId))
	}

	/** Reiter für die Listen (nur wenn es mehr als die Hauptliste gibt) */
	function renderListTabs() {
		const lists = shoppingLists()
		if (lists.length < 2) return null
		const total = lists.reduce((n, l) => n + (l.groceries ? 0 : l.openCount), 0)
		const chip = (id, label, count, linked) => h('button', {
			class: 'ft-chip' + (state.shoppingList === id ? ' active' : ''),
			'aria-pressed': state.shoppingList === id ? 'true' : 'false',
			onclick: () => act(async () => {
				state.shoppingList = id
				store('list:' + state.familyId, id === null ? null : id)
				state.openForm = null
				await refresh()
			}),
		}, label, linked ? h('span', { class: 'ft-chip-count', title: t('Liegt in Groceries') }, '↗') : count ? h('span', { class: 'ft-chip-count' }, String(count)) : null)
		return h('div', { class: 'ft-chips', role: 'toolbar', 'aria-label': t('Einkaufslisten') },
			chip(null, t('Alle'), total),
			lists.map(l => chip(l.id, listLabel(l), l.openCount, !!l.groceries)))
	}

	function suggestionBody(sug, typed) {
		const body = { name: sug.name, parse: false }
		const entry = typed ? splitQuick(typed) : null
		if (entry && entry.qty) {
			body.quantity = entry.qty
			if (entry.unit) body.unit = entry.unit
			else if (sug.unit) body.unit = sug.unit
		} else if (sug.quantity !== null && sug.quantity !== undefined) {
			body.quantity = sug.quantity
			if (sug.unit) body.unit = sug.unit
		}
		return body
	}

	function renderShopping() {
		const s = state.shopping
		const open = s.items.filter(i => !i.done)
			.sort((a, b) => (categoryOrder(a.category) - categoryOrder(b.category)) || a.name.localeCompare(b.name, locale()))
		const done = s.items.filter(i => i.done)
		const editing = open.concat(done).find(i => state.openForm === 'edit:' + i.id)
		const current = state.shoppingList === null ? null : shoppingLists().find(l => l.id === state.shoppingList)
		const multi = state.shoppingList === null && shoppingLists().length > 1
		const openSection = multi
			? shoppingLists().filter(l => !l.groceries).map(l => {
				const its = open.filter(i => i.listId === l.id)
				return its.length ? [h('div', { class: 'ft-list-head' }, listLabel(l)), renderGroupedTiles(its)] : null
			})
			: renderGroupedTiles(open)
		return h('div', { class: 'ft-shopping' },
			renderShoppingDeadline(),
			renderListTabs(),
			current && current.groceries ? h('section', { class: 'ft-card ft-groceries' },
				h('p', null, t('Diese Liste liegt in der App Groceries („{list}“). Was du hier einträgst, kommt direkt dorthin.', { list: groceriesName(current) })),
				!current.groceries.available ? h('p', { class: 'ft-error' }, t('Groceries ist gerade nicht erreichbar. Eltern können die Verknüpfung in den Einstellungen lösen.')) : null,
				h('a', { class: 'ft-btn small', href: groceriesUrl(), target: '_blank', rel: 'noopener' }, t('In Groceries öffnen') + ' ↗')) : null,
			renderSyncBar(s.planSync),
			s.canAdd ? renderQuickEntry() : h('p', { class: 'ft-hint' }, t('Der Einkaufstermin ist vorbei. Jetzt können nur noch Eltern etwas eintragen.')),
			h('div', { class: 'ft-quick-results', 'aria-live': 'polite' }, state.quick ? renderQuickResults() : null),
			h('section', { class: 'ft-section' },
				h('div', { class: 'ft-card-head' }, h('h3', null, t('Auf der Liste')), h('span', { class: 'ft-count' }, open.length ? t('{count} offen · antippen zum Abhaken', { count: open.length }) : '')),
				open.length ? openSection : h('p', { class: 'ft-empty' }, current && current.groceries ? t('Die Artikel stehen in Groceries.') : t('Alles erledigt') + ' 🎉'),
				editing ? renderEditItem(editing) : null,
			),
			s.suggestions.length ? h('section', { class: 'ft-card ft-suggestions' },
				h('div', { class: 'ft-card-head' },
					h('h3', null, t('Aus dem Wochenplan – haben wir das schon?')),
					h('button', {
						class: 'ft-btn small',
						onclick: () => act(async () => { await api('POST', fam() + '/shopping/suggestions/accept-all', { listId: targetList() }); await refresh() }, t('Alle übernommen')),
					}, t('Alle übernehmen'))),
				h('ul', { class: 'ft-items' }, (state.showAllSuggestions ? s.suggestions : s.suggestions.slice(0, 4)).map(renderSuggestion)),
				s.suggestions.length > 4 ? h('button', { class: 'ft-btn ghost small', onclick: () => { state.showAllSuggestions = !state.showAllSuggestions; render() } },
					state.showAllSuggestions ? t('Weniger anzeigen') : t('Alle {count} anzeigen', { count: s.suggestions.length })) : null,
			) : null,
			renderFrequent(),
			done.length ? h('section', { class: 'ft-section' },
				h('div', { class: 'ft-card-head' },
					h('h3', null, t('Erledigt')),
					h('span', { class: 'ft-actions' },
						h('button', { class: 'ft-btn ghost small', onclick: () => { state.showDone = !state.showDone; render() } },
							(state.showDone ? t('Ausblenden') : t('Anzeigen')) + ' (' + done.length + ')'),
						h('button', {
							class: 'ft-btn small',
							onclick: () => act(async () => { await api('POST', fam() + '/shopping/clear-done'); await refresh() }, t('Erledigte entfernt')),
						}, t('Entfernen')))),
				state.showDone ? h('div', { class: 'ft-tiles' }, done.map(renderItemTile)) : null,
			) : null,
		)
	}

	function renderGroupedTiles(items) {
		const groups = []
		for (const it of items) {
			const last = groups[groups.length - 1]
			if (last && last.cat === it.category) last.items.push(it)
			else groups.push({ cat: it.category, items: [it] })
		}
		const showHeads = groups.length > 1 && items.length > 5
		if (!showHeads) return h('div', { class: 'ft-tiles' }, items.map(renderItemTile))
		return h('div', { class: 'ft-groups-list' }, groups.map(g => [
			showHeads ? h('div', { class: 'ft-cat' }, categoryName(g.cat)) : null,
			h('div', { class: 'ft-tiles' }, g.items.map(renderItemTile)),
		]))
	}

	function renderItemTile(it) {
		const q = qtyText(it)
		return h('div', { class: 'ft-tile-wrap' },
			h('button', {
				class: 'ft-tile item' + (it.done ? ' done' : '') + (it.haveQuantity ? ' partial' : ''),
				title: it.done ? t('Wieder auf die Liste') : t('Abhaken') + (it.note ? ' – ' + it.note : '') + (it.source ? ' – ' + it.source : ''),
				'aria-label': it.name + (q ? ', ' + q : '') + (it.done ? ', ' + t('erledigt – wieder auf die Liste') : ' – ' + t('abhaken')),
				onclick: () => act(async () => {
					await api('PATCH', fam() + '/shopping/items/' + it.id, { done: !it.done })
					await refresh()
				}),
			},
			h('span', { class: 'ft-tile-icon', 'aria-hidden': 'true' }, it.icon || '🛒'),
			h('span', { class: 'ft-tile-name' }, it.name),
			q ? h('span', { class: 'ft-tile-qty' }, q) : null,
			it.note ? h('span', { class: 'ft-tile-note' }, it.note) : null),
			h('button', {
				class: 'ft-tile-edit',
				title: t('Bearbeiten'),
				'aria-label': t('{name} bearbeiten', { name: it.name }),
				onclick: () => { state.openForm = state.openForm === 'edit:' + it.id ? null : 'edit:' + it.id; render() },
			}, '✎'),
		)
	}

	function renderQuickEntry() {
		let timer = null
		const input = h('input', {
			type: 'search',
			class: 'ft-input ft-quick-input',
			placeholder: t('Was brauchen wir? z. B. Milch oder 2 l Milch'),
			'aria-label': t('Artikel eintragen'),
			autocomplete: 'off',
			enterkeyhint: 'done',
			maxlength: '255',
			value: state.quick || '',
			'data-autofocus': state.keepQuickFocus ? true : null,
			oninput: () => {
				state.quick = input.value
				clearTimeout(timer)
				const box = root.querySelector('.ft-quick-results')
				if (!input.value.trim()) { state.quickResults = null; box.innerHTML = ''; return }
				timer = setTimeout(async () => {
					const typed = input.value
					const term = splitQuick(typed).name
					try {
						const res = await api('GET', fam() + '/shopping/suggest?limit=12&q=' + encodeURIComponent(term))
						if (input.value !== typed) return
						state.quickResults = res
						box.innerHTML = ''
						box.appendChild(renderQuickResults())
					} catch (e) { /* ignorieren */ }
				}, 120)
			},
			onkeydown: (e) => {
				if (e.key === 'Escape') { state.quick = ''; state.quickResults = null; input.value = ''; root.querySelector('.ft-quick-results').innerHTML = '' }
			},
		})
		state.keepQuickFocus = false
		return h('form', {
			class: 'ft-quick',
			onsubmit: (e) => {
				e.preventDefault()
				const text = input.value.trim()
				if (!text) return
				// Enter: passender bekannter Artikel, sonst genau der eingegebene Text
				const entry = splitQuick(text)
				const exact = (state.quickResults || []).find(r => r.name.toLowerCase() === entry.name.toLowerCase() && !r.onList)
				addQuick(exact ? suggestionBody(exact, text) : { name: text })
			},
		},
		h('span', { class: 'ft-quick-icon', 'aria-hidden': 'true' }, '＋'),
		input,
		h('button', { class: 'ft-btn primary', type: 'submit' }, t('Eintragen')))
	}

	function renderQuickResults() {
		const typed = state.quick || ''
		const entry = splitQuick(typed)
		const res = state.quickResults || []
		const exists = res.some(r => r.name.toLowerCase() === entry.name.toLowerCase())
		const tiles = []
		if (entry.name && !exists) {
			tiles.push(h('button', {
				class: 'ft-tile new',
				onclick: () => addQuick({ name: typed.trim() }),
			},
			h('span', { class: 'ft-tile-icon', 'aria-hidden': 'true' }, '✚'),
			h('span', { class: 'ft-tile-name' }, '„' + entry.name + '“'),
			h('span', { class: 'ft-tile-qty' }, entry.qty ? (entry.qty + ' ' + (entry.unit || '')).trim() : t('neu eintragen'))))
		}
		res.forEach(r => tiles.push(renderSuggestTile(r, typed)))
		return h('div', { class: 'ft-tiles ft-tiles-quick' }, tiles)
	}

	function renderSuggestTile(r, typed) {
		const body = suggestionBody(r, typed)
		const q = body.quantity !== undefined ? (num(Number(String(body.quantity).replace(',', '.'))) + ' ' + unitLabel(body.unit, Number(String(body.quantity).replace(',', '.')))).trim() : ''
		return h('div', { class: 'ft-tile-wrap' },
			h('button', {
				class: 'ft-tile suggest' + (r.onList ? ' onlist' : '') + (r.source === 'history' ? ' known' : ''),
				title: r.onList ? t('Steht schon auf der Liste') : (r.useCount ? n('%n× eingetragen', '%n× eingetragen', r.useCount) : t('Eintragen')),
				'aria-label': r.name + (q ? ', ' + q : '') + ', ' + (r.onList ? t('steht schon auf der Liste') : t('eintragen')),
				onclick: () => {
					if (r.onList) { toast(t('{name} steht schon auf der Liste', { name: r.name })); return }
					addQuick(body, r.name)
				},
			},
			h('span', { class: 'ft-tile-icon', 'aria-hidden': 'true' }, r.icon),
			h('span', { class: 'ft-tile-name' }, r.name),
			q || r.onList ? h('span', { class: 'ft-tile-qty' }, r.onList ? '✓ ' + t('auf der Liste') : q) : null),
			state.editFrequent && r.source === 'history' ? h('button', {
				class: 'ft-tile-edit danger',
				title: t('Aus den Vorschlägen entfernen'),
				'aria-label': t('{name} aus den Vorschlägen entfernen', { name: r.name }),
				onclick: () => act(async () => {
					await api('POST', fam() + '/shopping/history/forget', { name: r.name })
					await refresh()
				}),
			}, '✕') : null,
		)
	}

	function renderFrequent() {
		const list = (state.frequent || []).filter(r => !r.onList)
		if (!list.length || !state.shopping.canAdd) return null
		const known = list.some(r => r.source === 'history')
		return h('section', { class: 'ft-section' },
			h('div', { class: 'ft-card-head' },
				h('h3', null, known ? t('Oft gekauft') : t('Schnell eintragen')),
				known ? h('button', { class: 'ft-btn ghost small', onclick: () => { state.editFrequent = !state.editFrequent; render() } }, state.editFrequent ? t('Fertig') : t('Bearbeiten')) : null),
			h('div', { class: 'ft-tiles' }, list.map(r => renderSuggestTile(r, ''))),
		)
	}

	function renderShoppingDeadline() {
		const s = state.shopping
		const formOpen = state.openForm === 'deadline'
		let text
		const next = state.family && state.family.nextShopping
		if (!s.deadline) text = next ? '🛒 ' + t('Nächster Einkauf: {when}', { when: when(next) }) : t('Kein Einkaufstermin – alle können eintragen.')
		else if (s.open) text = '🛒 ' + t('Eintragen bis {when}', { when: when(s.deadline) })
		else text = '🔒 ' + t('Einkaufstermin vorbei ({when}).', { when: when(s.deadline) }) + (s.canSetDeadline ? '' : ' ' + t('Nur noch Eltern können eintragen.'))
		if (formOpen) {
			const input = h('input', { type: 'datetime-local', class: 'ft-input', value: toLocalInput(s.deadline), 'aria-label': t('Einkaufstermin'), 'data-autofocus': true })
			return h('form', {
				class: 'ft-deadline ft-form',
				onsubmit: (e) => {
					e.preventDefault()
					act(async () => {
						state.shopping = await api('PUT', fam() + '/shopping/deadline', { deadline: input.value })
						state.openForm = null
						render()
					}, t('Einkaufstermin gesetzt'))
				},
			}, h('div', { class: 'ft-row' }, h('label', null, t('Eintragen bis') + ' '), input,
				h('button', { class: 'ft-btn primary', type: 'submit' }, t('Speichern')),
				h('button', { class: 'ft-btn', type: 'button', onclick: () => { state.openForm = null; render() } }, t('Abbrechen'))))
		}
		if (!s.deadline && !s.canSetDeadline && !next) return null
		return h('div', { class: 'ft-deadline compact' + (s.open ? '' : ' closed') },
			h('span', null, text),
			s.canSetDeadline ? h('span', { class: 'ft-actions' },
				h('button', { class: 'ft-btn small', onclick: () => { state.openForm = 'deadline'; render() } }, s.deadline ? t('Termin ändern') : t('Termin setzen')),
				s.deadline ? h('button', {
					class: 'ft-btn small',
					onclick: () => act(async () => { state.shopping = await api('PUT', fam() + '/shopping/deadline', { deadline: null }); render() }, t('Liste ohne Frist geöffnet')),
				}, t('Ohne Frist öffnen')) : null,
			) : null,
		)
	}

	function renderSuggestion(it) {
		const formId = 'partial:' + it.id
		const main = h('div', { class: 'ft-item-main' },
			h('span', { class: 'ft-item-icon', 'aria-hidden': 'true' }, it.icon || '🛒'),
			h('span', { class: 'ft-item-name' }, it.name),
			it.quantity !== null ? h('span', { class: 'ft-qty' }, amount(it.quantity, it.unit)) : null,
			it.note ? h('span', { class: 'ft-note' }, it.note) : null,
			it.source ? h('span', { class: 'ft-source' }, it.source) : null,
			it.isDish ? h('span', { class: 'ft-dish-hint' }, t('Gericht ohne Rezept – denk an die Zutaten und trag sie unten ein')) : null,
		)
		if (it.isDish) {
			return h('li', { class: 'ft-item suggestion dish' }, main,
				h('div', { class: 'ft-item-actions' },
					h('button', {
						class: 'ft-btn small primary',
						onclick: () => act(async () => { const r = await api('POST', fam() + '/shopping/suggestions/' + it.id + '/accept', { listId: targetList() }); await refresh(); acceptToast(r, it.name) }),
					}, t('Auf die Liste')),
					h('button', {
						class: 'ft-btn small',
						title: t('Zutaten sind eingetragen oder schon da'),
						onclick: () => act(async () => { await api('POST', fam() + '/shopping/suggestions/' + it.id + '/dismiss'); await refresh() }),
					}, t('Erledigt')),
				))
		}
		if (state.openForm === formId) {
			const input = h('input', { type: 'text', inputmode: 'decimal', class: 'ft-input narrow', placeholder: num(0.5), 'aria-label': t('Wie viel ist noch da?'), 'data-autofocus': true })
			return h('li', { class: 'ft-item suggestion' }, main,
				h('form', {
					class: 'ft-form ft-partial',
					onsubmit: (e) => {
						e.preventDefault()
						const v = input.value.trim()
						if (!v) return
						act(async () => {
							const r = await api('POST', fam() + '/shopping/suggestions/' + it.id + '/accept', { haveQuantity: v, listId: targetList() })
							state.openForm = null
							await refresh()
							if (r.forwarded) acceptToast(r, it.name)
							else toast(r.removed ? t('Reicht schon – nichts auf die Liste') : t('Rest auf die Liste: {quantity}', { quantity: amount(r.item.openQuantity, r.item.unit) }))
						})
					},
				}, h('div', { class: 'ft-row' },
					h('label', null, t('Noch da:')), input, h('span', null, unitLabel(it.unit, 2)),
					h('button', { class: 'ft-btn primary small', type: 'submit' }, t('Rest auf die Liste')),
					h('button', { class: 'ft-btn small', type: 'button', onclick: () => { state.openForm = null; render() } }, t('Abbrechen')))))
		}
		return h('li', { class: 'ft-item suggestion' }, main,
			h('div', { class: 'ft-item-actions' },
				h('button', {
					class: 'ft-btn small primary',
					onclick: () => act(async () => { const r = await api('POST', fam() + '/shopping/suggestions/' + it.id + '/accept', { listId: targetList() }); await refresh(); acceptToast(r, it.name) }),
				}, t('Brauchen wir')),
				it.quantity !== null ? h('button', { class: 'ft-btn small', onclick: () => { state.openForm = formId; render() } }, t('Teilweise da')) : null,
				h('button', {
					class: 'ft-btn small',
					onclick: () => act(async () => { await api('POST', fam() + '/shopping/suggestions/' + it.id + '/dismiss'); await refresh() }),
				}, t('Haben wir')),
			))
	}

	function unitList() {
		return h('datalist', { id: 'ft-units' }, ['g', 'kg', 'ml', 'l', 'Stück', 'Pck.', 'Dose', 'Becher', 'Bund', 'Flasche', 'Glas', 'Tüte', 'Kiste', 'EL', 'TL'].map(u => h('option', { value: unitLabel(u, 1) })))
	}

	function renderEditItem(it) {
		const name = h('input', { type: 'text', class: 'ft-input', value: it.name, 'aria-label': t('Artikel'), maxlength: '255', 'data-autofocus': true })
		const qty = h('input', { type: 'text', inputmode: 'decimal', class: 'ft-input narrow', value: num(it.quantity), placeholder: t('Menge'), 'aria-label': t('Menge') })
		const unit = h('input', { type: 'text', class: 'ft-input narrow', value: unitLabel(it.unit, it.quantity), placeholder: t('Einheit'), 'aria-label': t('Einheit'), maxlength: '32', list: 'ft-units' })
		const have = h('input', { type: 'text', inputmode: 'decimal', class: 'ft-input narrow', value: num(it.haveQuantity), placeholder: t('Schon da'), 'aria-label': t('Davon schon da') })
		const note = h('input', { type: 'text', class: 'ft-input', value: it.note || '', placeholder: t('Notiz'), 'aria-label': t('Notiz'), maxlength: '255' })
		const lists = shoppingLists()
		const listSel = lists.length > 1 ? h('select', { class: 'ft-input', 'aria-label': t('Liste') },
			lists.map(l => h('option', { value: l.id, selected: l.id === it.listId ? 'selected' : null }, listLabel(l) + (l.groceries ? ' (Groceries)' : '')))) : null
		return h('div', { class: 'ft-card ft-edit' }, h('form', {
			class: 'ft-form',
			onsubmit: (e) => {
				e.preventDefault()
				act(async () => {
					const body = {
						name: name.value, quantity: qty.value.trim() || null, unit: unit.value.trim() || null,
						haveQuantity: have.value.trim() || null, note: note.value.trim() || null,
					}
					if (listSel && Number(listSel.value) !== it.listId) body.listId = Number(listSel.value)
					const r = await api('PATCH', fam() + '/shopping/items/' + it.id, body)
					state.openForm = null
					await refresh()
					if (r.forwarded) toast(t('{name} → Groceries „{list}“', { name: it.name, list: groceriesName(r.list) }))
				})
			},
			onkeydown: (e) => { if (e.key === 'Escape') { state.openForm = null; render() } },
		},
		h('div', { class: 'ft-card-head' }, h('h3', null, (it.icon || '') + ' ' + t('{name} bearbeiten', { name: it.name })),
			it.source ? h('span', { class: 'ft-source' }, it.source) : null),
		h('div', { class: 'ft-row' }, name),
		h('div', { class: 'ft-row' }, qty, unit, have),
		h('div', { class: 'ft-row' }, note),
		listSel ? h('label', { class: 'ft-field' }, h('span', null, t('Liste')), listSel) : null,
		h('p', { class: 'ft-hint' }, t('„Schon da“: Brauchen wir 1 l und sind noch 0,5 l da, steht nur der Rest auf der Liste.')),
		h('div', { class: 'ft-row' },
			h('button', { class: 'ft-btn primary small', type: 'submit' }, t('Speichern')),
			h('button', { class: 'ft-btn small', type: 'button', onclick: () => { state.openForm = null; render() } }, t('Abbrechen')),
			it.canDelete ? h('button', {
				class: 'ft-btn small danger',
				type: 'button',
				onclick: () => act(async () => { await api('DELETE', fam() + '/shopping/items/' + it.id); state.openForm = null; await refresh() }, t('Gelöscht')),
			}, t('Löschen')) : null),
		unitList()))
	}

	// ----- Einstellungen -----

	function renderSettings() {
		const f = state.family
		const isParent = f.isParent
		const dis = isParent ? null : 'disabled'

		const nameInput = h('input', { type: 'text', class: 'ft-input', value: f.name, maxlength: '128', disabled: dis, 'aria-label': t('Name der Familie') })
		const meals = f.meals.slice()
		const mealList = h('div', { class: 'ft-meals' })
		const drawMeals = () => {
			mealList.innerHTML = ''
			meals.forEach((m, i) => mealList.appendChild(h('div', { class: 'ft-row' },
				h('input', { type: 'text', class: 'ft-input', value: m, maxlength: '40', disabled: dis, 'aria-label': t('Mahlzeit {number}', { number: i + 1 }), oninput: (e) => { meals[i] = e.target.value } }),
				isParent && meals.length > 1 ? h('button', { class: 'ft-btn icon small', type: 'button', 'aria-label': t('Mahlzeit entfernen'), onclick: () => { meals.splice(i, 1); drawMeals() } }, '✕') : null,
			)))
			if (isParent && meals.length < 6) {
				mealList.appendChild(h('button', { class: 'ft-btn ghost small', type: 'button', onclick: () => { meals.push(''); drawMeals() } }, '+ ' + t('Mahlzeit')))
			}
		}
		drawMeals()
		const wd = h('select', { class: 'ft-input', disabled: dis, 'aria-label': t('Wochentag des Stichtags') },
			WEEKDAYS.map((name, i) => h('option', { value: i + 1, selected: f.voteDeadline.weekday === i + 1 ? 'selected' : null }, t(name))))
		const time = h('input', { type: 'time', class: 'ft-input narrow', value: f.voteDeadline.time, disabled: dis, 'aria-label': t('Uhrzeit des Stichtags') })
		const sday = f.shoppingDay
		const shopWd = h('select', { class: 'ft-input', disabled: dis, 'aria-label': t('Einkaufstag') },
			h('option', { value: '', selected: sday ? null : 'selected' }, t('Kein fester Tag')),
			WEEKDAYS.map((name, i) => h('option', { value: i + 1, selected: sday && sday.weekday === i + 1 ? 'selected' : null }, t(name))))
		const shopTime = h('input', { type: 'time', class: 'ft-input narrow', value: sday ? sday.time : '10:00', disabled: dis, 'aria-label': t('Uhrzeit des Einkaufs') })

		const general = h('form', {
			class: 'ft-card ft-form',
			onsubmit: (e) => {
				e.preventDefault()
				act(async () => {
					state.family = await api('PUT', fam(), {
						name: nameInput.value,
						meals: meals.map(m => m.trim()).filter(Boolean),
						voteWeekday: Number(wd.value),
						voteTime: time.value,
						shoppingWeekday: shopWd.value ? Number(shopWd.value) : null,
						shoppingTime: shopWd.value ? (shopTime.value || '10:00') : null,
					})
					state.families = await api('GET', '/families')
					state.plan = null
					render()
				}, t('Gespeichert'))
			},
		},
		h('h3', null, t('Familie')),
		h('label', { class: 'ft-field' }, h('span', null, t('Name')), nameInput),
		h('div', { class: 'ft-field' }, h('span', null, t('Mahlzeiten pro Tag (1–6)')), mealList),
		h('div', { class: 'ft-field' }, h('span', null, t('Stichtag in der Vorwoche')), h('div', { class: 'ft-row' }, wd, time)),
		h('p', { class: 'ft-hint' }, t('Bis zum Stichtag können alle Gerichte vorschlagen und abstimmen, danach nur noch Eltern.')),
		h('div', { class: 'ft-field' }, h('span', null, t('Einkaufstag')), h('div', { class: 'ft-row' }, shopWd, shopTime)),
		h('p', { class: 'ft-hint' }, t('Wird in der App, auf der Einkaufsliste und im iPad-Anzeigemodus als „Nächster Einkauf“ gezeigt.')),
		isParent ? h('button', { class: 'ft-btn primary', type: 'submit' }, t('Speichern')) : h('p', { class: 'ft-hint' }, t('Nur Eltern können die Einstellungen ändern.')),
		)

		const members = renderMembers()

		return h('div', { class: 'ft-settings' }, general, members, renderNicknames(), renderListSettings(), renderCookbookSettings(), renderMobileInfo(), renderFamilyAdmin())
	}

	/** Mitglieder: Rolle ändern, entfernen, Nextcloud-Konten suchen und hinzufügen */
	function renderMembers() {
		const f = state.family
		const isParent = f.isParent
		const me = state.me && state.me.uid
		const update = (nf) => { state.family = nf; render() }
		const setParent = (uid, on) => act(async () => {
			const parents = f.members.filter(m => m.isParent && !m.isOwner && m.uid !== uid).map(m => m.uid)
			if (on) parents.push(uid)
			update(await api('PUT', fam() + '/parents', { parents }))
		}, on ? t('Ist jetzt Elternteil') : t('Ist jetzt Kind'))
		const list = h('ul', { class: 'ft-members' }, f.members.map(m => h('li', { class: 'ft-member' },
			h('span', { class: 'ft-member-name' }, m.displayName, m.uid === me ? h('span', { class: 'ft-hint' }, ' (' + t('du') + ')') : null),
			m.isOwner
				? h('span', { class: 'ft-role' }, t('Elternteil · hat angelegt'))
				: isParent
					? h('span', { class: 'ft-seg', role: 'group', 'aria-label': t('Rolle von {name}', { name: m.displayName }) },
						h('button', { class: 'ft-btn small' + (m.isParent ? ' primary' : ''), 'aria-pressed': m.isParent ? 'true' : 'false', onclick: () => { if (!m.isParent) setParent(m.uid, true) } }, t('Elternteil')),
						h('button', { class: 'ft-btn small' + (m.isParent ? '' : ' primary'), 'aria-pressed': m.isParent ? 'false' : 'true', onclick: () => { if (m.isParent) setParent(m.uid, false) } }, t('Kind')))
					: h('span', { class: 'ft-role' }, m.isParent ? t('Elternteil') : t('Kind')),
			(isParent && !m.isOwner) || (m.uid === me && !m.isOwner) ? h('button', {
				class: 'ft-btn icon small danger',
				title: m.uid === me ? t('Familie verlassen') : t('{name} entfernen', { name: m.displayName }),
				'aria-label': m.uid === me ? t('Familie verlassen') : t('{name} entfernen', { name: m.displayName }),
				onclick: () => {
					if (!window.confirm(m.uid === me ? t('Familie „{name}“ verlassen?', { name: f.name }) : t('{name} aus der Familie entfernen?', { name: m.displayName }))) return
					act(async () => {
						const r = await api('DELETE', fam() + '/members/' + encodeURIComponent(m.uid))
						if (r.left) { state.familyId = null; store('family', null); await loadAll(); render() } else update(r)
					}, m.uid === me ? t('Familie verlassen') : t('Entfernt'))
				},
			}, '✕') : null,
		)))
		const children = [h('h3', null, t('Mitglieder')), list]
		if (isParent) {
			const results = h('div', { class: 'ft-user-results', 'aria-live': 'polite' })
			let timer = null
			const search = h('input', {
				type: 'search', class: 'ft-input', placeholder: t('Name oder Konto suchen …'), 'aria-label': t('Nextcloud-Konto suchen'),
				oninput: (e) => {
					clearTimeout(timer)
					const q = e.target.value.trim()
					timer = setTimeout(async () => {
						results.textContent = ''
						if (q.length < 2) return
						try {
							const users = await api('GET', fam() + '/users?q=' + encodeURIComponent(q))
							if (!users.length) { results.appendChild(h('p', { class: 'ft-hint' }, t('Niemand gefunden.'))); return }
							users.forEach(u => results.appendChild(h('div', { class: 'ft-row' },
								h('span', { class: 'ft-member-name' }, u.displayName, h('span', { class: 'ft-hint' }, ' ' + u.uid)),
								h('button', { class: 'ft-btn small primary', onclick: () => act(async () => update(await api('POST', fam() + '/members', { uid: u.uid })), t('{name} ist dabei', { name: u.displayName })) }, '+ ' + t('Kind')),
								h('button', { class: 'ft-btn small', onclick: () => act(async () => update(await api('POST', fam() + '/members', { uid: u.uid, isParent: true })), t('{name} ist dabei', { name: u.displayName })) }, '+ ' + t('Elternteil')))))
						} catch (err) { results.appendChild(h('p', { class: 'ft-error' }, err.message)) }
					}, 250)
				},
			})
			children.push(
				h('div', { class: 'ft-field' }, h('span', null, t('Mitglied hinzufügen')), search),
				results,
				h('p', { class: 'ft-hint' }, t('Jedes Mitglied braucht ein eigenes Nextcloud-Konto. Eine Nextcloud-Gruppe ist nicht nötig.')),
				f.groupId ? h('button', {
					class: 'ft-btn small',
					onclick: () => act(async () => {
						const r = await api('POST', fam() + '/members/import-group')
						update(r.family)
						toast(r.added ? n('%n aus der Gruppe übernommen', '%n aus der Gruppe übernommen', r.added) : t('Alle aus der Gruppe sind schon dabei'))
					}),
				}, t('Neue Mitglieder aus Gruppe „{group}“ übernehmen', { group: f.groupId })) : null,
			)
		}
		return h('section', { class: 'ft-card' }, children)
	}

	/** Spitznamen: erscheinen statt der echten Namen im Anzeigemodus der iPad-App */
	function renderNicknames() {
		const f = state.family
		const children = [
			h('h3', null, t('Namen auf dem iPad')),
			h('p', null, t('Im Anzeigemodus der iOS-App (z. B. ein iPad an der Küchenwand) stehen nur Vornamen, oder ein Spitzname bzw. Emoji wie „🦊 Fuchs“.')),
		]
		if (!f.isParent) {
			children.push(h('p', { class: 'ft-hint' }, t('Spitznamen vergeben die Eltern.')))
			return h('section', { class: 'ft-card' }, children)
		}
		children.push(h('ul', { class: 'ft-members' }, f.members.map(m => {
			const input = h('input', { type: 'text', class: 'ft-input narrow', maxlength: '32', value: m.nickname || '', placeholder: m.displayName.split(/\s+/)[0], 'aria-label': t('Spitzname für {name}', { name: m.displayName }) })
			return h('li', { class: 'ft-member' },
				h('span', { class: 'ft-member-name' }, m.displayName),
				input,
				h('button', {
					class: 'ft-btn small',
					onclick: () => act(async () => {
						state.family = await api('PUT', fam() + '/members/' + encodeURIComponent(m.uid), { nickname: input.value.trim() || null })
						render()
					}, t('Gespeichert')),
				}, t('Speichern')))
		})))
		return h('section', { class: 'ft-card' }, children)
	}

	/** Einkaufslisten pro Geschäft, optional mit Groceries verknüpft (nur Eltern) */
	function renderListSettings() {
		const f = state.family
		const lists = (state.listAdmin || []).filter(l => !l.isMain)
		const g = state.groceries || { available: false, lists: [] }
		if (!f.isParent) {
			return lists.length ? h('section', { class: 'ft-card' }, h('h3', null, t('Einkaufslisten')),
				h('p', null, ['🛒 ' + t('Einkaufsliste')].concat(lists.map(l => listLabel(l))).join(' · ')),
				h('p', { class: 'ft-hint' }, t('Listen verwalten können die Eltern.'))) : null
		}
		const reload = async () => {
			state.listAdmin = await api('GET', fam() + '/shopping/lists')
			render()
		}
		const form = (l) => {
			const icon = h('input', { type: 'text', class: 'ft-input narrow', value: l ? l.icon || '' : '', placeholder: '🏪', maxlength: '8', 'aria-label': t('Symbol') })
			const name = h('input', { type: 'text', class: 'ft-input', value: l ? l.name : '', placeholder: l ? '' : t('z. B. Drogerie, Bäcker, Markt'), maxlength: '64', 'aria-label': t('Name der Liste'), required: true })
			const cats = (state.catalog ? state.catalog.categories : []).map(c => {
				const box = h('input', { type: 'checkbox', value: c.id, checked: l && l.categories.includes(c.id) ? 'checked' : null })
				return { box, el: h('label', null, box, c.icon + ' ' + t(c.name)) }
			})
			const gsel = g.available || (l && l.groceries) ? h('select', { class: 'ft-input', 'aria-label': t('Groceries-Liste') },
				h('option', { value: '' }, t('Nicht mit Groceries verknüpft')),
				g.lists.map(x => h('option', { value: x.id, selected: l && l.groceries && l.groceries.listId === x.id ? 'selected' : null }, '↗ ' + x.name)),
				l && l.groceries && !g.lists.some(x => x.id === l.groceries.listId) ? h('option', { value: l.groceries.listId, selected: 'selected' }, '↗ ' + (l.groceries.name || t('Groceries-Liste {id}', { id: l.groceries.listId }))) : null) : null
			return h('form', {
				class: 'ft-form',
				onsubmit: (e) => {
					e.preventDefault()
					if (!name.value.trim()) return
					const body = { name: name.value.trim(), icon: icon.value.trim() || null, categories: cats.filter(c => c.box.checked).map(c => c.box.value) }
					if (gsel) {
						const v = gsel.value === '' ? null : Number(gsel.value)
						if (!l || (l.groceries ? l.groceries.listId : null) !== v) body.groceriesListId = v
					}
					act(async () => {
						if (l) await api('PUT', fam() + '/shopping/lists/' + l.id, body)
						else await api('POST', fam() + '/shopping/lists', body)
						state.openForm = null
						await reload()
					}, l ? t('Liste gespeichert') : t('Liste angelegt'))
				},
			},
			h('div', { class: 'ft-row' }, icon, name),
			h('p', { class: 'ft-hint' }, t('Diese Kategorien landen von selbst auf der Liste:')),
			h('div', { class: 'ft-cat-picks' }, cats.map(c => c.el)),
			gsel ? h('label', { class: 'ft-field' }, h('span', null, 'Groceries'), gsel) : null,
			h('div', { class: 'ft-row' },
				h('button', { class: 'ft-btn primary small', type: 'submit' }, l ? t('Speichern') : t('Liste anlegen')),
				h('button', { class: 'ft-btn small', type: 'button', onclick: () => { state.openForm = null; render() } }, t('Abbrechen')),
				l ? h('button', {
					class: 'ft-btn small danger', type: 'button',
					onclick: () => act(async () => { await api('DELETE', fam() + '/shopping/lists/' + l.id); state.openForm = null; await reload() }, t('Liste gelöscht, ihre Artikel stehen jetzt auf der Einkaufsliste')),
				}, t('Liste löschen')) : null))
		}
		return h('section', { class: 'ft-card' },
			h('h3', null, t('Einkaufslisten')),
			h('p', { class: 'ft-hint' }, t('Eine Liste pro Geschäft. Neue Artikel landen nach ihrer Kategorie auf der passenden Liste, sonst auf der Einkaufsliste. Ist eine Liste mit Groceries verknüpft, kommen ihre Artikel direkt dorthin.')),
			!g.available ? h('p', { class: 'ft-hint' }, t('Tipp: Mit der Nextcloud-App „Groceries“ lassen sich Listen auch dorthin schicken.')) : null,
			h('ul', { class: 'ft-lists-admin' },
				h('li', null, '🛒 ' + t('Einkaufsliste'), h('span', { class: 'ft-hint' }, ' · ' + t('alles andere'))),
				lists.map((l, i) => h('li', null, state.openForm === 'list:' + l.id ? form(l) : h('div', { class: 'ft-row' },
					h('span', { style: 'flex:1' }, listLabel(l),
						l.categories.length ? h('span', { class: 'ft-hint' }, ' · ' + l.categories.map(c => categoryName(c)).join(', ')) : null,
						l.groceries ? h('span', { class: 'ft-hint' }, ' · ↗ ' + t('Groceries „{list}“', { list: l.groceries.name || l.groceries.listId })) : null),
					i > 0 ? h('button', {
						class: 'ft-btn icon small', title: t('Nach oben'), 'aria-label': t('{name} nach oben', { name: l.name }),
						onclick: () => act(async () => {
							const prev = lists[i - 1]
							await api('PUT', fam() + '/shopping/lists/' + l.id, { position: prev.position })
							await api('PUT', fam() + '/shopping/lists/' + prev.id, { position: l.position === prev.position ? prev.position + 1 : l.position })
							await reload()
						}),
					}, '↑') : null,
					h('button', { class: 'ft-btn small', onclick: () => { state.openForm = 'list:' + l.id; render() } }, t('Bearbeiten')))))),
			state.openForm === 'list:new' ? form(null) : h('button', { class: 'ft-btn ghost', onclick: () => { state.openForm = 'list:new'; render() } }, '+ ' + t('Liste anlegen')),
		)
	}

	function renderCookbookSettings() {
		const c = state.family.cookbook
		const f = state.family
		const children = [
			h('h3', null, t('Kochbuch')),
			h('p', null, c.isMine ? t('Die Rezepte kommen aus deinem Kochbuch.') : t('Die Rezepte kommen aus dem Kochbuch von {name}.', { name: c.ownerDisplayName })),
			!c.available ? h('p', { class: 'ft-error' }, t('Der Rezeptordner wurde nicht gefunden.') + (c.isMine ? ' ' + t('Prüfe den Ordner unten.') : '')) : null,
			!c.cookbookAppEnabled ? h('p', { class: 'ft-hint' }, t('Die App „Kochbuch“ ist für dich nicht aktiv. Die Suche funktioniert trotzdem, nur der Link 📖 öffnet dann nichts.')) : null,
		]
		if (c.isMine) {
			const folder = h('input', { type: 'text', class: 'ft-input', value: c.folder || '', 'aria-label': t('Rezeptordner') })
			children.push(h('form', {
				class: 'ft-form',
				onsubmit: (e) => {
					e.preventDefault()
					act(async () => {
						state.family.cookbook = await api('PUT', fam() + '/cookbook', { folder: folder.value.trim() || null })
						render()
					}, t('Ordner gespeichert'))
				},
			},
			h('label', { class: 'ft-field' }, h('span', null, t('Rezeptordner')), folder),
			h('div', { class: 'ft-row' },
				h('button', { class: 'ft-btn primary', type: 'submit', disabled: f.isParent ? null : 'disabled' }, t('Ordner speichern')),
				c.customFolder ? h('button', {
					class: 'ft-btn', type: 'button',
					onclick: () => act(async () => { state.family.cookbook = await api('PUT', fam() + '/cookbook', { folder: null }); render() }, t('Ordner aus Kochbuch-Einstellung')),
				}, t('Ordner aus der Kochbuch-App verwenden')) : null),
			))
		} else if (f.isParent) {
			children.push(h('button', {
				class: 'ft-btn',
				onclick: () => act(async () => { state.family.cookbook = await api('PUT', fam() + '/cookbook', { use: 'mine' }); render() }, t('Dein Kochbuch wird verwendet')),
			}, t('Mein Kochbuch verwenden')))
		}
		return h('section', { class: 'ft-card' }, children)
	}

	function renderMobileInfo() {
		const server = window.location.origin + ((window.OC && window.OC.webroot) || '')
		return h('section', { class: 'ft-card' },
			h('h3', null, t('Familytable auf dem Handy')),
			h('p', null, t('In der iOS-App als Server eintragen:') + ' ', h('code', null, server)),
			h('p', { class: 'ft-hint' }, t('Die Anmeldung läuft über den normalen Nextcloud-Login. Die App bekommt dabei ein eigenes App-Passwort, das du unter Persönliche Einstellungen → Sicherheit jederzeit widerrufen kannst.')),
		)
	}

	function renderFamilyAdmin() {
		const f = state.family
		return h('section', { class: 'ft-card' },
			h('h3', null, t('Weitere Familie')),
			h('p', { class: 'ft-hint' }, t('Patchwork? Du kannst in mehreren Familien sein und oben umschalten.')),
			renderCreateFamily(false),
			f.isOwner ? h('div', { class: 'ft-danger-zone' },
				h('button', {
					class: 'ft-btn danger',
					onclick: () => {
						if (!window.confirm(t('Familie „{name}“ mit Wochenplan und Einkaufsliste endgültig löschen? Eine verknüpfte Nextcloud-Gruppe bleibt bestehen.', { name: f.name }))) return
						act(async () => {
							await api('DELETE', fam())
							state.familyId = null
							store('family', null)
							state.tab = 'plan'
							await loadAll()
							render()
						}, t('Familie gelöscht'))
					},
				}, t('Familie löschen'))) : null,
		)
	}

	// ---------- Start ----------

	async function start() {
		root = document.getElementById('familytable')
		if (!root) return
		const savedTab = store('tab')
		if (['plan', 'shopping', 'settings'].includes(savedTab)) state.tab = savedTab
		try {
			await loadAll()
		} catch (e) {
			root.innerHTML = ''
			root.appendChild(h('p', { class: 'ft-error' }, t('Familytable konnte nicht geladen werden: {error}', { error: e.message })))
			return
		}
		render()
		pollTimer = setInterval(poll, POLL_MS)
		document.addEventListener('visibilitychange', () => { if (!document.hidden) poll() })
		// Pfeiltasten wechseln im Wochenplan die Woche (nicht beim Tippen)
		document.addEventListener('keydown', (e) => {
			if (state.tab !== 'plan' || !state.plan || !state.goWeek || e.altKey || e.ctrlKey || e.metaKey || e.shiftKey) return
			if (e.target.closest && e.target.closest('input, textarea, select, [contenteditable]')) return
			if (e.key === 'ArrowLeft') state.goWeek(state.plan.previousWeek, 'prev')
			else if (e.key === 'ArrowRight') state.goWeek(state.plan.nextWeek, 'next')
		})
	}

	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start)
	else start()
})()
