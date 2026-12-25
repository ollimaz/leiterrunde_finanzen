/* SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
const { mountApp, h, badge, toast, formatDate, formatMoney, put, lrPageHeader, lrFigures, field, checkField, formActions, emptyState, listView, persistForm, menuButton, BADGE_LABELS, itemCard } = window.LeiterrundeUI;
const { t: _t, n: _n } = window.LeiterrundeUI.l10n('leiterrunde_finanzen');

const APP = 'leiterrunde_finanzen';

const NAV = [
	{ route: '#/auslagen', label: _t('Expenses'), cap: null, icon: 'receipt' },
	{ route: '#/zahlungen', label: _t('Incoming payments'), cap: 'finance.read', icon: 'clock' },
	{ route: '#/bank', label: _t('Bank and books'), cap: 'finance.read', icon: 'bank' },
	{ route: '#/einstellungen', label: _t('Settings'), cap: ['finance.read', 'settings.manage'], icon: 'list' },
];

/** Bank transactions and accounting books are two views of one menu item. */
function bankTabs(current) {
	const tab = (hash, label) => h('button', { type: 'button', class: hash === current ? 'active' : '', 'aria-current': hash === current ? 'page' : 'false', onclick: () => { location.hash = hash; } }, label);
	return h('div', { class: 'lr-tabs' }, tab('#/bank', _t('Bank transactions')), tab('#/bank/buecher', _t('Accounting books')));
}

const backTo = (hash, label) => h('a', { class: 'lr-btn quiet', href: hash }, label);

const PAYMENT_METHODS = ['personal', 'cash', 'card', 'transfer'];
const { methodLabel } = window.LeiterrundeReceipts;

async function paymentSelectors(api, current = {}) {
	const opts = await api('/books/options').catch(() => ({ events: [], books: [], accounts: [] }));
	const eventSel = h('select', {},
		h('option', { value: '' }, _t('No event / general')),
		...opts.events.map(e => h('option', { value: e.id, selected: current.event_id === e.id }, e.title)));
	const newEvent = h('input', { placeholder: _t('…or create new event') });
	const bookSel = h('select', {});
	const methodSel = h('select', {},
		...PAYMENT_METHODS.map(v => h('option', { value: v, selected: (current.payment_method || 'personal') === v }, methodLabel(v))));
	const accSel = h('select', {},
		h('option', { value: '' }, '–'),
		...opts.accounts.map(a => h('option', { value: a.id, selected: current.source_account_id === a.id }, a.name)));
	const refreshBooks = () => {
		bookSel.textContent = '';
		bookSel.append(h('option', { value: '' }, '–'));
		opts.books.filter(b => (b.event_id || null) === (eventSel.value ? +eventSel.value : null))
			.forEach(b => bookSel.append(h('option', { value: b.id, selected: current.book_id === b.id },
				b.name + ' (' + _t(b.kind === 'cash' ? 'Cash book' : 'Bank book') + ')')));
	};
	eventSel.onchange = refreshBooks;
	refreshBooks();
	return {
		opts, eventSel, bookSel, methodSel, accSel, newEvent,
		values: () => ({
			event_id: eventSel.value ? +eventSel.value : 0,
			book_id: bookSel.value ? +bookSel.value : 0,
			payment_method: methodSel.value,
			source_account_id: accSel.value ? +accSel.value : 0,
			new_event: eventSel.value ? '' : newEvent.value.trim(),
		}),
	};
}

function bookSelect(t, books, api, reload) {
	return h('select', { onchange: async (e) => {
		try {
			await api('/transactions/' + t.id + '/assign', { method: 'POST', json: { obligation_id: t.obligation_id, book_id: e.target.value ? +e.target.value : 0 } });
			toast(_t('Saved'), false); reload();
		} catch (er) { toast(er.message); }
	} },
		h('option', { value: '' }, '–'),
		...books.filter(b => b.kind === 'bank' && b.account_id === t.account_id)
			.map(b => h('option', { value: b.id, selected: t.book_id === b.id }, b.name)));
}

function assignSelect(t, open, api, reload) {
	return h('select', { onchange: async (e) => {
		if (e.target.value) {
			try {
				await api('/transactions/' + t.id + '/assign', { method: 'POST', json: { obligation_id: +e.target.value } });
				toast(_t('Assigned'), false); reload();
			} catch (er) { toast(er.message); }
		}
	} },
		h('option', { value: '' }, '–'),
		...open.map(o => h('option', { value: o.id }, o.label + ' (' + formatMoney(o.remaining ?? o.amount_due) + ')')));
}

/** Reads new statements from the mailbox. */
async function fetchNow(button, api, reload) {
	button.disabled = true;
	try {
		const r = await api('/imap/poll', { method: 'POST', json: {} });
		toast(_t('{fetched} mails: {imported} imported', { fetched: r.fetched, imported: r.imported }), (r.errors || []).length > 0);
		reload();
	} catch (e) { toast(e.message); button.disabled = false; }
}

