/**
 * Familytable – Kühlschrank-Anzeige (öffentlich über geheimen Link).
 * Zeigt Wochenplan, laufende Abstimmung und Einkaufsliste groß an
 * und lädt sich regelmäßig neu. Abstimmen: erst Namen antippen, dann Gericht.
 */
(function () {
	'use strict'

	const WD_SHORT = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So']
	const WD_LONG = ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag']
	const PICK_TIMEOUT_MS = 90000 // Auswahl der Person verfällt, damit niemand aus Versehen für andere abstimmt
	const RELOAD_PAGE_MS = 6 * 3600 * 1000 // ab und zu die ganze Seite neu laden (neue App-Version)

	const base = window.location.pathname.replace(/\/+$/, '')
	const KEY_STORE = 'familytable-display-key:' + base.split('/').pop()
	const state = { data: null, error: null, voter: null, busy: false, flash: null, needPin: false, pin: '', pinError: null }
	let root = null
	let refreshTimer = null
	let pickTimer = null
	let flashTimer = null

	function h(tag, attrs, ...children) {
		const el = document.createElement(tag)
		for (const [k, v] of Object.entries(attrs || {})) {
			if (v === null || v === undefined || v === false) continue
			if (k === 'class') el.className = v
			else if (k.startsWith('on')) el.addEventListener(k.slice(2), v)
			else el.setAttribute(k, v === true ? '' : v)
		}
		for (const c of children.flat()) {
			if (c === null || c === undefined || c === false) continue
			el.appendChild(typeof c === 'string' || typeof c === 'number' ? document.createTextNode(String(c)) : c)
		}
		return el
	}

	async function request(method, path, body) {
		const opts = { method, headers: { Accept: 'application/json' }, credentials: 'omit' }
		const key = storedKey()
		if (key) opts.headers['X-Familytable-Key'] = key
		if (body !== undefined) {
			opts.headers['Content-Type'] = 'application/json'
			opts.headers['X-Familytable-Display'] = '1'
			opts.body = JSON.stringify(body)
		}
		const res = await fetch(base + path, opts)
		let data = null
		try { data = await res.json() } catch (e) { data = null }
		if (!res.ok) {
			const err = new Error((data && data.error) || ('Fehler ' + res.status))
			err.status = res.status
			err.pinRequired = !!(data && data.pinRequired)
			throw err
		}
		return data
	}

	function storedKey(value) {
		try {
			if (value === undefined) return window.localStorage.getItem(KEY_STORE)
			if (value === null) window.localStorage.removeItem(KEY_STORE)
			else window.localStorage.setItem(KEY_STORE, value)
		} catch (e) { /* privater Modus: PIN bei jedem Laden */ }
		return null
	}

	async function load() {
		if (state.needPin) return
		try {
			state.data = await request('GET', '/data')
			state.error = null
		} catch (e) {
			if (e.pinRequired) {
				storedKey(null)
				state.needPin = true
				state.data = null
				render()
				return
			}
			state.error = e.status === 404 ? 'Dieser Link gilt nicht mehr. Eltern finden den neuen Link in den Familytable-Einstellungen.' : 'Keine Verbindung – nächster Versuch gleich.'
		}
		render()
		schedule()
	}

	function schedule() {
		clearTimeout(refreshTimer)
		const sec = (state.data && state.data.refreshSeconds) || 60
		refreshTimer = setTimeout(load, sec * 1000)
	}

	async function submitPin() {
		if (state.busy || state.pin.length < 4) return
		state.busy = true
		try {
			const r = await request('POST', '/unlock', { pin: state.pin })
			if (r.key) storedKey(r.key)
			state.needPin = false
			state.pin = ''
			state.pinError = null
			state.busy = false
			await load()
			return
		} catch (e) {
			state.pin = ''
			state.pinError = e.status === 403 ? 'Falsche PIN' : e.message
		}
		state.busy = false
		render()
	}

	function renderPin() {
		const press = (d) => {
			state.pinError = null
			if (d === '⌫') state.pin = state.pin.slice(0, -1)
			else if (d === 'OK') { submitPin(); return } else if (state.pin.length < 8) state.pin += d
			render()
		}
		return h('div', { class: 'ftd-pin' },
			h('h1', null, 'PIN eingeben'),
			h('p', { class: 'ftd-sub' }, 'Dieses Tablet merkt sich die PIN.'),
			h('div', { class: 'ftd-pin-dots', 'aria-label': state.pin.length + ' Ziffern eingegeben' },
				Array.from({ length: Math.max(4, state.pin.length) }, (_, i) => h('span', { class: i < state.pin.length ? 'is-on' : '' }))),
			state.pinError ? h('p', { class: 'ftd-pin-error', role: 'alert' }, state.pinError) : null,
			h('div', { class: 'ftd-pin-pad' }, ['1', '2', '3', '4', '5', '6', '7', '8', '9', '⌫', '0', 'OK'].map(d =>
				h('button', { class: 'ftd-key' + (d === 'OK' ? ' is-ok' : ''), 'aria-label': d === '⌫' ? 'Löschen' : d, onclick: () => press(d) }, d))))
	}

	function pickVoter(uid) {
		state.voter = state.voter === uid ? null : uid
		clearTimeout(pickTimer)
		if (state.voter) {
			pickTimer = setTimeout(() => { state.voter = null; render() }, PICK_TIMEOUT_MS)
		}
		render()
	}

	function flash(text) {
		state.flash = text
		clearTimeout(flashTimer)
		flashTimer = setTimeout(() => { state.flash = null; render() }, 3500)
	}

	async function toggleVote(p) {
		if (!state.voter) {
			flash('Erst oben antippen, wer abstimmt')
			render()
			return
		}
		if (state.busy) return
		const voted = p.voters.some(v => v.id === state.voter)
		state.busy = true
		try {
			state.data = await request('POST', '/vote', { proposalId: p.id, member: state.voter, vote: !voted })
			const name = memberName(state.voter)
			flash(voted ? name + ': Stimme für „' + p.title + '“ zurückgenommen' : name + ' stimmt für „' + p.title + '“')
			// Auswahl wieder zurücksetzen-Timer verlängern
			clearTimeout(pickTimer)
			pickTimer = setTimeout(() => { state.voter = null; render() }, PICK_TIMEOUT_MS)
		} catch (e) {
			flash(e.message)
		} finally {
			state.busy = false
			render()
		}
	}

	function memberName(uid) {
		const m = state.data && state.data.members.find(x => x.id === uid)
		return m ? m.name : '?'
	}

	function initials(name) {
		const s = String(name).trim()
		// Spitzname beginnt mit Emoji: das Emoji zeigen
		const first = Array.from(s)[0] || '?'
		if (/\p{Extended_Pictographic}/u.test(first)) return first
		const parts = s.split(/\s+/)
		return ((parts[0] || '?')[0] + (parts.length > 1 ? parts[parts.length - 1][0] : '')).toUpperCase()
	}

	function hue(uid) {
		let n = 0
		for (const ch of String(uid)) n = (n * 31 + ch.charCodeAt(0)) % 360
		return n
	}

	function avatar(uid, name, extra) {
		return h('span', { class: 'ftd-avatar' + (extra ? ' ' + extra : ''), style: '--h:' + hue(uid), title: name }, initials(name))
	}

	/** Zeit so zeigen, wie sie im ISO-Text steht (Zeitzone der Familie), nicht in der des Tablets */
	function fmtDate(iso, withTime) {
		const m = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/.exec(iso || '')
		if (!m) return ''
		const wd = WD_SHORT[(new Date(Date.UTC(+m[1], +m[2] - 1, +m[3])).getUTCDay() + 6) % 7]
		return wd + ', ' + m[3] + '.' + m[2] + '.' + (withTime ? ' ' + m[4] + ':' + m[5] : '')
	}

	function dayLabel(date) {
		const [, m, d] = date.split('-').map(Number)
		return d + '.' + m + '.'
	}

	// ---------- Ansicht ----------

	function renderWeek(week, today) {
		const meals = state.data.family.meals
		return h('section', { class: 'ftd-panel ftd-week' },
			h('h2', null, 'Diese Woche', h('span', { class: 'ftd-sub' }, 'KW ' + week.weekNumber)),
			h('div', { class: 'ftd-days', style: '--meals:' + meals.length },
				week.days.map(day => h('div', { class: 'ftd-day' + (day.date === today ? ' is-today' : '') + (day.date < today ? ' is-past' : '') },
					h('div', { class: 'ftd-dayhead' },
						h('span', { class: 'ftd-wd' }, day.date === today ? 'Heute' : day.weekday),
						h('span', { class: 'ftd-date' }, dayLabel(day.date))),
					day.meals.map(meal => {
						const leader = meal.proposals.find(p => p.isLeader)
						let body
						if (meal.decision) {
							body = h('div', { class: 'ftd-dish' }, meal.decision.title)
						} else if (leader) {
							body = h('div', { class: 'ftd-dish is-open' }, leader.title, h('span', { class: 'ftd-hint' }, ' · ' + leader.votes + ' ' + (leader.votes === 1 ? 'Stimme' : 'Stimmen')))
						} else {
							body = h('div', { class: 'ftd-dish is-empty' }, '–')
						}
						return h('div', { class: 'ftd-meal' }, meals.length > 1 ? h('div', { class: 'ftd-mealname' }, meal.name) : null, body)
					}))))
		)
	}

	function renderVoting(plan) {
		if (!plan) {
			return h('section', { class: 'ftd-panel ftd-vote' },
				h('h2', null, 'Abstimmung'),
				h('p', { class: 'ftd-empty' }, 'Gerade läuft keine Abstimmung.'))
		}
		const today = state.data.today
		const slots = []
		for (const day of plan.days) {
			if (day.date < today) continue
			for (const meal of day.meals) {
				if (meal.decision || meal.proposals.length === 0) continue
				slots.push({ day, meal })
			}
		}
		const members = state.data.members
		const ro = state.data.readonly
		return h('section', { class: 'ftd-panel ftd-vote' },
			h('h2', null, 'Abstimmung KW ' + plan.weekNumber, h('span', { class: 'ftd-sub' }, 'bis ' + fmtDate(plan.voteDeadline, true))),
			ro ? h('p', { class: 'ftd-empty' }, 'Abstimmen geht in der App oder in Nextcloud.') : h('div', { class: 'ftd-who' },
				h('span', { class: 'ftd-who-label' }, 'Wer stimmt ab?'),
				members.map(m => h('button', {
					class: 'ftd-member' + (state.voter === m.id ? ' is-active' : ''),
					onclick: () => pickVoter(m.id),
				}, avatar(m.id, m.name), h('span', null, m.name)))),
			slots.length === 0
				? h('p', { class: 'ftd-empty' }, 'Noch keine Vorschläge. Vorschlagen geht in der App oder in Nextcloud.')
				: h('div', { class: 'ftd-slots' }, slots.map(({ day, meal }) => h('div', { class: 'ftd-slot' },
					h('div', { class: 'ftd-slothead' }, day.weekday + ' ' + dayLabel(day.date) + (state.data.family.meals.length > 1 ? ' · ' + meal.name : '')),
					meal.proposals.map(p => {
						const mine = state.voter && p.voters.some(v => v.id === state.voter)
						return h(ro ? 'div' : 'button', {
							class: 'ftd-proposal' + (p.isLeader ? ' is-leader' : '') + (mine ? ' is-mine' : '') + (ro ? ' is-static' : ''),
							onclick: ro ? null : () => toggleVote(p),
						},
						h('span', { class: 'ftd-ptitle' }, p.title),
						h('span', { class: 'ftd-voters' }, p.voters.map(v => avatar(v.id, v.name, 'is-small'))),
						h('span', { class: 'ftd-count' }, String(p.votes)))
					})))),
		)
	}

	function renderShopping(shopping) {
		return h('section', { class: 'ftd-panel ftd-shop' },
			h('h2', null, 'Einkaufsliste', h('span', { class: 'ftd-sub' }, shopping.items.length ? String(shopping.items.length) : '')),
			shopping.nextShopping ? h('div', { class: 'ftd-next' }, '🛒 Nächster Einkauf: ' + fmtDate(shopping.nextShopping, true)) : null,
			shopping.items.length === 0
				? h('p', { class: 'ftd-empty' }, 'Alles da – die Liste ist leer.')
				: h('ul', { class: 'ftd-items' }, shopping.items.map(i => h('li', null,
					h('span', { class: 'ftd-icon' }, i.icon),
					h('span', { class: 'ftd-iname' }, i.name),
					i.amount ? h('span', { class: 'ftd-amount' }, i.amount) : null))))
	}

	function renderClock() {
		const d = new Date()
		return WD_LONG[(d.getDay() + 6) % 7] + ', ' + d.getDate() + '.' + (d.getMonth() + 1) + '. · ' +
			String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0')
	}

	function render() {
		const scroll = {}
		root.querySelectorAll('[data-scroll]').forEach(el => { scroll[el.dataset.scroll] = el.scrollTop })
		root.textContent = ''
		const d = state.data
		if (state.needPin) {
			root.appendChild(renderPin())
			return
		}
		if (!d) {
			root.appendChild(h('div', { class: 'ftd-loading' }, state.error || 'Familytable wird geladen …'))
			return
		}
		const vote = renderVoting(d.voting)
		vote.dataset.scroll = 'vote'
		const shop = renderShopping(d.shopping)
		shop.dataset.scroll = 'shop'
		root.appendChild(h('header', { class: 'ftd-header' },
			h('h1', null, d.family.name),
			h('span', { class: 'ftd-clock' }, renderClock()),
			state.error ? h('span', { class: 'ftd-offline' }, state.error) : null))
		root.appendChild(h('main', { class: 'ftd-grid' }, renderWeek(d.week, d.today), vote, shop))
		if (state.flash) root.appendChild(h('div', { class: 'ftd-flash', role: 'status' }, state.flash))
		root.querySelectorAll('[data-scroll]').forEach(el => { el.scrollTop = scroll[el.dataset.scroll] || 0 })
	}

	function init() {
		root = document.getElementById('ft-display')
		if (!root) return
		load()
		// Uhr jede Minute aktualisieren, ohne neu zu laden
		setInterval(() => {
			const c = root.querySelector('.ftd-clock')
			if (c) c.textContent = renderClock()
		}, 30000)
		// Nach dem Aufwachen des Tablets sofort aktualisieren
		document.addEventListener('visibilitychange', () => { if (!document.hidden) load() })
		// PIN auch per Tastatur
		document.addEventListener('keydown', (e) => {
			if (!state.needPin) return
			if (/^\d$/.test(e.key) && state.pin.length < 8) state.pin += e.key
			else if (e.key === 'Backspace') state.pin = state.pin.slice(0, -1)
			else if (e.key === 'Enter') { submitPin(); return } else return
			state.pinError = null
			render()
		})
		setTimeout(() => window.location.reload(), RELOAD_PAGE_MS)
	}

	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init)
	else init()
})()
