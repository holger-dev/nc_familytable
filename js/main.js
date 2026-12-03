/**
 * Familientisch – Oberfläche in reinem JavaScript ohne Build-Schritt.
 * Spricht dieselbe JSON-API wie die iOS-App (siehe docs/API.md).
 */
(function () {
	'use strict'

	const APP = 'familientisch'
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
		groups: [],
		showDone: false,
		openForm: null, // z. B. 'propose:2026-12-07:1', 'edit:12', 'partial:5', 'add-details'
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
		state.family = await api('GET', fam())
		await loadTab()
	}

	async function loadTab() {
		if (state.tab === 'plan') {
			state.plan = await api('GET', fam() + '/plan' + (state.week ? '?week=' + encodeURIComponent(state.week) : ''))
			state.week = state.plan.week
		} else if (state.tab === 'shopping') {
			state.shopping = await api('GET', fam() + '/shopping')
			state.family.counts = state.shopping.counts
		} else if (state.tab === 'settings') {
			state.groups = await api('GET', '/groups')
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
		const groups = state.groups || []
		return h('div', { class: 'ft-setup' },
			h('h2', null, 'Willkommen beim Familientisch'),
			h('p', null, 'Eine Familie ist eine Nextcloud-Gruppe. Alle Mitglieder der Gruppe gehören dazu, jedes Kind braucht ein eigenes Nextcloud-Konto. Wer die Familie anlegt, wird automatisch Elternteil.'),
			groups.length === 0
				? h('p', { class: 'ft-hint' }, 'Du bist in keiner passenden Gruppe. Bitte die Nextcloud-Verwaltung, eine Gruppe für eure Familie anzulegen und alle Familienmitglieder hinzuzufügen.')
				: h('div', { class: 'ft-groups' },
					h('p', null, 'Aus welcher Gruppe soll die Familie entstehen?'),
					groups.map(g => h('button', {
						class: 'ft-btn primary',
						onclick: () => act(async () => {
							const f = await api('POST', '/families', { groupId: g.id })
							state.familyId = f.id
							store('family', f.id)
							await loadAll()
							render()
						}, 'Familie angelegt'),
					}, g.displayName + ' (' + g.memberCount + ' Mitglieder)'))),
			state.error ? h('p', { class: 'ft-error' }, state.error) : null,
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
		const goWeek = (w) => act(async () => { state.week = w; state.openForm = null; await refresh() })
		return h('div', { class: 'ft-plan' },
			h('div', { class: 'ft-weeknav' },
				h('button', { class: 'ft-btn icon', title: 'Vorige Woche', 'aria-label': 'Vorige Woche', onclick: () => goWeek(p.previousWeek) }, '‹'),
				h('div', { class: 'ft-weektitle' },
					h('strong', null, 'KW ' + p.weekNumber),
					h('span', null, ' · ' + dm(p.start) + '–' + dm(p.end) + parseDate(p.end).getFullYear()),
				),
				h('button', { class: 'ft-btn icon', title: 'Nächste Woche', 'aria-label': 'Nächste Woche', onclick: () => goWeek(p.nextWeek) }, '›'),
				p.week !== p.currentWeek ? h('button', { class: 'ft-btn', onclick: () => goWeek(p.currentWeek) }, 'Heute') : null,
			),
			h('p', { class: 'ft-deadline' + (p.votingOpen ? '' : ' closed') },
				p.votingOpen
					? 'Vorschläge und Abstimmung bis ' + when(p.voteDeadline)
					: 'Abstimmung beendet (' + when(p.voteDeadline) + ').' + (p.canDecide ? ' Als Elternteil kannst du weiter ändern.' : ' Jetzt können nur noch Eltern etwas ändern.'),
			),
			!p.votingOpen && !p.canDecide && p.week === p.currentWeek
				? h('p', null, h('button', { class: 'ft-btn primary', onclick: () => goWeek(p.nextWeek) }, 'Für nächste Woche vorschlagen ›'))
				: null,
			h('div', { class: 'ft-days' }, p.days.map(renderDay)),
		)
	}

	function renderDay(day) {
		return h('section', { class: 'ft-day' + (day.isToday ? ' today' : ''), id: 'day-' + day.date },
			h('h3', null, day.weekday, h('span', { class: 'ft-date' }, ' ' + dm(day.date)), day.isToday ? h('span', { class: 'ft-today' }, 'Heute') : null),
			day.meals.map(meal => renderMeal(day, meal)),
		)
	}

	function renderMeal(day, meal) {
		const p = state.plan
		const formId = 'propose:' + day.date + ':' + meal.index
		const d = meal.decision
		return h('div', { class: 'ft-meal' + (d ? ' decided' : '') },
			h('div', { class: 'ft-meal-head' }, h('span', { class: 'ft-meal-name' }, meal.name)),
			d ? h('div', { class: 'ft-decision' },
				h('span', { class: 'ft-check', 'aria-hidden': 'true' }, '✓'),
				h('span', { class: 'ft-decision-title' }, d.title),
				d.recipeUrl ? h('a', { class: 'ft-recipe', href: d.recipeUrl, target: '_blank', rel: 'noopener', title: 'Rezept im Kochbuch öffnen' }, '📖') : null,
				p.canDecide ? h('button', {
					class: 'ft-btn small',
					onclick: () => act(async () => {
						await api('DELETE', fam() + '/decisions/' + d.date + '/' + d.meal)
						await refresh()
					}, 'Festlegung aufgehoben'),
				}, 'Ändern') : null,
			) : null,
			meal.proposals.length && d
				? h('details', { class: 'ft-more' }, h('summary', null, meal.proposals.length + (meal.proposals.length === 1 ? ' Vorschlag' : ' Vorschläge')), renderProposals(meal))
				: renderProposals(meal),
			!d && p.canEdit
				? (state.openForm === formId ? renderProposeForm(day, meal) : h('button', { class: 'ft-btn ghost', onclick: () => { state.openForm = formId; render() } }, '+ Vorschlag'))
				: null,
		)
	}

	function renderProposals(meal) {
		if (!meal.proposals.length) return meal.decision ? null : h('p', { class: 'ft-empty' }, 'Noch keine Vorschläge')
		const p = state.plan
		return h('ul', { class: 'ft-proposals' }, meal.proposals.map(pr => h('li', { class: 'ft-proposal' + (pr.isLeader ? ' leader' : '') },
			h('span', { class: 'ft-proposal-title', title: 'Vorgeschlagen von ' + pr.createdByDisplayName }, pr.title),
			pr.recipeUrl ? h('a', { class: 'ft-recipe', href: pr.recipeUrl, target: '_blank', rel: 'noopener', title: 'Rezept im Kochbuch öffnen' }, '📖') : null,
			h('button', {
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
			p.canDecide && !meal.decision ? h('button', {
				class: 'ft-btn small primary',
				onclick: () => act(async () => {
					const r = await api('POST', fam() + '/decisions', { proposalId: pr.id })
					await refresh()
					toast(r.suggestionsAdded ? 'Festgelegt – ' + r.suggestionsAdded + ' Zutaten als Vorschlag auf der Einkaufsliste' : 'Festgelegt')
				}),
			}, 'Festlegen') : null,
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

	function renderProposeForm(day, meal) {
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
					const r = await api('POST', fam() + '/proposals', body)
					state.openForm = null
					await refresh()
					if (r.merged) toast('Gab es schon – deine Stimme wurde gezählt')
				})
			},
		},
		h('div', { class: 'ft-row' }, input,
			h('button', { class: 'ft-btn primary', type: 'submit' }, 'Vorschlagen'),
			h('button', { class: 'ft-btn', type: 'button', onclick: () => { state.openForm = null; render() } }, 'Abbrechen')),
		list)
	}

	// ----- Einkaufsliste -----

	function qtyText(it) {
		if (it.quantity === null) return ''
		if (it.display.have) return it.display.open + ' (von ' + it.display.quantity + ', ' + it.display.have + ' da)'
		return it.display.quantity
	}

	function renderShopping() {
		const s = state.shopping
		const open = s.items.filter(i => !i.done)
		const done = s.items.filter(i => i.done)
		return h('div', { class: 'ft-shopping' },
			renderShoppingDeadline(),
			s.suggestions.length ? h('section', { class: 'ft-card ft-suggestions' },
				h('div', { class: 'ft-card-head' },
					h('h3', null, 'Aus dem Wochenplan – haben wir das schon?'),
					h('button', {
						class: 'ft-btn small',
						onclick: () => act(async () => { await api('POST', fam() + '/shopping/suggestions/accept-all'); await refresh() }, 'Alle übernommen'),
					}, 'Alle übernehmen')),
				h('ul', { class: 'ft-items' }, s.suggestions.map(renderSuggestion)),
			) : null,
			h('section', { class: 'ft-card' },
				h('div', { class: 'ft-card-head' }, h('h3', null, 'Einkaufsliste'), h('span', { class: 'ft-count' }, open.length + ' offen')),
				s.canAdd ? renderAddForm() : h('p', { class: 'ft-hint' }, 'Der Einkaufstermin ist vorbei. Jetzt können nur noch Eltern etwas eintragen.'),
				open.length ? h('ul', { class: 'ft-items' }, open.map(renderItem)) : h('p', { class: 'ft-empty' }, 'Die Liste ist leer.'),
				done.length ? h('div', { class: 'ft-done-bar' },
					h('button', { class: 'ft-btn ghost', onclick: () => { state.showDone = !state.showDone; render() } },
						(state.showDone ? 'Erledigte ausblenden' : 'Erledigte anzeigen') + ' (' + done.length + ')'),
					h('button', {
						class: 'ft-btn small',
						onclick: () => act(async () => { await api('POST', fam() + '/shopping/clear-done'); await refresh() }, 'Erledigte entfernt'),
					}, 'Erledigte entfernen'),
				) : null,
				done.length && state.showDone ? h('ul', { class: 'ft-items done' }, done.map(renderItem)) : null,
			),
		)
	}

	function renderShoppingDeadline() {
		const s = state.shopping
		const formOpen = state.openForm === 'deadline'
		let text
		if (!s.deadline) text = 'Kein Einkaufstermin – alle können eintragen.'
		else if (s.open) text = 'Eintragen bis ' + when(s.deadline)
		else text = 'Einkaufstermin vorbei (' + when(s.deadline) + ').' + (s.canSetDeadline ? '' : ' Nur noch Eltern können eintragen.')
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
		return h('div', { class: 'ft-deadline' + (s.open ? '' : ' closed') },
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
			h('span', { class: 'ft-item-name' }, it.name),
			it.quantity !== null ? h('span', { class: 'ft-qty' }, it.display.quantity) : null,
			it.note ? h('span', { class: 'ft-note' }, it.note) : null,
			it.source ? h('span', { class: 'ft-source' }, it.source) : null,
		)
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
							const r = await api('POST', fam() + '/shopping/suggestions/' + it.id + '/accept', { haveQuantity: v })
							state.openForm = null
							await refresh()
							toast(r.removed ? 'Reicht schon – nichts auf die Liste' : 'Rest auf die Liste: ' + r.item.display.open)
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
					onclick: () => act(async () => { await api('POST', fam() + '/shopping/suggestions/' + it.id + '/accept'); await refresh() }),
				}, 'Brauchen wir'),
				it.quantity !== null ? h('button', { class: 'ft-btn small', onclick: () => { state.openForm = formId; render() } }, 'Teilweise da') : null,
				h('button', {
					class: 'ft-btn small',
					onclick: () => act(async () => { await api('POST', fam() + '/shopping/suggestions/' + it.id + '/dismiss'); await refresh() }),
				}, 'Haben wir'),
			))
	}

	function renderAddForm() {
		const details = state.openForm === 'add-details'
		const name = h('input', { type: 'text', class: 'ft-input', placeholder: details ? 'Artikel' : 'Artikel, z. B. „1 l Milch“', 'aria-label': 'Artikel', maxlength: '255', 'data-autofocus': details ? true : null })
		const qty = h('input', { type: 'text', inputmode: 'decimal', class: 'ft-input narrow', placeholder: 'Menge', 'aria-label': 'Menge' })
		const unit = h('input', { type: 'text', class: 'ft-input narrow', placeholder: 'Einheit', 'aria-label': 'Einheit', maxlength: '32', list: 'ft-units' })
		const have = h('input', { type: 'text', inputmode: 'decimal', class: 'ft-input narrow', placeholder: 'Schon da', 'aria-label': 'Davon schon da' })
		const note = h('input', { type: 'text', class: 'ft-input', placeholder: 'Notiz', 'aria-label': 'Notiz', maxlength: '255' })
		return h('form', {
			class: 'ft-form ft-add',
			onsubmit: (e) => {
				e.preventDefault()
				if (!name.value.trim()) return
				const body = { name: name.value.trim() }
				if (details) {
					if (qty.value.trim()) body.quantity = qty.value.trim()
					if (unit.value.trim()) body.unit = unit.value.trim()
					if (have.value.trim()) body.haveQuantity = have.value.trim()
					if (note.value.trim()) body.note = note.value.trim()
				}
				act(async () => {
					await api('POST', fam() + '/shopping/items', body)
					await refresh()
					const again = root.querySelector('.ft-add input')
					if (again) again.focus()
				})
			},
		},
		h('div', { class: 'ft-row' }, name,
			h('button', { class: 'ft-btn primary', type: 'submit' }, 'Eintragen'),
			h('button', { class: 'ft-btn ghost small', type: 'button', 'aria-expanded': details ? 'true' : 'false', onclick: () => { state.openForm = details ? null : 'add-details'; render() } }, details ? 'Weniger' : 'Menge …')),
		details ? h('div', { class: 'ft-row' }, qty, unit, have, note) : null,
		details ? h('p', { class: 'ft-hint' }, '„Schon da“: Wenn wir 1 l brauchen und noch 0,5 l da sind, kommt nur der Rest auf die Liste.') : null,
		unitList())
	}

	function unitList() {
		return h('datalist', { id: 'ft-units' }, ['g', 'kg', 'ml', 'l', 'Stück', 'Pck.', 'Dose', 'Becher', 'Bund', 'Flasche', 'Glas', 'EL', 'TL'].map(u => h('option', { value: u })))
	}

	function renderItem(it) {
		const formId = 'edit:' + it.id
		if (state.openForm === formId) return renderEditItem(it)
		return h('li', { class: 'ft-item' + (it.done ? ' done' : '') },
			h('label', { class: 'ft-check-label' },
				h('input', {
					type: 'checkbox',
					checked: it.done,
					'aria-label': it.name + (it.done ? ' wieder offen' : ' abhaken'),
					onchange: () => act(async () => { await api('PATCH', fam() + '/shopping/items/' + it.id, { done: !it.done }); await refresh() }),
				}),
			),
			h('button', { class: 'ft-item-main ft-linklike', title: 'Bearbeiten', onclick: () => { state.openForm = formId; render() } },
				h('span', { class: 'ft-item-name' }, it.name),
				it.quantity !== null ? h('span', { class: 'ft-qty' + (it.haveQuantity ? ' partial' : '') }, qtyText(it)) : null,
				it.note ? h('span', { class: 'ft-note' }, it.note) : null,
				it.source ? h('span', { class: 'ft-source' }, it.source) : null,
			),
			it.canDelete ? h('button', {
				class: 'ft-btn icon small danger',
				title: 'Löschen',
				'aria-label': it.name + ' löschen',
				onclick: () => act(async () => { await api('DELETE', fam() + '/shopping/items/' + it.id); await refresh() }),
			}, '✕') : null,
		)
	}

	function renderEditItem(it) {
		const name = h('input', { type: 'text', class: 'ft-input', value: it.name, 'aria-label': 'Artikel', maxlength: '255', 'data-autofocus': true })
		const qty = h('input', { type: 'text', inputmode: 'decimal', class: 'ft-input narrow', value: num(it.quantity), placeholder: 'Menge', 'aria-label': 'Menge' })
		const unit = h('input', { type: 'text', class: 'ft-input narrow', value: it.unit || '', placeholder: 'Einheit', 'aria-label': 'Einheit', maxlength: '32', list: 'ft-units' })
		const have = h('input', { type: 'text', inputmode: 'decimal', class: 'ft-input narrow', value: num(it.haveQuantity), placeholder: 'Schon da', 'aria-label': 'Davon schon da' })
		const note = h('input', { type: 'text', class: 'ft-input', value: it.note || '', placeholder: 'Notiz', 'aria-label': 'Notiz', maxlength: '255' })
		return h('li', { class: 'ft-item editing' }, h('form', {
			class: 'ft-form',
			onsubmit: (e) => {
				e.preventDefault()
				act(async () => {
					await api('PATCH', fam() + '/shopping/items/' + it.id, {
						name: name.value, quantity: qty.value.trim() || null, unit: unit.value.trim() || null,
						haveQuantity: have.value.trim() || null, note: note.value.trim() || null,
					})
					state.openForm = null
					await refresh()
				})
			},
			onkeydown: (e) => { if (e.key === 'Escape') { state.openForm = null; render() } },
		},
		h('div', { class: 'ft-row' }, name),
		h('div', { class: 'ft-row' }, qty, unit, have, note),
		h('div', { class: 'ft-row' },
			h('button', { class: 'ft-btn primary small', type: 'submit' }, 'Speichern'),
			h('button', { class: 'ft-btn small', type: 'button', onclick: () => { state.openForm = null; render() } }, 'Abbrechen')),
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
		h('div', { class: 'ft-field' }, h('span', null, 'Stichtag in der Vorwoche'), h('div', { class: 'ft-row' }, wd, time)),
		h('p', { class: 'ft-hint' }, 'Bis zum Stichtag können alle Gerichte vorschlagen und abstimmen, danach nur noch Eltern.'),
		isParent ? h('button', { class: 'ft-btn primary', type: 'submit' }, 'Speichern') : h('p', { class: 'ft-hint' }, 'Nur Eltern können die Einstellungen ändern.'),
		)

		const parentBoxes = {}
		const members = h('form', {
			class: 'ft-card ft-form',
			onsubmit: (e) => {
				e.preventDefault()
				act(async () => {
					const parents = Object.entries(parentBoxes).filter(([, cb]) => cb.checked).map(([uid]) => uid)
					state.family = await api('PUT', fam() + '/parents', { parents })
					render()
				}, 'Eltern gespeichert')
			},
		},
		h('h3', null, 'Mitglieder'),
		h('ul', { class: 'ft-members' }, f.members.map(m => {
			const cb = h('input', { type: 'checkbox', checked: m.isParent, disabled: (!isParent || m.isOwner) ? 'disabled' : null })
			parentBoxes[m.uid] = cb
			return h('li', null, h('label', null, cb, ' ', m.displayName, m.isOwner ? h('span', { class: 'ft-hint' }, ' (hat die Familie angelegt)') : null))
		})),
		h('p', { class: 'ft-hint' }, 'Angehakt = Elternteil. Neue Mitglieder kommen über die Nextcloud-Gruppe „' + f.groupId + '“ dazu.'),
		isParent ? h('button', { class: 'ft-btn primary', type: 'submit' }, 'Eltern speichern') : null,
		)

		return h('div', { class: 'ft-settings' }, general, members, renderCookbookSettings(), renderMobileInfo(), renderFamilyAdmin())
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
			h('h3', null, 'Familientisch auf dem Handy'),
			h('p', null, 'In der iOS-App als Server eintragen: ', h('code', null, server)),
			h('p', { class: 'ft-hint' }, 'Die Anmeldung läuft über den normalen Nextcloud-Login. Die App bekommt dabei ein eigenes App-Passwort, das du unter Persönliche Einstellungen → Sicherheit jederzeit widerrufen kannst.'),
		)
	}

	function renderFamilyAdmin() {
		const f = state.family
		const groups = state.groups || []
		return h('section', { class: 'ft-card' },
			h('h3', null, 'Weitere Familie'),
			groups.length
				? h('div', null, h('p', { class: 'ft-hint' }, 'Patchwork? Du kannst in mehreren Familien sein und oben umschalten.'),
					groups.map(g => h('button', {
						class: 'ft-btn',
						onclick: () => act(async () => {
							const nf = await api('POST', '/families', { groupId: g.id })
							state.familyId = nf.id
							store('family', nf.id)
							state.tab = 'plan'
							state.week = null
							await loadAll()
							render()
						}, 'Familie angelegt'),
					}, 'Familie aus „' + g.displayName + '“ anlegen')))
				: h('p', { class: 'ft-hint' }, 'Du bist in keiner weiteren Gruppe ohne Familie.'),
			f.isOwner ? h('div', { class: 'ft-danger-zone' },
				h('button', {
					class: 'ft-btn danger',
					onclick: () => {
						if (!window.confirm('Familie „' + f.name + '“ mit Wochenplan und Einkaufsliste endgültig löschen? Die Nextcloud-Gruppe bleibt bestehen.')) return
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
		root = document.getElementById('familientisch')
		if (!root) return
		const savedTab = store('tab')
		if (['plan', 'shopping', 'settings'].includes(savedTab)) state.tab = savedTab
		try {
			await loadAll()
		} catch (e) {
			root.innerHTML = ''
			root.appendChild(h('p', { class: 'ft-error' }, 'Familientisch konnte nicht geladen werden: ' + e.message))
			return
		}
		render()
		pollTimer = setInterval(poll, POLL_MS)
		document.addEventListener('visibilitychange', () => { if (!document.hidden) poll() })
	}

	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start)
	else start()
})()