async function viewUmsaetze(v, ME, { api }) {
	const rows = await api('/transactions');
	const obligations = await api('/obligations');
	const opts = await api('/books/options').catch(() => ({ books: [] }));
	const open = obligations.filter(o => o.status === 'open' || o.status === 'partial');
	const canWrite = ME.caps['finance.write'];
	const lastFetch = ME.caps['settings.manage'] ? (await api('/settings').catch(() => ({}))).imap_last_status : null;
	const unassigned = rows.filter(t => !t.obligation_id);
	const reload = () => viewUmsaetze(v, ME, { api });
	const lv = listView({
		scope: 'umsaetze',
		search: { placeholder: _t('Search transactions …'), text: t => [t.counterparty, t.purpose].filter(Boolean).join(' ') },
		filters: [{ key: 'assigned', label: _t('Assignment'), options: [
			{ value: 'open', label: _t('Unassigned') }, { value: 'done', label: _t('Assigned') }, { value: 'all', label: _t('All') }],
			apply: (t, val) => val === 'done' ? !!t.obligation_id : val === 'all' ? true : !t.obligation_id }],
		sorts: [
			{ key: 'date', label: _t('Date'), value: t => t.booking_date || '', dirs: [-1, 1] },
			{ key: 'amount', label: _t('Amount'), value: t => +t.amount, dirs: [-1, 1] },
			{ key: 'cp', label: _t('Counterparty'), value: t => t.counterparty || '' },
		],
		card: (t) => {
			const acts = [
				!t.obligation_id ? assignSelect(t, open, api, reload) : null,
				canWrite && +t.amount > 0 ? bookSelect(t, opts.books, api, reload) : null,
				canWrite ? menuButton(_t('Actions'), [
					{ label: _t('Delete'), danger: true, onclick: async () => {
						if (!confirm(_t('Delete this transaction?'))) return;
						try { await api('/transactions/' + t.id, { method: 'DELETE' }); toast(_t('Deleted'), false); reload(); }
						catch (e) { toast(e.message); }
					} },
				]) : null,
			].filter(Boolean);
			return itemCard({
				title: t.counterparty || '–',
				trailing: h('strong', { class: 'num' }, formatMoney(t.amount)),
				meta: [formatDate(t.booking_date), t.obligation_id ? _t('Assigned') : _t('Unassigned')].join(' · '),
				sub: t.purpose ? h('div', { class: 'lr-small lr-muted' }, t.purpose) : null,
				actions: acts.length ? acts : null,
			});
		},
		empty: _t('No transactions.'),
	});
	lv.setRows(rows);
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Finances'), title: _t('Bank and books'),
			actions: canWrite ? [
				h('button', { class: 'lr-btn secondary', onclick: (e) => fetchNow(e.target, api, reload) }, _t('Fetch now')),
				h('button', { class: 'lr-btn secondary', onclick: () => { location.hash = '#/bank/import'; } }, _t('Import file')),
			] : [] }),
		bankTabs('#/bank'),
		lastFetch ? h('p', { class: 'lr-small lr-muted' }, _t('Last fetch: ') + lastFetch) : null,
		lrFigures([
			{ label: _t('Unassigned'), value: unassigned.length, note: formatMoney(unassigned.reduce((s, t) => s + (+t.amount), 0)), state: unassigned.length ? 'warn' : 'ok' },
			{ label: _t('Assigned'), value: rows.length - unassigned.length },
		]),
		lv.el);
}

async function viewZahlungen(v, ME, { api }) {
	const rows = await api('/obligations');
	const canWrite = ME.caps['finance.write'];
	const opts = await api('/books/options').catch(() => ({ events: [] }));
	const eventName = id => { const e = opts.events.find(x => x.id === id); return e ? e.title : (id ? '#' + id : ''); };
	const openRows = rows.filter(o => o.status === 'open' || o.status === 'partial');
	const today = new Date().toISOString().slice(0, 10);
	const overdue = openRows.filter(o => o.due_date && o.due_date < today);
	const paidRows = rows.filter(o => o.status === 'paid');
	const sumOf = rs => rs.reduce((s, o) => s + +(o.remaining ?? o.amount_due), 0);
	const lv = listView({
		scope: 'zahlungen',
		search: { placeholder: _t('Search payments …'), text: o => [o.label, o.payer_name, o.reference].filter(Boolean).join(' ') },
		filters: [
			{ key: 'status', label: _t('Status'), options: [{ value: '', label: _t('All') }, ...['open', 'partial', 'paid', 'cancelled'].map(s => ({ value: s, label: BADGE_LABELS[s] || s }))],
				apply: (o, val) => o.status === val },
		],
		sorts: [
			{ key: 'label', label: _t('Label'), value: o => o.label || '' },
			{ key: 'due', label: _t('Due'), value: o => o.due_date || '9999' },
			{ key: 'amount', label: _t('Amount'), value: o => +o.amount_due, dirs: [-1, 1] },
		],
		card: (o) => {
			const acts = canWrite ? menuButton(_t('Actions'), [
				{ label: _t('Edit'), onclick: () => obligationForm(v, ME, { api }, o, opts.events) },
				{ label: _t('Delete'), danger: true, onclick: async () => {
					if (!confirm(_t('Delete payment "{label}"?', { label: o.label }))) return;
					try { await api('/obligations/' + o.id, { method: 'DELETE' }); toast(_t('Deleted'), false); viewZahlungen(v, ME, { api }); }
					catch (e) { toast(e.message); }
				} },
			]) : null;
			return itemCard({
				title: o.label,
				trailing: badge(o.status),
				meta: [o.payer_name, eventName(o.event_id), o.reference].filter(Boolean).join(' · '),
				sub: h('div', { class: 'lr-small' },
					h('strong', { class: 'num' }, formatMoney(o.remaining ?? o.amount_due)),
					h('span', { class: 'lr-muted' },
						(o.remaining !== undefined && +o.remaining !== +o.amount_due ? ' / ' + formatMoney(o.amount_due) : '')
						+ (o.due_date ? ' · ' + _t('Due') + ' ' + formatDate(o.due_date) : ''))),
				actions: acts,
			});
		},
		empty: _t('No incoming payments.'),
	});
	lv.setRows(rows);
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Finances'), title: _t('Incoming payments'),
			lede: _t('Money the group still expects. Incoming bank transfers are matched and marked paid automatically.'),
			actions: canWrite ? [h('button', { class: 'lr-btn secondary', onclick: () => { location.hash = '#/zahlungen/neu'; } }, _t('New entry'))] : [] }),
		lrFigures([
			{ label: BADGE_LABELS.open, value: openRows.length, note: formatMoney(sumOf(openRows)), state: openRows.length ? 'warn' : 'ok' },
			{ label: BADGE_LABELS.overdue, value: overdue.length, note: overdue.length ? formatMoney(sumOf(overdue)) : undefined, state: overdue.length ? 'fail' : 'ok' },
			{ label: BADGE_LABELS.paid, value: paidRows.length, note: formatMoney(paidRows.reduce((s, o) => s + +o.amount_due, 0)) },
		]),
		lv.el);
}

function obligationForm(v, ME, { api }, o, events = []) {
	const label = h('input', { value: o.label }), payer = h('input', { value: o.payer_name || '' }),
		amount = h('input', { type: 'number', step: '0.01', value: o.amount_due }),
		due = h('input', { type: 'date', value: o.due_date || '' }), ref = h('input', { value: o.reference || '' }),
		notes = h('input', { value: o.notes || '' }),
		eventSel = h('select', {}, h('option', { value: '' }, _t('No event / general')),
			...events.map(e => h('option', { value: e.id, selected: o.event_id === e.id }, e.title))),
		status = h('select', {}, ...['open', 'partial', 'paid', 'cancelled'].map(s => h('option', { value: s, selected: o.status === s }, s)));
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Finances'), title: _t('Edit payment') }),
		h('div', { class: 'lr-form lr-formgrid' },
			field(_t('Label'), label, 4), field(_t('Payer'), payer, 4), field(_t('Amount'), amount, 2),
			field(_t('Due'), due, 4), field(_t('Reference'), ref, 4), field(_t('Status'), status, 2), field(_t('Notes'), notes, 6),
			field(_t('Event'), eventSel, 4),
			formActions(
				h('button', { class: 'lr-btn', onclick: async () => {
					if (!label.value.trim()) { toast(_t('Please enter a label')); return; }
					const body = { label: label.value, payer_name: payer.value || null, amount_due: +amount.value, due_date: due.value || null, reference: ref.value || null, notes: notes.value || null, event_id: eventSel.value ? +eventSel.value : 0 };
					if (status.value !== o.status) body.status = status.value;
					try { await api('/obligations/' + o.id, { method: 'PUT', json: body }); toast(_t('Saved'), false); viewZahlungen(v, ME, { api }); }
					catch (e) { toast(e.message); }
				} }, _t('Save')),
				h('button', { class: 'lr-btn secondary', onclick: () => viewZahlungen(v, ME, { api }) }, _t('Cancel')))));
}

