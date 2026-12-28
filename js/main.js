/**
 * Familytable – Oberfläche in reinem JavaScript ohne Build-Schritt.
 * Spricht dieselbe JSON-API wie die iOS-App (siehe docs/API.md).
 */
(function () {
	'use strict'

	const APP = 'familytable'
	const POLL_MS = 30000
	const WEEKDAYS = ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag']
	const WD_SHORT = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So']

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
			const msg = (data && (data.error || data.message)) || ('Fehler ' + res.status)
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
		const d = parseDate(ymd)
		return String(d.getDate()).padStart(2, '0') + '.' + String(d.getMonth() + 1).padStart(2, '0') + '.'
	}

	/** ISO-Zeitpunkt in Familien-Zeitzone als „Fr 04.12., 18:00“ */
	function when(iso) {
		if (!iso) return ''
		const d = new Date(iso)
		const tz = state.family ? state.family.timezone : undefined
		try {
			const parts = new Intl.DateTimeFormat('de-DE', { timeZone: tz, weekday: 'short', day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }).formatToParts(d)
			const p = Object.fromEntries(parts.map(x => [x.type, x.value]))
			return p.weekday.replace('.', '') + ' ' + p.day + '.' + p.month + '., ' + p.hour + ':' + p.minute
		} catch (e) {
			return d.toLocaleString('de-DE')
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
		return String(Math.round(n * 1000) / 1000).replace('.', ',')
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
			toast(e.message || 'Unbekannter Fehler', true)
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
			h('h2', null, 'Willkommen beim Familytable'),
			h('p', null, 'Lege eure Familie an. Wer sie anlegt, wird automatisch Elternteil und kann danach weitere Nextcloud-Konten (z. B. die Kinder) als Mitglieder hinzufügen.'),
			renderCreateFamily(true),
			state.error ? h('p', { class: 'ft-error' }, state.error) : null,
		)
	}

	/** Neue Familie: nur mit Namen oder aus einer Nextcloud-Gruppe (deren Mitglieder werden übernommen) */
	function renderCreateFamily(primary) {
		const groups = state.groups || []
		const name = h('input', { type: 'text', class: 'ft-input', maxlength: '128', placeholder: 'z. B. Familie Muster', 'aria-label': 'Name der neuen Familie' })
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
					act(async () => created(await api('POST', '/families', { name: name.value.trim() })), 'Familie angelegt')
				},
			}, h('div', { class: 'ft-row' }, name, h('button', { class: 'ft-btn' + (primary ? ' primary' : ''), type: 'submit' }, 'Familie anlegen'))),
			groups.length ? h('div', { class: 'ft-groups' },
				h('p', { class: 'ft-hint' }, 'Oder aus einer Nextcloud-Gruppe anlegen, dann sind alle Gruppenmitglieder gleich dabei:'),
				groups.map(g => h('button', {
					class: 'ft-btn small',
					onclick: () => act(async () => created(await api('POST', '/families', { groupId: g.id })), 'Familie angelegt'),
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
						'aria-label': 'Familie wählen',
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
					tabButton('plan', 'Wochenplan'),
					tabButton('shopping', 'Einkauf', counts.badge),
					tabButton('settings', 'Einstellungen'),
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
		}, label, badge ? h('span', { class: 'ft-badge', 'aria-label': badge + ' offen' }, badge) : null)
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
				h('button', { class: 'ft-btn icon', title: 'Vorige Woche (←)', 'aria-label': 'Vorige Woche', onclick: () => goWeek(p.previousWeek, 'prev') }, '‹'),
				h('div', { class: 'ft-weektitle' },
					h('strong', null, p.week === p.currentWeek ? 'Diese Woche' : p.week === nextWeekOf(p) ? 'Nächste Woche' : 'KW ' + p.weekNumber),
					h('span', { class: 'ft-muted' }, ' KW ' + p.weekNumber + ' · ' + dm(p.start) + '–' + dm(p.end)),
				),
				h('button', { class: 'ft-btn icon', title: 'Nächste Woche (→)', 'aria-label': 'Nächste Woche', onclick: () => goWeek(p.nextWeek, 'next') }, '›'),
				p.week !== p.currentWeek ? h('button', { class: 'ft-btn small', onclick: () => goWeek(p.currentWeek) }, 'Heute') : null,
			),
			renderPhase(p, goWeek, proposals),
			renderSyncBar(p.shoppingSync),
			past.length ? h('button', {
				class: 'ft-btn ghost small ft-past-toggle',
				onclick: () => { state.showPast = !state.showPast; render() },
			}, state.showPast ? 'Vergangene Tage ausblenden' : past[0].weekdayShort + (past.length > 1 ? '–' + past[past.length - 1].weekdayShort : '') + ' vorbei · anzeigen') : null,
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
		const steps = p.voting === false
			? [['deciding', 'Planen'], ['shopping', 'Einkaufen']]
			: [['voting', 'Abstimmen'], ['deciding', 'Festlegen'], ['shopping', 'Einkaufen']]
		const idx = p.phase === 'past' ? steps.length : steps.findIndex(s => s[0] === p.phase)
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
				toast(r.decided ? r.decided + (r.decided === 1 ? ' Mahlzeit' : ' Mahlzeiten') + ' festgelegt' : 'Nichts zu übernehmen')
			}),
		}, 'Spitzenreiter übernehmen (' + leaders + ')')
		if (p.phase === 'voting') {
			text = '🗳️ Alle schlagen bis ' + when(p.voteDeadline) + ' Gerichte vor und stimmen ab' +
				(proposals ? ' · ' + proposals + (proposals === 1 ? ' Vorschlag' : ' Vorschläge') : '') + '. Danach legen die Eltern fest.'
			if (p.canDecide && leaders) actions.push(leaderButton(false))
		} else if (p.phase === 'deciding' && p.voting === false) {
			text = p.canDecide ? '📝 Noch nichts geplant. Tippe auf eine Mahlzeit, um ein Gericht einzutragen.'
				: '📝 Für diese Woche ist noch nichts geplant.' + (p.canPropose ? ' Vorschlagen kannst du schon etwas.' : '')
		} else if (p.phase === 'deciding') {
			if (!p.canDecide) text = '✋ Abstimmung beendet. Die Eltern legen jetzt fest, was es gibt.' + (p.canPropose ? ' Vorschlagen kannst du weiterhin.' : '')
			else if (leaders) text = '✋ Abstimmung beendet. Bei ' + leaders + (leaders === 1 ? ' Mahlzeit steht' : ' Mahlzeiten steht') + ' ein Favorit fest, der noch übernommen werden muss.'
			else text = '✋ Abstimmung beendet, aber noch nichts festgelegt. Tippe auf eine Mahlzeit, um festzulegen.'
			if (p.canDecide && leaders) actions.push(leaderButton(true))
		} else if (p.phase === 'shopping') {
			text = (p.voting === false ? '🛒 ' + st.decided + ' von ' + st.slots + ' Mahlzeiten geplant.' : '🛒 Der Plan steht (' + st.decided + ' von ' + st.slots + ' Mahlzeiten festgelegt).') +
				(next ? ' Nächster Einkauf: ' + when(next) + '.' : '')
		} else {
			text = 'Diese Woche ist vorbei.'
			if (p.week !== p.currentWeek) actions.push(h('button', { class: 'ft-btn small primary', onclick: () => goWeek(p.currentWeek) }, 'Zur aktuellen Woche'))
		}
		if (p.phase !== 'voting' && !p.canDecide && p.week === p.currentWeek) {
			actions.push(h('button', { class: 'ft-btn small', onclick: () => goWeek(p.nextWeek) }, 'Nächste Woche ›'))
		}
		return h('div', { class: 'ft-phase' },
			h('ol', { class: 'ft-steps', 'aria-label': 'Ablauf der Woche' }, steps.map(([id, label], i) => h('li', {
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
		if (sync.newDishes) parts.push(sync.newDishes + (sync.newDishes === 1 ? ' neues Gericht' : ' neue Gerichte'))
		if (sync.removedDishes) parts.push(sync.removedDishes + (sync.removedDishes === 1 ? ' Gericht entfällt' : ' Gerichte entfallen'))
		return h('div', { class: 'ft-sync', role: 'status' },
			h('span', null, '🔄 Einkaufsliste nicht aktuell: ' + parts.join(', ') + '.'),
			h('button', {
				class: 'ft-btn small primary',
				onclick: () => act(async () => {
					const r = await api('POST', fam() + '/shopping/sync', {})
					await refresh()
					const msg = []
					if (r.added) msg.push(r.added + ' Zutaten zum Prüfen unter Einkauf')
					if (r.removed) msg.push(r.removed + ' Artikel entfernt')
					toast(msg.length ? msg.join(', ') : 'Einkaufsliste ist aktuell')
				}),
			}, 'Einkaufsliste aktualisieren'))
	}

	/** Ohne Abstimmung tragen Eltern Gerichte direkt ein, statt sie vorzuschlagen */
	function plansDirectly() { return state.plan.voting === false && state.plan.canDecide }

	function slotId(day, meal) { return day.date + ':' + meal.index }

	/** Vorschlagen dürfen Kinder auch nach dem Stichtag (nur nicht für vergangene Tage) */
	function canPropose(day) { return day.canPropose !== undefined ? day.canPropose : state.plan.canEdit }

	/** Ein Tag als Karte, darin eine Zeile pro Mahlzeit mit klarem Status */
	function renderDayCard(day) {
		const past = state.plan.days.some(d => d.isToday) && !day.isToday && day.date < state.plan.days.find(d => d.isToday).date
		return h('section', { class: 'ft-day' + (day.isToday ? ' today' : '') + (past ? ' past' : '') + (day.isWeekend ? ' weekend' : ''), 'aria-label': day.weekday + ' ' + dm(day.date) },
			h('h3', { class: 'ft-day-head' },
				h('span', null, day.weekday),
				h('span', { class: 'ft-date' }, dm(day.date)),
				day.isToday ? h('span', { class: 'ft-today' }, 'Heute') : null),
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
			badge = h('span', { class: 'ft-badge-status decided' }, '✓ Fest')
			sub = shoppingHint(ds)
		} else if (top) {
			cls += ' proposed'
			const n = meal.proposals.length
			title = top.title
			badge = p.voting === false ? null : h('span', { class: 'ft-badge-status votes', title: top.votes + ' Stimmen' }, '👍 ' + top.votes)
			sub = p.voting === false ? (n > 1 ? n + ' Vorschläge' : 'Vorschlag von ' + top.createdByDisplayName) : (n > 1 ? 'vorne von ' + n + ' Vorschlägen' : '1 Vorschlag') + (meal.proposals.some(x => x.myVote) ? ' · du hast abgestimmt' : p.canEdit ? ' · noch nicht abgestimmt' : '')
		} else {
			cls += ' empty'
			title = 'Noch frei'
			badge = canPropose(day) ? h('span', { class: 'ft-badge-status add', 'aria-hidden': 'true' }, '+') : null
		}
		if (open) cls += ' open'
		return h('button', {
			class: cls,
			'aria-expanded': open ? 'true' : 'false',
			onclick: () => {
				state.openSlot = open ? null : id
				state.openForm = !open && !d && !top && canPropose(day) ? (plansDirectly() ? 'add:' : 'propose:') + id : null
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
		const kind = recipes === ds.length ? '📖 ' + (recipes === 1 ? 'Rezept' : recipes + ' Rezepte') : recipes ? '📖 Rezept + Gericht ohne Rezept' : '✏️ ohne Rezept'
		const synced = relevant.every(d => d.shoppingSynced !== undefined ? d.shoppingSynced : d.onShoppingList)
		return kind + (synced ? ' · auf der Einkaufsliste' : ' · noch nicht auf der Einkaufsliste')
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
					!d.recipeId ? h('span', { class: 'ft-decision-sub' }, 'ohne Rezept – kommt als Erinnerung auf die Einkaufsliste') : null),
				d.recipeUrl ? h('a', { class: 'ft-recipe', href: d.recipeUrl, target: '_blank', rel: 'noopener', title: 'Rezept im Kochbuch öffnen' }, '📖') : null,
				p.canDecide ? h('button', {
					class: 'ft-btn icon small danger',
					title: 'Gericht herausnehmen',
					'aria-label': d.title + ' herausnehmen',
					onclick: () => act(async () => {
						await api('DELETE', fam() + '/decisions/' + d.id)
						await refresh()
					}, d.title + ' herausgenommen'),
				}, '✕') : null,
			))) : null,
			(ds.length && p.canDecide) || plansDirectly()
				? (state.openForm === addId ? renderProposeForm(day, meal, true) : h('button', { class: 'ft-btn ghost', onclick: () => { state.openForm = addId; render() } }, ds.length ? '+ Weiteres Gericht (z. B. Beilage)' : '+ Gericht eintragen'))
				: null,
			ds.length && undecided.length
				? h('details', { class: 'ft-more', open: p.canDecide ? true : null }, h('summary', null, undecided.length + (undecided.length === 1 ? ' weiterer Vorschlag' : ' weitere Vorschläge')), renderProposals(meal, undecided))
				: ds.length ? null : renderProposals(meal, meal.proposals),
			(!ds.length || !p.canDecide) && !plansDirectly() && canPropose(day)
				? (state.openForm === formId ? renderProposeForm(day, meal) : h('button', { class: 'ft-btn ghost', onclick: () => { state.openForm = formId; render() } }, ds.length ? '+ Noch etwas vorschlagen' : '+ Gericht vorschlagen'))
				: null,
		)
	}

	function renderProposals(meal, proposals) {
		if (!proposals.length) return decisionsOf(meal).length || plansDirectly() ? null : h('p', { class: 'ft-empty' }, 'Noch keine Vorschläge')
		const p = state.plan
		const decided = decisionsOf(meal).length > 0
		return h('ul', { class: 'ft-proposals' }, proposals.map(pr => h('li', { class: 'ft-proposal' + (pr.isLeader ? ' leader' : '') },
			h('span', { class: 'ft-proposal-title', title: 'Vorgeschlagen von ' + pr.createdByDisplayName },
				pr.title,
				h('span', { class: 'ft-voters' }, pr.voters.map(v => v.displayName).join(', '))),
			pr.recipeUrl ? h('a', { class: 'ft-recipe', href: pr.recipeUrl, target: '_blank', rel: 'noopener', title: 'Rezept im Kochbuch öffnen' }, '📖') : null,
			p.voting === false ? null : h('button', {
				class: 'ft-vote' + (pr.myVote ? ' mine' : ''),
				disabled: p.canEdit ? null : 'disabled',
				title: pr.voters.map(v => v.displayName).join(', ') || 'Noch keine Stimmen',
				'aria-pressed': pr.myVote ? 'true' : 'false',
				'aria-label': (pr.myVote ? 'Stimme zurücknehmen' : 'Dafür stimmen') + ', ' + pr.votes + ' Stimmen',
				onclick: () => act(async () => {
					await api(pr.myVote ? 'DELETE' : 'POST', fam() + '/proposals/' + pr.id + '/vote')
					await refresh()
				}),
			}, '👍 ' + pr.votes),
			p.canDecide && !pr.isDecided ? h('button', {
				class: 'ft-btn small primary',
				title: decided ? 'Zusätzlich zu den festgelegten Gerichten' : null,
				onclick: () => act(async () => {
					const r = await api('POST', fam() + '/decisions', { proposalId: pr.id, add: true })
					await refresh()
					toast((decided ? 'Dazugenommen' : 'Festgelegt') + ' – kommt mit „Einkaufsliste aktualisieren“ auf die Liste')
				}),
			}, decided ? 'Dazunehmen' : 'Festlegen') : null,
			pr.canDelete ? h('button', {
				class: 'ft-btn icon small danger',
				title: 'Vorschlag löschen',
				'aria-label': 'Vorschlag löschen',
				onclick: () => act(async () => {
					await api('DELETE', fam() + '/proposals/' + pr.id)
					await refresh()
				}),
			}, '✕') : null,
		)))
	}

	/** Vorschlagen – oder mit direct (nur Eltern) ein Gericht direkt festlegen */
	function renderProposeForm(day, meal, direct) {
		const more = decisionsOf(meal).length > 0
		let recipe = null
		let searchTimer = null
		const list = h('ul', { class: 'ft-suggest' })
		const input = h('input', {
			type: 'text',
			class: 'ft-input',
			placeholder: 'Gericht oder Rezept suchen …',
			'aria-label': 'Gericht für ' + day.weekday + ' ' + meal.name,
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
						toast((more ? 'Dazugenommen: ' : 'Eingetragen: ') + title)
						return
					}
					const r = await api('POST', fam() + '/proposals', body)
					state.openForm = null
					await refresh()
					if (!state.plan.canEdit) toast(r.merged ? 'Gab es schon – die Eltern entscheiden' : 'Vorgeschlagen – die Eltern entscheiden')
					else if (r.merged) toast('Gab es schon – deine Stimme wurde gezählt')
				})
			},
		},
		h('div', { class: 'ft-row' }, input,
			h('button', { class: 'ft-btn primary', type: 'submit' }, direct ? (more ? 'Dazunehmen' : 'Eintragen') : 'Vorschlagen'),
			h('button', { class: 'ft-btn', type: 'button', onclick: () => { state.openForm = null; render() } }, 'Abbrechen')),
		list)
	}

	// ----- Einkaufsliste -----

	function qtyText(it) {
		if (it.quantity === null) return ''
		if (it.display.have) return it.display.open + ' von ' + it.display.quantity
		return it.display.quantity
	}

	function categoryName(id) {
		const c = state.catalog && state.catalog.categories.find(x => x.id === id)
		return c ? c.icon + ' ' + c.name : ''
	}

	function categoryOrder(id) {
		const c = state.catalog && state.catalog.categories.find(x => x.id === id)
		return c ? c.order : 99
	}

	/** „2 l Milch“ → { qty: '2', unit: 'l', name: 'Milch' } (grob, für die Suche) */
	function splitQuick(text) {
		const m = text.match(/^\s*(\d+(?:[.,]\d+)?|\d+\/\d+|[½¼¾])\s*(kg|g|mg|l|ml|cl|dl|stk\.?|stück|pck\.?|dose|dosen|becher|bund|flasche|flaschen|glas|tüte|kiste|el|tl|x)?\.?\s+(.+)$/i)
		if (!m) return { qty: null, unit: null, name: text.trim() }
		return { qty: m[1], unit: m[2] && m[2].toLowerCase() !== 'x' ? m[2] : null, name: m[3].trim() }
	}

	async function addQuick(body, label) {
		const s = state.shopping
		if (!s.canAdd) { toast('Der Einkaufstermin ist vorbei. Nur noch Eltern können eintragen.', true); return }
		await act(async () => {
			const r = await api('POST', fam() + '/shopping/items', Object.assign({ listId: targetList() }, body))
			state.quick = ''
			state.quickResults = null
			state.keepQuickFocus = true
			await refresh()
			if (r.forwarded) { toast((label || r.name) + ' → Groceries „' + groceriesName(r.list) + '“'); return }
			if (r.listId !== undefined && state.shoppingList === null && r.listId !== 0) { toast((label || r.name) + ' → ' + listName(r.listId)); return }
			toast(r.merged ? r.name + ' stand schon auf der Liste' + (r.quantity !== null ? ' – jetzt ' + r.display.quantity : '') : (label || r.name) + ' eingetragen')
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
		return l ? ((l.icon ? l.icon + ' ' : '') + l.name) : ''
	}

	function groceriesName(l) {
		return (l && l.groceries && l.groceries.name) || (l ? l.name : 'Groceries')
	}

	function groceriesUrl() {
		return window.OC && typeof window.OC.generateUrl === 'function' ? window.OC.generateUrl('/apps/groceries/') : '/index.php/apps/groceries/'
	}

	function acceptToast(r, name) {
		if (r && r.forwarded) toast(name + ' → Groceries „' + groceriesName(r.list) + '“')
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
		}, label, linked ? h('span', { class: 'ft-chip-count', title: 'Liegt in Groceries' }, '↗') : count ? h('span', { class: 'ft-chip-count' }, String(count)) : null)
		return h('div', { class: 'ft-chips', role: 'toolbar', 'aria-label': 'Einkaufslisten' },
			chip(null, 'Alle', total),
			lists.map(l => chip(l.id, (l.icon ? l.icon + ' ' : '') + l.name, l.openCount, !!l.groceries)))
	}

	function suggestionBody(sug, typed) {
		const body = { name: sug.name, parse: false }
		const t = typed ? splitQuick(typed) : null
		if (t && t.qty) {
			body.quantity = t.qty
			if (t.unit) body.unit = t.unit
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
			.sort((a, b) => (categoryOrder(a.category) - categoryOrder(b.category)) || a.name.localeCompare(b.name, 'de'))
		const done = s.items.filter(i => i.done)
		const editing = open.concat(done).find(i => state.openForm === 'edit:' + i.id)
		const current = state.shoppingList === null ? null : shoppingLists().find(l => l.id === state.shoppingList)
		const multi = state.shoppingList === null && shoppingLists().length > 1
		const openSection = multi
			? shoppingLists().filter(l => !l.groceries).map(l => {
				const its = open.filter(i => i.listId === l.id)
				return its.length ? [h('div', { class: 'ft-list-head' }, (l.icon ? l.icon + ' ' : '') + l.name), renderGroupedTiles(its)] : null
			})
			: renderGroupedTiles(open)
		return h('div', { class: 'ft-shopping' },
			renderShoppingDeadline(),
			renderListTabs(),
			current && current.groceries ? h('section', { class: 'ft-card ft-groceries' },
				h('p', null, 'Diese Liste liegt in der App Groceries („' + groceriesName(current) + '“). Was du hier einträgst, kommt direkt dorthin.'),
				!current.groceries.available ? h('p', { class: 'ft-error' }, 'Groceries ist gerade nicht erreichbar. Eltern können die Verknüpfung in den Einstellungen lösen.') : null,
				h('a', { class: 'ft-btn small', href: groceriesUrl(), target: '_blank', rel: 'noopener' }, 'In Groceries öffnen ↗')) : null,
			renderSyncBar(s.planSync),
			s.canAdd ? renderQuickEntry() : h('p', { class: 'ft-hint' }, 'Der Einkaufstermin ist vorbei. Jetzt können nur noch Eltern etwas eintragen.'),
			h('div', { class: 'ft-quick-results', 'aria-live': 'polite' }, state.quick ? renderQuickResults() : null),
			h('section', { class: 'ft-section' },
				h('div', { class: 'ft-card-head' }, h('h3', null, 'Auf der Liste'), h('span', { class: 'ft-count' }, open.length ? open.length + ' offen · antippen zum Abhaken' : '')),
				open.length ? openSection : h('p', { class: 'ft-empty' }, current && current.groceries ? 'Die Artikel stehen in Groceries.' : 'Alles erledigt 🎉'),
				editing ? renderEditItem(editing) : null,
			),
			s.suggestions.length ? h('section', { class: 'ft-card ft-suggestions' },
				h('div', { class: 'ft-card-head' },
					h('h3', null, 'Aus dem Wochenplan – haben wir das schon?'),
					h('button', {
						class: 'ft-btn small',
						onclick: () => act(async () => { await api('POST', fam() + '/shopping/suggestions/accept-all', { listId: targetList() }); await refresh() }, 'Alle übernommen'),
					}, 'Alle übernehmen')),
				h('ul', { class: 'ft-items' }, (state.showAllSuggestions ? s.suggestions : s.suggestions.slice(0, 4)).map(renderSuggestion)),
				s.suggestions.length > 4 ? h('button', { class: 'ft-btn ghost small', onclick: () => { state.showAllSuggestions = !state.showAllSuggestions; render() } },
					state.showAllSuggestions ? 'Weniger anzeigen' : 'Alle ' + s.suggestions.length + ' anzeigen') : null,
			) : null,
			renderFrequent(),
			done.length ? h('section', { class: 'ft-section' },
				h('div', { class: 'ft-card-head' },
					h('h3', null, 'Erledigt'),
					h('span', { class: 'ft-actions' },
						h('button', { class: 'ft-btn ghost small', onclick: () => { state.showDone = !state.showDone; render() } },
							(state.showDone ? 'Ausblenden' : 'Anzeigen') + ' (' + done.length + ')'),
						h('button', {
							class: 'ft-btn small',
							onclick: () => act(async () => { await api('POST', fam() + '/shopping/clear-done'); await refresh() }, 'Erledigte entfernt'),
						}, 'Entfernen'))),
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
				title: it.done ? 'Wieder auf die Liste' : 'Abhaken' + (it.note ? ' – ' + it.note : '') + (it.source ? ' – ' + it.source : ''),
				'aria-label': it.name + (q ? ', ' + q : '') + (it.done ? ', erledigt – wieder auf die Liste' : ' – abhaken'),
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
				title: 'Bearbeiten',
				'aria-label': it.name + ' bearbeiten',
				onclick: () => { state.openForm = state.openForm === 'edit:' + it.id ? null : 'edit:' + it.id; render() },
			}, '✎'),
		)
	}

	function renderQuickEntry() {
		let timer = null
		const input = h('input', {
			type: 'search',
			class: 'ft-input ft-quick-input',
			placeholder: 'Was brauchen wir? z. B. Milch oder 2 l Milch',
			'aria-label': 'Artikel eintragen',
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
				const t = splitQuick(text)
				const exact = (state.quickResults || []).find(r => r.name.toLowerCase() === t.name.toLowerCase() && !r.onList)
				addQuick(exact ? suggestionBody(exact, text) : { name: text })
			},
		},
		h('span', { class: 'ft-quick-icon', 'aria-hidden': 'true' }, '＋'),
		input,
		h('button', { class: 'ft-btn primary', type: 'submit' }, 'Eintragen'))
	}

	function renderQuickResults() {
		const typed = state.quick || ''
		const t = splitQuick(typed)
		const res = state.quickResults || []
		const exists = res.some(r => r.name.toLowerCase() === t.name.toLowerCase())
		const tiles = []
		if (t.name && !exists) {
			tiles.push(h('button', {
				class: 'ft-tile new',
				onclick: () => addQuick({ name: typed.trim() }),
			},
			h('span', { class: 'ft-tile-icon', 'aria-hidden': 'true' }, '✚'),
			h('span', { class: 'ft-tile-name' }, '„' + t.name + '“'),
			h('span', { class: 'ft-tile-qty' }, t.qty ? (t.qty + ' ' + (t.unit || '')).trim() : 'neu eintragen')))
		}
		res.forEach(r => tiles.push(renderSuggestTile(r, typed)))
		return h('div', { class: 'ft-tiles ft-tiles-quick' }, tiles)
	}

	function renderSuggestTile(r, typed) {
		const body = suggestionBody(r, typed)
		const q = body.quantity !== undefined ? (num(Number(String(body.quantity).replace(',', '.'))) + ' ' + (body.unit || '')).trim() : ''
		return h('div', { class: 'ft-tile-wrap' },
			h('button', {
				class: 'ft-tile suggest' + (r.onList ? ' onlist' : '') + (r.source === 'history' ? ' known' : ''),
				title: r.onList ? 'Steht schon auf der Liste' : (r.useCount ? r.useCount + '× eingetragen' : 'Eintragen'),
				'aria-label': r.name + (q ? ', ' + q : '') + (r.onList ? ', steht schon auf der Liste' : ', eintragen'),
				onclick: () => {
					if (r.onList) { toast(r.name + ' steht schon auf der Liste'); return }
					addQuick(body, r.name)
				},
			},
			h('span', { class: 'ft-tile-icon', 'aria-hidden': 'true' }, r.icon),
			h('span', { class: 'ft-tile-name' }, r.name),
			q || r.onList ? h('span', { class: 'ft-tile-qty' }, r.onList ? '✓ auf der Liste' : q) : null),
			state.editFrequent && r.source === 'history' ? h('button', {
				class: 'ft-tile-edit danger',
				title: 'Aus den Vorschlägen entfernen',
				'aria-label': r.name + ' aus den Vorschlägen entfernen',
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
				h('h3', null, known ? 'Oft gekauft' : 'Schnell eintragen'),
				known ? h('button', { class: 'ft-btn ghost small', onclick: () => { state.editFrequent = !state.editFrequent; render() } }, state.editFrequent ? 'Fertig' : 'Bearbeiten') : null),
			h('div', { class: 'ft-tiles' }, list.map(r => renderSuggestTile(r, ''))),
		)
	}

	function renderShoppingDeadline() {
		const s = state.shopping
		const formOpen = state.openForm === 'deadline'
		let text
		const next = state.family && state.family.nextShopping
		if (!s.deadline) text = next ? '🛒 Nächster Einkauf: ' + when(next) : 'Kein Einkaufstermin – alle können eintragen.'
		else if (s.open) text = '🛒 Eintragen bis ' + when(s.deadline)
		else text = '🔒 Einkaufstermin vorbei (' + when(s.deadline) + ').' + (s.canSetDeadline ? '' : ' Nur noch Eltern können eintragen.')
		if (formOpen) {
			const input = h('input', { type: 'datetime-local', class: 'ft-input', value: toLocalInput(s.deadline), 'aria-label': 'Einkaufstermin', 'data-autofocus': true })
			return h('form', {
				class: 'ft-deadline ft-form',
				onsubmit: (e) => {
					e.preventDefault()
					act(async () => {
						state.shopping = await api('PUT', fam() + '/shopping/deadline', { deadline: input.value })
						state.openForm = null
						render()
					}, 'Einkaufstermin gesetzt')
				},
			}, h('div', { class: 'ft-row' }, h('label', null, 'Eintragen bis '), input,
				h('button', { class: 'ft-btn primary', type: 'submit' }, 'Speichern'),
				h('button', { class: 'ft-btn', type: 'button', onclick: () => { state.openForm = null; render() } }, 'Abbrechen')))
		}
		if (!s.deadline && !s.canSetDeadline && !next) return null
		return h('div', { class: 'ft-deadline compact' + (s.open ? '' : ' closed') },
			h('span', null, text),
			s.canSetDeadline ? h('span', { class: 'ft-actions' },
				h('button', { class: 'ft-btn small', onclick: () => { state.openForm = 'deadline'; render() } }, s.deadline ? 'Termin ändern' : 'Termin setzen'),
				s.deadline ? h('button', {
					class: 'ft-btn small',
					onclick: () => act(async () => { state.shopping = await api('PUT', fam() + '/shopping/deadline', { deadline: null }); render() }, 'Liste ohne Frist geöffnet'),
				}, 'Ohne Frist öffnen') : null,
			) : null,
		)
	}

	function renderSuggestion(it) {
		const formId = 'partial:' + it.id
		const main = h('div', { class: 'ft-item-main' },
			h('span', { class: 'ft-item-icon', 'aria-hidden': 'true' }, it.icon || '🛒'),
			h('span', { class: 'ft-item-name' }, it.name),
			it.quantity !== null ? h('span', { class: 'ft-qty' }, it.display.quantity) : null,
			it.note ? h('span', { class: 'ft-note' }, it.note) : null,
			it.source ? h('span', { class: 'ft-source' }, it.source) : null,
			it.isDish ? h('span', { class: 'ft-dish-hint' }, 'Gericht ohne Rezept – denk an die Zutaten und trag sie unten ein') : null,
		)
		if (it.isDish) {
			return h('li', { class: 'ft-item suggestion dish' }, main,
				h('div', { class: 'ft-item-actions' },
					h('button', {
						class: 'ft-btn small primary',
						onclick: () => act(async () => { const r = await api('POST', fam() + '/shopping/suggestions/' + it.id + '/accept', { listId: targetList() }); await refresh(); acceptToast(r, it.name) }),
					}, 'Auf die Liste'),
					h('button', {
						class: 'ft-btn small',
						title: 'Zutaten sind eingetragen oder schon da',
						onclick: () => act(async () => { await api('POST', fam() + '/shopping/suggestions/' + it.id + '/dismiss'); await refresh() }),
					}, 'Erledigt'),
				))
		}
		if (state.openForm === formId) {
			const input = h('input', { type: 'text', inputmode: 'decimal', class: 'ft-input narrow', placeholder: '0,5', 'aria-label': 'Wie viel ist noch da?', 'data-autofocus': true })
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
							else toast(r.removed ? 'Reicht schon – nichts auf die Liste' : 'Rest auf die Liste: ' + r.item.display.open)
						})
					},
				}, h('div', { class: 'ft-row' },
					h('label', null, 'Noch da:'), input, h('span', null, it.unit || ''),
					h('button', { class: 'ft-btn primary small', type: 'submit' }, 'Rest auf die Liste'),
					h('button', { class: 'ft-btn small', type: 'button', onclick: () => { state.openForm = null; render() } }, 'Abbrechen'))))
		}
		return h('li', { class: 'ft-item suggestion' }, main,
			h('div', { class: 'ft-item-actions' },
				h('button', {
					class: 'ft-btn small primary',
					onclick: () => act(async () => { const r = await api('POST', fam() + '/shopping/suggestions/' + it.id + '/accept', { listId: targetList() }); await refresh(); acceptToast(r, it.name) }),
				}, 'Brauchen wir'),
				it.quantity !== null ? h('button', { class: 'ft-btn small', onclick: () => { state.openForm = formId; render() } }, 'Teilweise da') : null,
				h('button', {
					class: 'ft-btn small',
					onclick: () => act(async () => { await api('POST', fam() + '/shopping/suggestions/' + it.id + '/dismiss'); await refresh() }),
				}, 'Haben wir'),
			))
	}

	function unitList() {
		return h('datalist', { id: 'ft-units' }, ['g', 'kg', 'ml', 'l', 'Stück', 'Pck.', 'Dose', 'Becher', 'Bund', 'Flasche', 'Glas', 'Tüte', 'Kiste', 'EL', 'TL'].map(u => h('option', { value: u })))
	}

	function renderEditItem(it) {
		const name = h('input', { type: 'text', class: 'ft-input', value: it.name, 'aria-label': 'Artikel', maxlength: '255', 'data-autofocus': true })
		const qty = h('input', { type: 'text', inputmode: 'decimal', class: 'ft-input narrow', value: num(it.quantity), placeholder: 'Menge', 'aria-label': 'Menge' })
		const unit = h('input', { type: 'text', class: 'ft-input narrow', value: it.unit || '', placeholder: 'Einheit', 'aria-label': 'Einheit', maxlength: '32', list: 'ft-units' })
		const have = h('input', { type: 'text', inputmode: 'decimal', class: 'ft-input narrow', value: num(it.haveQuantity), placeholder: 'Schon da', 'aria-label': 'Davon schon da' })
		const note = h('input', { type: 'text', class: 'ft-input', value: it.note || '', placeholder: 'Notiz', 'aria-label': 'Notiz', maxlength: '255' })
		const lists = shoppingLists()
		const listSel = lists.length > 1 ? h('select', { class: 'ft-input', 'aria-label': 'Liste' },
			lists.map(l => h('option', { value: l.id, selected: l.id === it.listId ? 'selected' : null }, (l.icon ? l.icon + ' ' : '') + l.name + (l.groceries ? ' (Groceries)' : '')))) : null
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
					if (r.forwarded) toast(it.name + ' → Groceries „' + groceriesName(r.list) + '“')
				})
			},
			onkeydown: (e) => { if (e.key === 'Escape') { state.openForm = null; render() } },
		},
		h('div', { class: 'ft-card-head' }, h('h3', null, (it.icon || '') + ' ' + it.name + ' bearbeiten'),
			it.source ? h('span', { class: 'ft-source' }, it.source) : null),
		h('div', { class: 'ft-row' }, name),
		h('div', { class: 'ft-row' }, qty, unit, have),
		h('div', { class: 'ft-row' }, note),
		listSel ? h('label', { class: 'ft-field' }, h('span', null, 'Liste'), listSel) : null,
		h('p', { class: 'ft-hint' }, '„Schon da“: Brauchen wir 1 l und sind noch 0,5 l da, steht nur der Rest auf der Liste.'),
		h('div', { class: 'ft-row' },
			h('button', { class: 'ft-btn primary small', type: 'submit' }, 'Speichern'),
			h('button', { class: 'ft-btn small', type: 'button', onclick: () => { state.openForm = null; render() } }, 'Abbrechen'),
			it.canDelete ? h('button', {
				class: 'ft-btn small danger',
				type: 'button',
				onclick: () => act(async () => { await api('DELETE', fam() + '/shopping/items/' + it.id); state.openForm = null; await refresh() }, 'Gelöscht'),
			}, 'Löschen') : null),
		unitList()))
	}

	// ----- Einstellungen -----

	function renderSettings() {
		const f = state.family
		const isParent = f.isParent
		const dis = isParent ? null : 'disabled'

		const nameInput = h('input', { type: 'text', class: 'ft-input', value: f.name, maxlength: '128', disabled: dis, 'aria-label': 'Name der Familie' })
		const meals = f.meals.slice()
		const mealList = h('div', { class: 'ft-meals' })
		const drawMeals = () => {
			mealList.innerHTML = ''
			meals.forEach((m, i) => mealList.appendChild(h('div', { class: 'ft-row' },
				h('input', { type: 'text', class: 'ft-input', value: m, maxlength: '40', disabled: dis, 'aria-label': 'Mahlzeit ' + (i + 1), oninput: (e) => { meals[i] = e.target.value } }),
				isParent && meals.length > 1 ? h('button', { class: 'ft-btn icon small', type: 'button', 'aria-label': 'Mahlzeit entfernen', onclick: () => { meals.splice(i, 1); drawMeals() } }, '✕') : null,
			)))
			if (isParent && meals.length < 6) {
				mealList.appendChild(h('button', { class: 'ft-btn ghost small', type: 'button', onclick: () => { meals.push(''); drawMeals() } }, '+ Mahlzeit'))
			}
		}
		drawMeals()
		const wd = h('select', { class: 'ft-input', disabled: dis, 'aria-label': 'Wochentag des Stichtags' },
			WEEKDAYS.map((n, i) => h('option', { value: i + 1, selected: f.voteDeadline.weekday === i + 1 ? 'selected' : null }, n)))
		const time = h('input', { type: 'time', class: 'ft-input narrow', value: f.voteDeadline.time, disabled: dis, 'aria-label': 'Uhrzeit des Stichtags' })
		const voting = h('input', { type: 'checkbox', checked: f.voting !== false, disabled: dis, onchange: () => { votingFields.hidden = !voting.checked } })
		const votingFields = h('div', { hidden: f.voting === false },
			h('div', { class: 'ft-field' }, h('span', null, 'Stichtag in der Vorwoche'), h('div', { class: 'ft-row' }, wd, time)),
			h('p', { class: 'ft-hint' }, 'Bis zum Stichtag können alle Gerichte vorschlagen und abstimmen, danach nur noch Eltern.'))
		const sday = f.shoppingDay
		const shopWd = h('select', { class: 'ft-input', disabled: dis, 'aria-label': 'Einkaufstag' },
			h('option', { value: '', selected: sday ? null : 'selected' }, 'Kein fester Tag'),
			WEEKDAYS.map((n, i) => h('option', { value: i + 1, selected: sday && sday.weekday === i + 1 ? 'selected' : null }, n)))
		const shopTime = h('input', { type: 'time', class: 'ft-input narrow', value: sday ? sday.time : '10:00', disabled: dis, 'aria-label': 'Uhrzeit des Einkaufs' })

		const general = h('form', {
			class: 'ft-card ft-form',
			onsubmit: (e) => {
				e.preventDefault()
				act(async () => {
					state.family = await api('PUT', fam(), {
						name: nameInput.value,
						meals: meals.map(m => m.trim()).filter(Boolean),
						voting: voting.checked,
						voteWeekday: Number(wd.value),
						voteTime: time.value,
						shoppingWeekday: shopWd.value ? Number(shopWd.value) : null,
						shoppingTime: shopWd.value ? (shopTime.value || '10:00') : null,
					})
					state.families = await api('GET', '/families')
					state.plan = null
					render()
				}, 'Gespeichert')
			},
		},
		h('h3', null, 'Familie'),
		h('label', { class: 'ft-field' }, h('span', null, 'Name'), nameInput),
		h('div', { class: 'ft-field' }, h('span', null, 'Mahlzeiten pro Tag (1–6)'), mealList),
		h('label', { class: 'ft-check-label' }, voting, 'Über Gerichte abstimmen'),
		h('p', { class: 'ft-hint' }, 'Ausgeschaltet tragen Eltern die Gerichte direkt ein, z. B. wenn ihr zu zweit plant.'),
		votingFields,
		h('div', { class: 'ft-field' }, h('span', null, 'Einkaufstag'), h('div', { class: 'ft-row' }, shopWd, shopTime)),
		h('p', { class: 'ft-hint' }, 'Wird in der App, auf der Einkaufsliste und im iPad-Anzeigemodus als „Nächster Einkauf“ gezeigt.'),
		isParent ? h('button', { class: 'ft-btn primary', type: 'submit' }, 'Speichern') : h('p', { class: 'ft-hint' }, 'Nur Eltern können die Einstellungen ändern.'),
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
		}, on ? 'Ist jetzt Elternteil' : 'Ist jetzt Kind')
		const list = h('ul', { class: 'ft-members' }, f.members.map(m => h('li', { class: 'ft-member' },
			h('span', { class: 'ft-member-name' }, m.displayName, m.uid === me ? h('span', { class: 'ft-hint' }, ' (du)') : null),
			m.isOwner
				? h('span', { class: 'ft-role' }, 'Elternteil · hat angelegt')
				: isParent
					? h('span', { class: 'ft-seg', role: 'group', 'aria-label': 'Rolle von ' + m.displayName },
						h('button', { class: 'ft-btn small' + (m.isParent ? ' primary' : ''), 'aria-pressed': m.isParent ? 'true' : 'false', onclick: () => { if (!m.isParent) setParent(m.uid, true) } }, 'Elternteil'),
						h('button', { class: 'ft-btn small' + (m.isParent ? '' : ' primary'), 'aria-pressed': m.isParent ? 'false' : 'true', onclick: () => { if (m.isParent) setParent(m.uid, false) } }, 'Kind'))
					: h('span', { class: 'ft-role' }, m.isParent ? 'Elternteil' : 'Kind'),
			(isParent && !m.isOwner) || (m.uid === me && !m.isOwner) ? h('button', {
				class: 'ft-btn icon small danger',
				title: m.uid === me ? 'Familie verlassen' : m.displayName + ' entfernen',
				'aria-label': m.uid === me ? 'Familie verlassen' : m.displayName + ' entfernen',
				onclick: () => {
					if (!window.confirm(m.uid === me ? 'Familie „' + f.name + '“ verlassen?' : m.displayName + ' aus der Familie entfernen?')) return
					act(async () => {
						const r = await api('DELETE', fam() + '/members/' + encodeURIComponent(m.uid))
						if (r.left) { state.familyId = null; store('family', null); await loadAll(); render() } else update(r)
					}, m.uid === me ? 'Familie verlassen' : 'Entfernt')
				},
			}, '✕') : null,
		)))
		const children = [h('h3', null, 'Mitglieder'), list]
		if (isParent) {
			const results = h('div', { class: 'ft-user-results', 'aria-live': 'polite' })
			let timer = null
			const search = h('input', {
				type: 'search', class: 'ft-input', placeholder: 'Name oder Konto suchen …', 'aria-label': 'Nextcloud-Konto suchen',
				oninput: (e) => {
					clearTimeout(timer)
					const q = e.target.value.trim()
					timer = setTimeout(async () => {
						results.textContent = ''
						if (q.length < 2) return
						try {
							const users = await api('GET', fam() + '/users?q=' + encodeURIComponent(q))
							if (!users.length) { results.appendChild(h('p', { class: 'ft-hint' }, 'Niemand gefunden.')); return }
							users.forEach(u => results.appendChild(h('div', { class: 'ft-row' },
								h('span', { class: 'ft-member-name' }, u.displayName, h('span', { class: 'ft-hint' }, ' ' + u.uid)),
								h('button', { class: 'ft-btn small primary', onclick: () => act(async () => update(await api('POST', fam() + '/members', { uid: u.uid })), u.displayName + ' ist dabei') }, '+ Kind'),
								h('button', { class: 'ft-btn small', onclick: () => act(async () => update(await api('POST', fam() + '/members', { uid: u.uid, isParent: true })), u.displayName + ' ist dabei') }, '+ Elternteil'))))
						} catch (err) { results.appendChild(h('p', { class: 'ft-error' }, err.message)) }
					}, 250)
				},
			})
			children.push(
				h('div', { class: 'ft-field' }, h('span', null, 'Mitglied hinzufügen'), search),
				results,
				h('p', { class: 'ft-hint' }, 'Jedes Mitglied braucht ein eigenes Nextcloud-Konto. Eine Nextcloud-Gruppe ist nicht nötig.'),
				f.groupId ? h('button', {
					class: 'ft-btn small',
					onclick: () => act(async () => {
						const r = await api('POST', fam() + '/members/import-group')
						update(r.family)
						toast(r.added ? r.added + ' aus der Gruppe übernommen' : 'Alle aus der Gruppe sind schon dabei')
					}),
				}, 'Neue Mitglieder aus Gruppe „' + f.groupId + '“ übernehmen') : null,
			)
		}
		return h('section', { class: 'ft-card' }, children)
	}

	/** Spitznamen: erscheinen statt der echten Namen im Anzeigemodus der iPad-App */
	function renderNicknames() {
		const f = state.family
		const children = [
			h('h3', null, 'Namen auf dem iPad'),
			h('p', null, 'Im Anzeigemodus der iOS-App (z. B. ein iPad an der Küchenwand) stehen nur Vornamen, oder ein Spitzname bzw. Emoji wie „🦊 Fuchs“.'),
		]
		if (!f.isParent) {
			children.push(h('p', { class: 'ft-hint' }, 'Spitznamen vergeben die Eltern.'))
			return h('section', { class: 'ft-card' }, children)
		}
		children.push(h('ul', { class: 'ft-members' }, f.members.map(m => {
			const input = h('input', { type: 'text', class: 'ft-input narrow', maxlength: '32', value: m.nickname || '', placeholder: m.displayName.split(/\s+/)[0], 'aria-label': 'Spitzname für ' + m.displayName })
			return h('li', { class: 'ft-member' },
				h('span', { class: 'ft-member-name' }, m.displayName),
				input,
				h('button', {
					class: 'ft-btn small',
					onclick: () => act(async () => {
						state.family = await api('PUT', fam() + '/members/' + encodeURIComponent(m.uid), { nickname: input.value.trim() || null })
						render()
					}, 'Gespeichert'),
				}, 'Speichern'))
		})))
		return h('section', { class: 'ft-card' }, children)
	}

	/** Einkaufslisten pro Geschäft, optional mit Groceries verknüpft (nur Eltern) */
	function renderListSettings() {
		const f = state.family
		const lists = (state.listAdmin || []).filter(l => !l.isMain)
		const g = state.groceries || { available: false, lists: [] }
		if (!f.isParent) {
			return lists.length ? h('section', { class: 'ft-card' }, h('h3', null, 'Einkaufslisten'),
				h('p', null, ['🛒 Einkaufsliste'].concat(lists.map(l => (l.icon ? l.icon + ' ' : '') + l.name)).join(' · ')),
				h('p', { class: 'ft-hint' }, 'Listen verwalten können die Eltern.')) : null
		}
		const reload = async () => {
			state.listAdmin = await api('GET', fam() + '/shopping/lists')
			render()
		}
		const form = (l) => {
			const icon = h('input', { type: 'text', class: 'ft-input narrow', value: l ? l.icon || '' : '', placeholder: '🏪', maxlength: '8', 'aria-label': 'Symbol' })
			const name = h('input', { type: 'text', class: 'ft-input', value: l ? l.name : '', placeholder: l ? '' : 'z. B. Drogerie, Bäcker, Markt', maxlength: '64', 'aria-label': 'Name der Liste', required: true })
			const cats = (state.catalog ? state.catalog.categories : []).map(c => {
				const box = h('input', { type: 'checkbox', value: c.id, checked: l && l.categories.includes(c.id) ? 'checked' : null })
				return { box, el: h('label', null, box, c.icon + ' ' + c.name) }
			})
			const gsel = g.available || (l && l.groceries) ? h('select', { class: 'ft-input', 'aria-label': 'Groceries-Liste' },
				h('option', { value: '' }, 'Nicht mit Groceries verknüpft'),
				g.lists.map(x => h('option', { value: x.id, selected: l && l.groceries && l.groceries.listId === x.id ? 'selected' : null }, '↗ ' + x.name)),
				l && l.groceries && !g.lists.some(x => x.id === l.groceries.listId) ? h('option', { value: l.groceries.listId, selected: 'selected' }, '↗ ' + (l.groceries.name || 'Groceries-Liste ' + l.groceries.listId)) : null) : null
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
					}, l ? 'Liste gespeichert' : 'Liste angelegt')
				},
			},
			h('div', { class: 'ft-row' }, icon, name),
			h('p', { class: 'ft-hint' }, 'Diese Kategorien landen von selbst auf der Liste:'),
			h('div', { class: 'ft-cat-picks' }, cats.map(c => c.el)),
			gsel ? h('label', { class: 'ft-field' }, h('span', null, 'Groceries'), gsel) : null,
			h('div', { class: 'ft-row' },
				h('button', { class: 'ft-btn primary small', type: 'submit' }, l ? 'Speichern' : 'Liste anlegen'),
				h('button', { class: 'ft-btn small', type: 'button', onclick: () => { state.openForm = null; render() } }, 'Abbrechen'),
				l ? h('button', {
					class: 'ft-btn small danger', type: 'button',
					onclick: () => act(async () => { await api('DELETE', fam() + '/shopping/lists/' + l.id); state.openForm = null; await reload() }, 'Liste gelöscht, ihre Artikel stehen jetzt auf der Einkaufsliste'),
				}, 'Liste löschen') : null))
		}
		return h('section', { class: 'ft-card' },
			h('h3', null, 'Einkaufslisten'),
			h('p', { class: 'ft-hint' }, 'Eine Liste pro Geschäft. Neue Artikel landen nach ihrer Kategorie auf der passenden Liste, sonst auf der Einkaufsliste. Ist eine Liste mit Groceries verknüpft, kommen ihre Artikel direkt dorthin.'),
			!g.available ? h('p', { class: 'ft-hint' }, 'Tipp: Mit der Nextcloud-App „Groceries“ lassen sich Listen auch dorthin schicken.') : null,
			h('ul', { class: 'ft-lists-admin' },
				h('li', null, '🛒 Einkaufsliste', h('span', { class: 'ft-hint' }, ' · alles andere')),
				lists.map((l, i) => h('li', null, state.openForm === 'list:' + l.id ? form(l) : h('div', { class: 'ft-row' },
					h('span', { style: 'flex:1' }, (l.icon ? l.icon + ' ' : '') + l.name,
						l.categories.length ? h('span', { class: 'ft-hint' }, ' · ' + l.categories.map(c => categoryName(c)).join(', ')) : null,
						l.groceries ? h('span', { class: 'ft-hint' }, ' · ↗ Groceries „' + (l.groceries.name || l.groceries.listId) + '“') : null),
					i > 0 ? h('button', {
						class: 'ft-btn icon small', title: 'Nach oben', 'aria-label': l.name + ' nach oben',
						onclick: () => act(async () => {
							const prev = lists[i - 1]
							await api('PUT', fam() + '/shopping/lists/' + l.id, { position: prev.position })
							await api('PUT', fam() + '/shopping/lists/' + prev.id, { position: l.position === prev.position ? prev.position + 1 : l.position })
							await reload()
						}),
					}, '↑') : null,
					h('button', { class: 'ft-btn small', onclick: () => { state.openForm = 'list:' + l.id; render() } }, 'Bearbeiten'))))),
			state.openForm === 'list:new' ? form(null) : h('button', { class: 'ft-btn ghost', onclick: () => { state.openForm = 'list:new'; render() } }, '+ Liste anlegen'),
		)
	}

	function renderCookbookSettings() {
		const c = state.family.cookbook
		const f = state.family
		const children = [
			h('h3', null, 'Kochbuch'),
			h('p', null, c.isMine ? 'Die Rezepte kommen aus deinem Kochbuch.' : 'Die Rezepte kommen aus dem Kochbuch von ' + c.ownerDisplayName + '.'),
			!c.available ? h('p', { class: 'ft-error' }, 'Der Rezeptordner wurde nicht gefunden.' + (c.isMine ? ' Prüfe den Ordner unten.' : '')) : null,
			!c.cookbookAppEnabled ? h('p', { class: 'ft-hint' }, 'Die App „Kochbuch“ ist für dich nicht aktiv. Die Suche funktioniert trotzdem, nur der Link 📖 öffnet dann nichts.') : null,
		]
		if (c.isMine) {
			const folder = h('input', { type: 'text', class: 'ft-input', value: c.folder || '', 'aria-label': 'Rezeptordner' })
			children.push(h('form', {
				class: 'ft-form',
				onsubmit: (e) => {
					e.preventDefault()
					act(async () => {
						state.family.cookbook = await api('PUT', fam() + '/cookbook', { folder: folder.value.trim() || null })
						render()
					}, 'Ordner gespeichert')
				},
			},
			h('label', { class: 'ft-field' }, h('span', null, 'Rezeptordner'), folder),
			h('div', { class: 'ft-row' },
				h('button', { class: 'ft-btn primary', type: 'submit', disabled: f.isParent ? null : 'disabled' }, 'Ordner speichern'),
				c.customFolder ? h('button', {
					class: 'ft-btn', type: 'button',
					onclick: () => act(async () => { state.family.cookbook = await api('PUT', fam() + '/cookbook', { folder: null }); render() }, 'Ordner aus Kochbuch-Einstellung'),
				}, 'Ordner aus der Kochbuch-App verwenden') : null),
			))
		} else if (f.isParent) {
			children.push(h('button', {
				class: 'ft-btn',
				onclick: () => act(async () => { state.family.cookbook = await api('PUT', fam() + '/cookbook', { use: 'mine' }); render() }, 'Dein Kochbuch wird verwendet'),
			}, 'Mein Kochbuch verwenden'))
		}
		return h('section', { class: 'ft-card' }, children)
	}

	function renderMobileInfo() {
		const server = window.location.origin + ((window.OC && window.OC.webroot) || '')
		return h('section', { class: 'ft-card' },
			h('h3', null, 'Familytable auf dem Handy'),
			h('p', null, 'In der iOS-App als Server eintragen: ', h('code', null, server)),
			h('p', { class: 'ft-hint' }, 'Die Anmeldung läuft über den normalen Nextcloud-Login. Die App bekommt dabei ein eigenes App-Passwort, das du unter Persönliche Einstellungen → Sicherheit jederzeit widerrufen kannst.'),
		)
	}

	function renderFamilyAdmin() {
		const f = state.family
		return h('section', { class: 'ft-card' },
			h('h3', null, 'Weitere Familie'),
			h('p', { class: 'ft-hint' }, 'Patchwork? Du kannst in mehreren Familien sein und oben umschalten.'),
			renderCreateFamily(false),
			f.isOwner ? h('div', { class: 'ft-danger-zone' },
				h('button', {
					class: 'ft-btn danger',
					onclick: () => {
						if (!window.confirm('Familie „' + f.name + '“ mit Wochenplan und Einkaufsliste endgültig löschen? Eine verknüpfte Nextcloud-Gruppe bleibt bestehen.')) return
						act(async () => {
							await api('DELETE', fam())
							state.familyId = null
							store('family', null)
							state.tab = 'plan'
							await loadAll()
							render()
						}, 'Familie gelöscht')
					},
				}, 'Familie löschen')) : null,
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
			root.appendChild(h('p', { class: 'ft-error' }, 'Familytable konnte nicht geladen werden: ' + e.message))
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