/** Where the own refunds go, right where people look for them. */
async function ownBankCard(ME, api) {
	if (!ME.person) return null;
	const bank = await api('/bank/' + ME.person.id).catch(() => null);
	if (!bank) return null;
	return h('div', { class: 'lr-cardsgrid', style: 'margin-bottom:20px' }, itemCard({
		title: bank.has_details ? _t('Your refunds go to') : _t('The treasury needs your IBAN for refunds.'),
		meta: bank.has_details ? [bank.iban_masked, bank.holder].filter(Boolean).join(' · ') : null,
		actions: [h('button', { class: 'lr-btn secondary', onclick: () => { location.hash = '#/auslagen/bankdaten'; } }, bank.has_details ? _t('Change bank details') : _t('Add bank details'))],
	}));
}

async function viewAuslagen(v, ME, { api, coreApi }) {
	const rows = await api('/expenses');
	const canDecide = ME.caps['expenses.decide'], canPay = ME.caps['expenses.pay'];
	const isOwnPending = e => ME.person && e.person_id === ME.person.id && e.submitted_by === ME.uid && e.status === 'pending';
	const canMutate = e => canDecide || isOwnPending(e);
	const persons = await coreApi('/persons/options').catch(() => []);
	const cats = await api('/expenses/categories').catch(() => []);
	const opts = await api('/books/options').catch(() => ({ events: [] }));
	const ownBank = await ownBankCard(ME, api);
	const eventName = id => { const e = opts.events.find(x => x.id === id); return e ? e.title : (id ? '#' + id : ''); };
	const showMethod = m => methodLabel(m) || '–';
	const name = id => { const p = persons.find(x => x.id === id); return p ? p.last_name + ', ' + p.first_name : '#' + id; };
	const act = async (id, action) => {
		try { await api('/expenses/' + id + '/' + action, { method: 'POST', json: {} }); viewAuslagen(v, ME, { api, coreApi }); }
		catch (e) { toast(e.message); }
	};
	const reload = () => viewAuslagen(v, ME, { api, coreApi });
	const sum = rs => rs.reduce((s, e) => s + +e.amount, 0);
	const pending = rows.filter(e => e.status === 'pending'), approved = rows.filter(e => e.status === 'approved' && e.payment_method === 'personal'), paid = rows.filter(e => e.status === 'paid');
	const lv = listView({
		scope: 'auslagen',
		search: { placeholder: _t('Search expenses …'), text: e => [name(e.person_id), e.category, e.description].filter(Boolean).join(' ') },
		filters: [
			{ key: 'status', label: _t('Status'), options: [{ value: '', label: _t('All') }, ...['pending', 'approved', 'rejected', 'paid'].map(s => ({ value: s, label: BADGE_LABELS[s] || s }))],
				apply: (e, val) => e.status === val },
			{ key: 'event', label: _t('Event'), options: [{ value: '', label: _t('All events') },
				...[...new Set(rows.map(e => e.event_id).filter(Boolean))].map(id => ({ value: String(id), label: eventName(id) }))],
				apply: (e, val) => String(e.event_id) === val },
			{ key: 'method', label: _t('Payment method'), options: [{ value: '', label: _t('All payment methods') }, ...PAYMENT_METHODS.map(m => ({ value: m, label: methodLabel(m) }))],
				apply: (e, val) => e.payment_method === val },
		],
		sorts: [
			{ key: 'date', label: _t('Date'), value: e => e.expense_date || '', dirs: [-1, 1] },
			{ key: 'person', label: _t('Person'), value: e => name(e.person_id) },
			{ key: 'amount', label: _t('Amount'), value: e => +e.amount, dirs: [-1, 1] },
		],
		card: (e) => {
			const menuItems = [
				canPay && e.payment_method === 'personal' ? { label: _t('Bank details'), onclick: () => bankForm(v, ME, { api, coreApi }, e.person_id, false) } : null,
				canDecide && (e.status === 'approved' || e.status === 'rejected' || (e.status === 'paid' && e.payment_method !== 'personal')) ? { label: _t('Reopen'), onclick: () => act(e.id, 'reopen') } : null,
				canMutate(e) ? { label: _t('Edit'), onclick: () => expenseForm(v, ME, { api, coreApi }, e, cats) } : null,
				canMutate(e) ? { label: _t('Delete'), danger: true, onclick: async () => {
					if (!confirm(_t('Delete this expense?'))) return;
					try { await api('/expenses/' + e.id, { method: 'DELETE' }); toast(_t('Deleted'), false); reload(); }
					catch (er) { toast(er.message); }
				} } : null,
			].filter(Boolean);
			const acts = [
				canDecide && e.status === 'pending' ? h('button', { class: 'lr-btn secondary', onclick: () => expenseForm(v, ME, { api, coreApi }, e, cats) }, _t('Review')) : null,
				canPay && e.status === 'approved' ? h('button', { class: 'lr-btn secondary', onclick: () => act(e.id, 'pay') }, e.payment_method === 'personal' ? _t('Pay') : _t('Mark as paid')) : null,
				canDecide && (e.status === 'approved' || e.status === 'paid') ? h('button', { class: 'lr-btn secondary', onclick: async () => {
					try { await api('/expenses/' + e.id + '/archive', { method: 'POST', json: {} }); toast(_t('Archive PDF created'), false); reload(); }
					catch (er) { toast(er.message); }
				} }, e.archive_file_id ? _t('Rebuild archive PDF') : _t('Archive PDF')) : null,
				e.file_id ? h('a', { class: 'lr-btn quiet', href: OC.generateUrl('/apps/' + APP + '/api/expenses/' + e.id + '/file'), target: '_blank' }, e.file_name || _t('Receipt'))
					: (canMutate(e) && e.status === 'pending' ? receiptUpload(e, api, reload) : null),
				e.archive_file_id ? h('a', { class: 'lr-btn quiet', href: OC.generateUrl('/apps/' + APP + '/api/expenses/' + e.id + '/archive/file'), target: '_blank' }, _t('Archive')) : null,
				menuItems.length ? menuButton(_t('Actions'), menuItems) : null,
			].filter(Boolean);
			return itemCard({
				title: name(e.person_id),
				href: e.person_id ? OC.generateUrl('/apps/leiterrunde/') + '#/adressen/' + e.person_id : null,
				trailing: badge(e.status),
				meta: [e.amount != null ? h('strong', { class: 'num' }, formatMoney(e.amount)) : h('span', { class: 'lr-muted' }, _t('no amount yet')),
					e.expense_date ? formatDate(e.expense_date) : null,
					canDecide && e.status === 'pending' && (e.amount == null || !e.expense_date) ? h('span', { class: 'lr-badge warn' }, _t('incomplete')) : null,
					e.category, eventName(e.event_id), showMethod(e.payment_method)].filter(Boolean),
				sub: e.description ? h('div', { class: 'lr-small lr-muted' }, e.description) : null,
				actions: acts.length ? acts : null,
			});
		},
		empty: _t('No expenses.'),
	});
	lv.setRows(rows);
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Finances'), title: _t('Expenses'),
			actions: [h('button', { class: 'lr-btn', onclick: () => { location.hash = '#/auslagen/neu'; } }, _t('New entry'))] }),
		ownBank,
		lrFigures([
			{ label: BADGE_LABELS.pending, value: pending.length, note: formatMoney(sum(pending)), state: pending.length ? 'warn' : 'ok' },
			{ label: _t('To be refunded'), value: approved.length, note: formatMoney(sum(approved)) },
			{ label: BADGE_LABELS.paid, value: paid.length, note: formatMoney(sum(paid)) },
		]),
		lv.el);
}

function receiptUpload(e, api, reload) {
	const input = h('input', { type: 'file', accept: '.pdf,.jpg,.jpeg,.png,.heic', style: 'display:none', onchange: async () => {
		if (!input.files[0]) return;
		const fd = new FormData();
		fd.append('file', input.files[0]);
		try { await api('/expenses/' + e.id + '/file', { method: 'POST', body: fd }); toast(_t('Receipt uploaded'), false); reload(); }
		catch (er) { toast(er.message); }
	} });
	const btn = h('button', { class: 'lr-btn secondary', onclick: () => input.click() }, _t('Upload receipt'));
	return h('span', {}, input, btn);
}

function receiptPreview(e) {
	if (!e.file_id) return null;
	const url = OC.generateUrl('/apps/' + APP + '/api/expenses/' + e.id + '/file');
	const ext = (e.file_name || '').split('.').pop().toLowerCase();
	const open = h('a', { class: 'lr-small', href: url, target: '_blank' }, _t('Open receipt in new tab'));
	let viewer;
	if (['jpg', 'jpeg', 'png'].includes(ext)) {
		viewer = h('img', { class: 'lr-receipt-img', src: url, alt: _t('Receipt') });
	} else if (ext === 'pdf') {
		viewer = h('iframe', { class: 'lr-receipt-pdf', src: url, title: _t('Receipt') });
	} else {
		viewer = h('p', { class: 'lr-muted' }, _t('This file type cannot be previewed — open it in a new tab.'));
	}
	return h('div', { class: 'lr-review-receipt' }, viewer, h('div', {}, open));
}

async function expenseForm(v, ME, { api, coreApi }, e, cats) {
	const pay = await paymentSelectors(api, e);
	const canDecide = ME.caps['expenses.decide'];
	const date = h('input', { type: 'date', max: new Date().toISOString().slice(0, 10), value: e.expense_date || '' }),
		amount = h('input', { type: 'number', step: '0.01', min: '0.01', inputmode: 'decimal', value: e.amount ?? '' }),
		cat = cats.length ? h('select', {}, h('option', { value: '' }, '–'), ...cats.map(c => h('option', { value: c, selected: e.category === c }, c))) : h('input', { value: e.category || '' }),
		desc = h('input', { value: e.description || '' });
	const save = async (then) => {
		const pv = pay.values();
		const body = { category: cat.value || null, description: desc.value || null, event_id: pv.event_id, book_id: pv.book_id, payment_method: pv.payment_method, source_account_id: pv.source_account_id };
		if (date.value) body.expense_date = date.value;
		if (+amount.value > 0) body.amount = +amount.value;
		await api('/expenses/' + e.id, { method: 'PUT', json: body });
		if (then) await then();
	};
	const back = () => viewAuslagen(v, ME, { api, coreApi });
	const decideBtn = (action, label, cls) => h('button', { class: 'lr-btn ' + cls, onclick: async (ev) => {
		ev.target.disabled = true;
		try {
			await save(async () => api('/expenses/' + e.id + '/' + action, { method: 'POST', json: {} }));
			toast(action === 'approve' ? _t('Approved') : _t('Rejected'), false); back();
		} catch (er) { toast(er.message); ev.target.disabled = false; }
	} }, label);
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Finances'), title: _t('Edit expense') }),
		h('div', { class: 'lr-review' },
			receiptPreview(e),
			h('div', { class: 'lr-form lr-formgrid' },
				field(_t('Date'), date, 3), field(_t('Amount'), amount, 3),
				field(_t('Category'), cat, 4), field(_t('Description'), desc, 8),
				field(_t('Event'), pay.eventSel, 4), field(_t('Accounting book'), pay.bookSel, 4),
				field(_t('Payment method'), pay.methodSel, 4), field(_t('Source account'), pay.accSel, 4),
				formActions(
					h('button', { class: 'lr-btn', onclick: async (ev) => {
						ev.target.disabled = true;
						try { await save(); toast(_t('Saved'), false); back(); }
						catch (er) { toast(er.message); ev.target.disabled = false; }
					} }, _t('Save')),
					canDecide && e.status === 'pending' ? decideBtn('approve', _t('Save & approve'), 'secondary') : null,
					canDecide && e.status === 'pending' ? decideBtn('reject', _t('Reject'), 'secondary') : null,
					h('button', { class: 'lr-btn quiet', onclick: back }, _t('Cancel'))))));
}

async function viewBuecher(v, ME, { api }) {
	const data = await api('/books');
	const canWrite = ME.caps['finance.write'];
	const pay = await paymentSelectors(api);
	const eventName = id => { const e = pay.opts.events.find(x => x.id === id); return e ? e.title : _t('General'); };
	const accName = id => { const a = pay.opts.accounts.find(x => x.id === id); return a ? a.name : '–'; };
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Finances'), title: _t('Bank and books'),
		actions: canWrite ? [h('button', { class: 'lr-btn secondary', onclick: () => location.hash = '#/bank/buch-neu' }, _t('New accounting book'))] : [] }),
		bankTabs('#/bank/buecher'),
		lrFigures([
			{ label: _t('Income'), value: formatMoney(data.income) },
			{ label: _t('Outgoing'), value: formatMoney(data.outgoing) },
			{ label: _t('Committed'), value: formatMoney(data.committed) },
		]),
		data.books.length ? h('div', { class: 'lr-cardsgrid' }, ...data.books.map(b => itemCard({
			title: b.name,
			trailing: h('strong', { class: 'num' }, formatMoney(b.balance)),
			meta: [_t(b.kind === 'cash' ? 'Cash book' : 'Bank book'), eventName(b.event_id), accName(b.account_id)].filter(x => x && x !== '–').join(' · '),
			sub: h('div', { class: 'lr-small lr-muted' },
				_t('Income {income} · Outgoing {outgoing} · Committed {committed}', { income: formatMoney(b.income), outgoing: formatMoney(b.outgoing), committed: formatMoney(b.committed) })),
		})))
			: emptyState(_t('No accounting books yet.')));
}

async function viewBuchNeu(v, ME, { api }) {
	if (!ME.caps['finance.write']) { location.hash = '#/bank/buecher'; return; }
	const pay = await paymentSelectors(api);
	const name = h('input', {}), kind = h('select', {}, h('option', { value: 'bank' }, _t('Bank book')), h('option', { value: 'cash' }, _t('Cash book')));
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Finances'), title: _t('New accounting book') }),
		h('div', { class: 'lr-form lr-formgrid' },
			field(_t('Name'), name, 4), field(_t('Kind'), kind, 3), field(_t('Event'), pay.eventSel, 4), field(_t('Bank account'), pay.accSel, 4),
			formActions(
				h('button', { class: 'lr-btn', onclick: async () => {
					if (!name.value.trim()) { toast(_t('Please enter a name')); return; }
					try {
						await api('/books', { method: 'POST', json: { name: name.value, kind: kind.value, event_id: pay.eventSel.value ? +pay.eventSel.value : 0, account_id: kind.value === 'bank' && pay.accSel.value ? +pay.accSel.value : null } });
						toast(_t('Created'), false); location.hash = '#/bank/buecher';
					} catch (e) { toast(e.message); }
				} }, _t('Create')),
				h('button', { class: 'lr-btn secondary', onclick: () => location.hash = '#/bank/buecher' }, _t('Cancel')))));
}

async function viewImport(v, ME, { api }) {
	if (!ME.caps['finance.write']) { location.hash = '#/bank'; return; }
	const accounts = await api('/accounts');
	const acc = h('select', {}, ...accounts.map(a => h('option', { value: a.id }, a.name)));
	const fmt = h('select', {}, h('option', { value: 'csv' }, 'CSV'), h('option', { value: 'camt053' }, 'camt.053'));
	const file = h('input', { type: 'file', accept: '.csv,.xml' });
	const result = h('p', {});
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Finances'), title: _t('File import (CSV / camt.053)'), actions: [backTo('#/bank', _t('Back'))] }),
		h('div', { class: 'lr-form lr-formgrid' },
			field(_t('Bank account'), acc, 4), field(_t('Format'), fmt, 2), field(_t('File'), file, 6),
			formActions(h('button', { class: 'lr-btn', onclick: async () => {
				const fd = new FormData();
				fd.append('account_id', acc.value); fd.append('format', fmt.value);
				if (file.files[0]) fd.append('file', file.files[0]);
				try {
					const r = await api('/transactions/import', { method: 'POST', body: fd });
					result.textContent = _t('{imported} imported, {duplicates} duplicates, {matched} assigned', { imported: r.imported, duplicates: r.duplicates, matched: r.matched });
				} catch (e) { toast(e.message); }
			} }, _t('Import'))), result));
}

async function viewEinstellungen(v, ME) {
	const items = [
		ME.caps['finance.read'] ? [_t('Bank accounts'), _t('Accounts of the organization, with account holder and IBAN.'), '#/einstellungen/konten'] : null,
		ME.caps['settings.manage'] ? [_t('Automatic fetch of bank statements'), _t('Mailbox that receives the statements of the bank.'), '#/einstellungen/abruf'] : null,
		ME.caps['settings.manage'] ? [_t('Expense categories'), _t('Choices when someone submits an expense.'), '#/einstellungen/kategorien'] : null,
	].filter(Boolean);
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Finances'), title: _t('Settings') }),
		h('div', { class: 'lr-cardsgrid' }, ...items.map(([title, meta, href]) => itemCard({ title, meta, href }))));
}

async function viewAbruf(v, ME, { api }) {
	if (!ME.caps['settings.manage']) { location.hash = '#/einstellungen'; return; }
	const s = await api('/settings');
	const choice = (values, current) => h('select', {}, ...values.map(([value, label]) => h('option', { value, selected: String(current) === String(value) }, label)));
	const host = h('input', { value: s.imap_host || '' }), port = h('input', { type: 'number', min: 1, max: 65535, value: s.imap_port || 993 }),
		tls = choice([['ssl', 'SSL/TLS'], ['starttls', 'STARTTLS'], ['none', _t('None')]], s.imap_tls),
		user = h('input', { value: s.imap_user || '', autocomplete: 'off' }),
		pass = h('input', { type: 'password', autocomplete: 'new-password', placeholder: s.imap_password === 'gesetzt' ? _t('saved – leave empty to keep it') : '' }),
		folder = h('input', { value: s.imap_folder || 'INBOX' }),
		interval = choice([15, 30, 60].map(m => [m, m + ' ' + _t('minutes')]), s.imap_interval),
		enabled = h('input', { type: 'checkbox' });
	enabled.checked = s.imap_enabled === '1';
	const save = async () => {
		const json = { imap_host: host.value, imap_port: port.value, imap_tls: tls.value, imap_user: user.value,
			imap_folder: folder.value, imap_interval: interval.value, imap_enabled: enabled.checked ? '1' : '0' };
		if (pass.value) json.imap_password = pass.value;
		try { await api('/settings', { method: 'PUT', json }); toast(_t('Saved'), false); viewAbruf(v, ME, { api }); }
		catch (e) { toast(e.message); }
	};
	const test = async (e) => {
		e.target.disabled = true;
		try { const r = await api('/imap/test', { method: 'POST', json: {} }); toast(r.ok ? _t('Connection OK') : (r.error || _t('Error')), !r.ok); }
		catch (er) { toast(er.message); }
		e.target.disabled = false;
	};
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Finances'), title: _t('Automatic fetch of bank statements'),
			lede: _t('Last fetch: ') + (s.imap_last_status || '–'), actions: [backTo('#/einstellungen', _t('Back'))] }),
		h('div', { class: 'lr-form lr-formgrid' },
			h('div', { class: 'lr-f col-12' }, checkField(_t('Enable IMAP fetch'), enabled)),
			field(_t('IMAP server'), host, 6), field('Port', port, 2), field(_t('Encryption'), tls, 4),
			field(_t('Username'), user, 6), field(_t('Password'), pass, 6),
			field(_t('Folder'), folder, 6), field(_t('Fetch interval'), interval, 6),
			formActions(h('button', { class: 'lr-btn', onclick: save }, _t('Save')),
				ME.caps['finance.write'] ? h('button', { class: 'lr-btn secondary', onclick: test }, _t('Test saved connection')) : null)));
}

async function viewKategorien(v, ME, { api }) {
	if (!ME.caps['settings.manage']) { location.hash = '#/einstellungen'; return; }
	const cats = h('input', { value: (await api('/settings')).expense_categories || '' });
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Finances'), title: _t('Expense categories'), actions: [backTo('#/einstellungen', _t('Back'))] }),
		h('div', { class: 'lr-form lr-formgrid' },
			field(_t('Expense categories (comma-separated)'), cats, 12),
			formActions(h('button', { class: 'lr-btn', onclick: async () => {
				try { await api('/settings', { method: 'PUT', json: { expense_categories: cats.value } }); toast(_t('Saved'), false); }
				catch (e) { toast(e.message); }
			} }, _t('Save')))));
}

async function viewKonten(v, ME, { api }) {
	const accounts = await api('/accounts');
	const parsers = Object.entries(await api('/accounts/parsers').catch(() => ({}))).map(([key, label]) => ({ key, label }));
	const canWrite = ME.caps['finance.write'];
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Finances'), title: _t('Bank accounts'),
		actions: [backTo('#/einstellungen', _t('Back')), canWrite ? h('button', { class: 'lr-btn secondary', onclick: () => location.hash = '#/einstellungen/konto-neu' }, _t('New bank account')) : null].filter(Boolean) }),
		accounts.length ? h('div', { class: 'lr-cardsgrid' }, ...accounts.map(a => itemCard({
			title: a.name,
			trailing: a.active ? h('span', { class: 'lr-badge ok' }, _t('Active')) : h('span', { class: 'lr-badge missing' }, _t('Inactive')),
			meta: [a.holder, a.iban, a.parser_key, a.mail_hint].filter(Boolean).join(' · '),
			actions: canWrite ? [menuButton(_t('Actions'), [
				{ label: _t('Edit'), onclick: () => accountForm(v, ME, { api }, a, parsers) },
				{ label: _t('Delete'), danger: true, onclick: async () => {
					if (!confirm(_t('Delete bank account "{name}"?', { name: a.name }))) return;
					try { await api('/accounts/' + a.id, { method: 'DELETE' }); toast(_t('Deleted'), false); viewKonten(v, ME, { api }); }
					catch (e) { toast(e.message); }
				} },
			])] : null,
		})))
			: emptyState(_t('No bank accounts.')));
}

async function viewKontoNeu(v, ME, { api }) {
	if (!ME.caps['finance.write']) { location.hash = '#/einstellungen/konten'; return; }
	const parsers = Object.entries(await api('/accounts/parsers').catch(() => ({}))).map(([key, label]) => ({ key, label }));
	const name = h('input', {}), iban = h('input', {}), hint = h('input', {}), holder = h('input', {}), bic = h('input', {}), bank = h('input', {});
	const parser = h('select', {}, ...parsers.map(p => h('option', { value: p.key }, p.label || p.key)));
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Finances'), title: _t('New bank account') }),
		h('div', { class: 'lr-form lr-formgrid' },
			field(_t('Name'), name, 4), field(_t('Account holder'), holder, 4),
			field(_t('IBAN'), iban, 4, _t('Event emails can show the account holder, IBAN, BIC and bank to families.')), field(_t('BIC (optional)'), bic, 4), field(_t('Name of the bank (optional)'), bank, 4),
			field(_t('Parser'), parser, 3), field(_t('Mail hint'), hint, 2),
			formActions(
				h('button', { class: 'lr-btn', onclick: async () => {
					if (!name.value.trim()) { toast(_t('Please enter a name')); return; }
					try { await api('/accounts', { method: 'POST', json: { name: name.value, iban: iban.value, holder: holder.value, bic: bic.value, bank: bank.value, parser_key: parser.value, mail_hint: hint.value } }); toast(_t('Created'), false); location.hash = '#/einstellungen/konten'; }
					catch (e) { toast(e.message); }
				} }, _t('Create')),
				h('button', { class: 'lr-btn secondary', onclick: () => location.hash = '#/einstellungen/konten' }, _t('Cancel')))));
}

function accountForm(v, ME, { api }, a, parsers) {
	const name = h('input', { value: a.name }), iban = h('input', { value: a.iban || '' }), hint = h('input', { value: a.mail_hint || '' }),
		holder = h('input', { value: a.holder || '' }), bic = h('input', { value: a.bic || '' }), bank = h('input', { value: a.bank || '' });
	const parser = h('select', {}, ...parsers.map(p => h('option', { value: p.key, selected: a.parser_key === p.key }, p.label || p.key)));
	const active = h('input', { type: 'checkbox' });
	active.checked = !!a.active;
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Finances'), title: _t('Edit bank account') }),
		h('div', { class: 'lr-form lr-formgrid' },
			field(_t('Name'), name, 4), field(_t('Account holder'), holder, 4),
			field(_t('IBAN'), iban, 4, _t('Event emails can show the account holder, IBAN, BIC and bank to families.')), field(_t('BIC (optional)'), bic, 4), field(_t('Name of the bank (optional)'), bank, 4),
			field(_t('Parser'), parser, 3), field(_t('Mail hint'), hint, 2),
			h('div', { class: 'lr-f col-12' }, checkField(_t('Active'), active)),
			formActions(
				h('button', { class: 'lr-btn', onclick: async () => {
					if (!name.value.trim()) { toast(_t('Please enter a name')); return; }
					try { await api('/accounts/' + a.id, { method: 'PUT', json: { name: name.value, iban: iban.value, holder: holder.value, bic: bic.value, bank: bank.value, parser_key: parser.value, mail_hint: hint.value || null, active: active.checked } }); toast(_t('Saved'), false); viewKonten(v, ME, { api }); }
					catch (e) { toast(e.message); }
				} }, _t('Save')),
				h('button', { class: 'lr-btn secondary', onclick: () => viewKonten(v, ME, { api }) }, _t('Cancel')))));
}

async function viewErfassen(v, ME, { api, coreApi }) {
	const canWrite = ME.caps['finance.write'];
	const kind = location.hash.startsWith('#/zahlungen') && canWrite ? 'eingang' : 'auslage';
	const typeSel = h('select', { 'aria-label': _t('Type'), 'data-nodraft': '1', onchange: (e) => { location.hash = e.target.value === 'eingang' ? '#/zahlungen/neu' : '#/auslagen/neu'; } },
		h('option', { value: 'auslage', selected: kind === 'auslage' }, _t('Outgoing – expense / advance')),
		canWrite ? h('option', { value: 'eingang', selected: kind === 'eingang' }, _t('Incoming – someone still has to pay')) : null);
	if (kind === 'eingang') return erfassenEingang(v, ME, { api, coreApi }, typeSel);
	return erfassenAuslage(v, ME, { api, coreApi }, typeSel);
}

async function erfassenAuslage(v, ME, { api, coreApi }, typeSel) {
	const canWrite = ME.caps['finance.write'];
	let pid = canWrite ? null : (ME.person?.id ?? null);
	if (!canWrite && pid === null) {
		put(v, lrPageHeader({ kicker: _t('Leiterrunde · Finances'), title: _t('New entry') }),
			h('p', { class: 'lr-empty' }, _t('Your account is not linked to a person.')));
		return;
	}
	if (!canWrite) {
		const { uploadForm, bankHint } = window.LeiterrundeReceipts;
		const [opts, hint] = await Promise.all([api('/books/options').catch(() => ({ events: [] })), bankHint(pid)]);
		put(v, lrPageHeader({ kicker: _t('Leiterrunde · Finances'), title: _t('New entry'),
				lede: _t('Upload a photo or PDF of your receipt – the treasury assigns everything else and decides.') }),
			hint, uploadForm({ personId: pid, events: opts.events, accounts: opts.accounts, onDone: () => { location.hash = '#/auslagen'; } }));
		return;
	}
	const persons = await coreApi('/persons/options').catch(() => []);
	const cats = await api('/expenses/categories').catch(() => []);
	const today = new Date().toISOString().slice(0, 10);
	const date = h('input', { type: 'date', max: today, value: today }),
		amount = h('input', { type: 'number', step: '0.01', min: '0.01', inputmode: 'decimal' }),
		cat = cats.length ? h('select', {}, ...cats.map(c => h('option', { value: c }, c))) : h('input', {}),
		desc = h('input', {}), file = h('input', { type: 'file', accept: '.pdf,.jpg,.jpeg,.png,.heic' });
	let pv = { values: () => ({ event_id: 0, book_id: 0, payment_method: 'personal', source_account_id: 0, new_event: '' }) };
	let extra = null;
	if (canWrite) {
		const pay = await paymentSelectors(api);
		pv = pay;
		extra = h('details', { class: 'lr-details' }, h('summary', {}, _t('Bookkeeping (optional)')),
			h('div', { class: 'lr-form lr-formgrid' },
				field(_t('Event'), pay.eventSel, 6), field(_t('New event'), pay.newEvent, 6),
				field(_t('Accounting book'), pay.bookSel, 6),
				field(_t('Payment method'), pay.methodSel, 6), field(_t('Source account'), pay.accSel, 6)));
	}
	const submit = h('button', { class: 'lr-btn', onclick: async () => {
		if (!pid) { toast(_t('Please select a person')); return; }
		if (!date.value || !(+amount.value > 0)) { toast(_t('Please enter a date and an amount')); return; }
		const fd = new FormData();
		fd.append('person_id', pid); fd.append('expense_date', date.value);
		fd.append('amount', amount.value); fd.append('category', cat.value); fd.append('description', desc.value);
		const pvv = pv.values();
		fd.append('event_id', pvv.event_id); fd.append('book_id', pvv.book_id);
		fd.append('payment_method', pvv.payment_method); fd.append('source_account_id', pvv.source_account_id);
		if (pvv.new_event) fd.append('new_event', pvv.new_event);
		if (file.files[0]) fd.append('file', file.files[0]);
		try { await api('/expenses', { method: 'POST', body: fd }); draft.clear(); toast(_t('Submitted'), false); location.hash = '#/auslagen'; }
		catch (e) { toast(e.message); }
	} }, _t('Submit'));
	const form = h('div', { class: 'lr-form lr-formgrid' },
		field(_t('Type'), typeSel, 4),
		canWrite ? field(_t('Person'), window.LeiterrundeUI.personPicker({ persons, onChange: (id) => { pid = id; } }), 4) : null,
		field(_t('Date'), date, 4), field(_t('Amount'), amount, 4),
		field(_t('Category'), cat, 4), field(_t('Description'), desc, 8),
		field(_t('Receipt'), file, 6, _t('Needed for approval – PDF or photo')),
		formActions(submit));
	const draft = persistForm(form, APP + '.erfassen-auslage');
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Finances'), title: _t('New entry') }), form, extra);
}

async function erfassenEingang(v, ME, { api, coreApi }, typeSel) {
	const persons = await coreApi('/persons/options').catch(() => []);
	const opts = await api('/books/options').catch(() => ({ events: [] }));
	const label = h('input', {}),
		amount = h('input', { type: 'number', step: '0.01', min: '0.01', inputmode: 'decimal' }),
		due = h('input', { type: 'date' }), ref = h('input', {}),
		eventSel = h('select', {}, h('option', { value: '' }, _t('No event / general')),
			...opts.events.map(e => h('option', { value: e.id }, e.title))),
		newEvent = h('input', { placeholder: _t('…or create new event') }),
		gotIt = h('input', { type: 'checkbox' });
	let pid = null, payerName = null;
	const payerCtl = persons.length
		? window.LeiterrundeUI.personPicker({ persons, onChange: (id) => {
			pid = id;
			const p = persons.find(x => x.id === id);
			payerName = p ? p.last_name + ', ' + p.first_name : null;
		} })
		: h('input', { oninput: (e) => { payerName = e.target.value; } });
	const submit = h('button', { class: 'lr-btn', onclick: async () => {
		if (!label.value.trim() || !(+amount.value > 0)) { toast(_t('Please enter a label and an amount')); return; }
		try {
			const o = await api('/obligations', { method: 'POST', json: {
				label: label.value, amount_due: +amount.value,
				payer_name: payerName, person_id: pid,
				due_date: due.value || null, reference: ref.value || null,
				event_id: eventSel.value ? +eventSel.value : 0,
				new_event: eventSel.value ? '' : newEvent.value.trim(),
			} });
			if (gotIt.checked) {
				try { await api('/obligations/' + o.id, { method: 'PUT', json: { status: 'paid' } }); }
				catch (er) { toast(er.message); }
			}
			draft.clear(); toast(_t('Recorded'), false); location.hash = '#/zahlungen';
		} catch (e) { toast(e.message); }
	} }, _t('Submit'));
	const form = h('div', { class: 'lr-form lr-formgrid' },
		field(_t('Type'), typeSel, 4),
		field(_t('Label'), label, 4), field(_t('Amount'), amount, 2),
		field(_t('Payer'), payerCtl, 4), field(_t('Due'), due, 4),
		field(_t('Reference'), ref, 4, _t('Goes on the bank transfer for automatic matching')),
		field(_t('Event'), eventSel, 4), field(_t('New event'), newEvent, 4),
		h('div', { class: 'lr-f col-12' }, checkField(_t('Already received'), gotIt)),
		formActions(submit));
	const draft = persistForm(form, APP + '.erfassen-eingang');
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Finances'), title: _t('New entry'),
			lede: _t('For money the group still expects – e.g. camp fees. Incoming bank payments are matched automatically.') }), form);
}

async function viewBankdaten(v, ME, { api, coreApi }) {
	if (!ME.person) {
		put(v, lrPageHeader({ kicker: _t('Leiterrunde · Finances'), title: _t('Bank details') }),
			h('p', { class: 'lr-empty' }, _t('Your account is not linked to a person.')));
		return;
	}
	bankForm(v, ME, { api, coreApi }, ME.person.id, true);
}

async function bankForm(v, ME, { api, coreApi }, personId, isOwn) {
	const data = await api('/bank/' + personId).catch((e) => { toast(e.message); return null; });
	if (data === null) { location.hash = '#/auslagen'; return; }
	const holder = h('input', { value: data.holder || '' });
	const iban = h('input', { value: '', placeholder: data.has_details ? data.iban_masked : 'DE00 0000 0000 0000 0000 00', autocomplete: 'off' });
	const bic = h('input', { value: data.bic || '', autocomplete: 'off' });
	const revealBtn = h('button', { class: 'lr-btn quiet', onclick: async () => {
		if (revealBtn.dataset.full) {
			revealBtn.textContent = data.iban_masked + ' ';
			delete revealBtn.dataset.full;
			return;
		}
		try {
			const full = await api('/bank/' + personId + '?reveal=1');
			if (full.iban) { revealBtn.textContent = full.iban + ' '; revealBtn.dataset.full = '1'; }
		} catch (e) { toast(e.message); }
	} }, (data.iban_masked || '–') + ' ');
	const save = h('button', { class: 'lr-btn', onclick: async () => {
		if (!iban.value.trim()) { toast(_t('Please enter the IBAN')); return; }
		try {
			await api('/bank/' + personId, { method: 'PUT', json: { iban: iban.value, bic: bic.value || null, holder: holder.value || null } });
			toast(_t('Saved'), false); bankForm(v, ME, { api, coreApi }, personId, isOwn);
		} catch (e) { toast(e.message); }
	} }, _t('Save'));
	const del = data.has_details ? h('button', { class: 'lr-btn secondary', onclick: async () => {
		if (!confirm(_t('Delete the stored bank details?'))) return;
		try { await api('/bank/' + personId, { method: 'DELETE' }); toast(_t('Deleted'), false); bankForm(v, ME, { api, coreApi }, personId, isOwn); }
		catch (e) { toast(e.message); }
	} }, _t('Delete')) : null;
	const back = isOwn ? backTo('#/auslagen', _t('Back')) : h('button', { class: 'lr-btn quiet', onclick: () => viewAuslagen(v, ME, { api, coreApi }) }, _t('Back'));
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Finances'), title: _t('Bank details'),
			lede: isOwn
				? _t('Your IBAN is used by the treasury to pay out approved expenses. It is stored encrypted and only visible to you and the treasury.')
				: _t('Bank details for payouts. The user is notified when you change them.') }),
		h('div', { class: 'lr-form lr-formgrid' },
			data.has_details ? h('div', { class: 'lr-f col-12' }, h('label', {}, _t('Stored IBAN')), revealBtn) : null,
			field(_t('Account holder'), holder, 4),
			field(_t('IBAN'), iban, 5, data.has_details ? _t('saved – enter a new one to replace it') : null),
			field(_t('BIC (optional)'), bic, 3),
			formActions(save, del, back)));
}

/** Old addresses, still used in bookmarks, notifications and other apps. */
const MOVED = Object.fromEntries(Object.entries({
	'#/erfassen': '#/auslagen/neu',
	'#/erfassen/auslage': '#/auslagen/neu',
	'#/erfassen/eingang': '#/zahlungen/neu',
	'#/bankdaten': '#/auslagen/bankdaten',
	'#/umsaetze': '#/bank',
	'#/buecher': '#/bank/buecher',
	'#/buch-neu': '#/bank/buch-neu',
	'#/import': '#/bank/import',
	'#/konten': '#/einstellungen/konten',
	'#/konto-neu': '#/einstellungen/konto-neu',
}).map(([from, to]) => [from, async () => { location.replace(to); }]));

mountApp({
	appId: APP,
	title: _t('Finances'),
	nav: NAV,
	routes: {
		'#/auslagen': viewAuslagen,
		'#/auslagen/neu': viewErfassen,
		'#/auslagen/bankdaten': viewBankdaten,
		'#/zahlungen': viewZahlungen,
		'#/zahlungen/neu': viewErfassen,
		'#/bank': viewUmsaetze,
		'#/bank/buecher': viewBuecher,
		'#/bank/buch-neu': viewBuchNeu,
		'#/bank/import': viewImport,
		'#/einstellungen': viewEinstellungen,
		'#/einstellungen/konten': viewKonten,
		'#/einstellungen/konto-neu': viewKontoNeu,
		'#/einstellungen/abruf': viewAbruf,
		'#/einstellungen/kategorien': viewKategorien,
		...MOVED,
	},
	defaultRoute: '#/auslagen',
});
