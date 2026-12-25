/* SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Receipt upload for everyone who may submit expenses. Used by the finances
 * app itself and by the event page of leiterrunde_veranstaltungen.
 */
const { h, api, badge, toast, formatDate, formatMoney, put, field, formActions, emptyState, itemCard, listView, viewState } = window.LeiterrundeUI;
const { t: _t, n: _n } = window.LeiterrundeUI.l10n('leiterrunde_finanzen');

const APP = 'leiterrunde_finanzen';
const ACCEPT = 'image/jpeg,image/png,image/heic,application/pdf,.jpg,.jpeg,.png,.heic,.pdf';
const MAX_BYTES = 20 * 1024 * 1024;
const finApi = (path, opts) => api(APP, path, opts);
const today = () => { const d = new Date(); return new Date(d - d.getTimezoneOffset() * 60000).toISOString().slice(0, 10); };

export function methodLabel(m) {
	return { personal: _t('Personal advance'), cash: _t('Cash'), card: _t('Card'), transfer: _t('Bank transfer') }[m] || m;
}

/** Events to choose from: the ones with the user in the team come first. */
export function eventSelect(events) {
	const option = e => h('option', { value: e.id }, e.title + (e.start_date ? ' (' + formatDate(e.start_date) + ')' : ''));
	const mine = events.filter(e => e.in_team), others = events.filter(e => !e.in_team);
	return h('select', {}, h('option', { value: '' }, _t('No event / general')),
		mine.length ? h('optgroup', { label: _t('Your events') }, ...mine.map(option)) : null,
		mine.length && others.length ? h('optgroup', { label: _t('Other events') }, ...others.map(option)) : others.map(option));
}

/** One entry per file. What was sent disappears, what failed stays with its error. */
export function uploadForm({ personId, eventId = null, events = null, accounts = [], onDone }) {
	let rows = [];
	const list = h('div', { class: 'lr-cardsgrid' });
	const eventSel = events ? eventSelect(events) : null;
	const input = h('input', { type: 'file', accept: ACCEPT, multiple: true, 'aria-label': _t('Receipts (photos or PDF)'), onchange: () => {
		for (const file of input.files) addRow(file);
		input.value = '';
		draw();
	} });
	const submit = h('button', { class: 'lr-btn', type: 'button', onclick: send }, '');
	const actions = formActions(submit);

	function addRow(file) {
		if (file.size > MAX_BYTES) { toast(_t('{name} is larger than 20 MB', { name: file.name })); return; }
		// Receipts of one shopping trip were mostly paid the same way.
		const last = rows[rows.length - 1];
		const row = {
			file,
			amount: h('input', { type: 'number', step: '0.01', min: '0.01', inputmode: 'decimal' }),
			date: h('input', { type: 'date', max: today() }),
			desc: h('input', { maxlength: '500' }),
			paid: h('select', { onchange: () => toggleAccount(row) }, ...[
				['personal', _t('I paid it myself, please refund me')],
				['card', _t('With the organization’s card')],
				['cash', _t('With cash from the organization')],
			].map(([value, label]) => h('option', { value, selected: value === (last ? last.paid.value : 'personal') }, label))),
			account: h('select', {}, h('option', { value: '' }, _t('I don’t know')),
				...accounts.map(a => h('option', { value: a.id, selected: !!last && last.account.value === String(a.id) }, a.name))),
			error: h('p', { class: 'lr-small', role: 'alert', style: 'color:var(--color-error-text)', hidden: true }),
		};
		row.accountField = field(_t('Which account does the card belong to?'), row.account, 12);
		toggleAccount(row);
		const url = /^image\/(jpeg|png)$/.test(file.type) ? URL.createObjectURL(file) : null;
		row.release = () => { if (url) URL.revokeObjectURL(url); };
		row.el = itemCard({
			title: file.name,
			trailing: h('button', { class: 'lr-btn quiet', type: 'button', 'aria-label': _t('Remove {name}', { name: file.name }), onclick: () => { drop(row); draw(); } }, _t('Remove')),
			sub: h('div', {},
				url ? h('img', { src: url, alt: '', style: 'max-width:100%;max-height:140px;border-radius:8px;margin-bottom:8px' }) : null,
				h('div', { class: 'lr-formgrid' },
					field(_t('Amount in EUR'), row.amount, 6), field(_t('Date of the receipt'), row.date, 6),
					field(_t('What is it for?'), row.desc, 12),
					field(_t('Who paid?'), row.paid, 12), row.accountField),
				row.error),
		});
		rows.push(row);
	}
	/** With a single account there is nothing to choose, the server takes it. */
	function toggleAccount(row) { row.accountField.style.display = row.paid.value === 'card' && accounts.length > 1 ? '' : 'none'; }
	function drop(row) { row.release(); rows = rows.filter(r => r !== row); }
	function draw() {
		put(list, ...rows.map(r => r.el));
		actions.hidden = !rows.length;
		submit.textContent = _n('Submit %n receipt', 'Submit %n receipts', rows.length);
	}
	async function send() {
		const bad = rows.find(r => !r.amount.validity.valid || !r.date.validity.valid);
		if (bad) { (bad.amount.validity.valid ? bad.date : bad.amount).reportValidity(); return; }
		submit.disabled = true;
		input.disabled = true;
		let sent = 0;
		for (const row of [...rows]) {
			const fd = new FormData();
			fd.append('person_id', personId);
			fd.append('payment_method', row.paid.value);
			if (row.paid.value === 'card' && row.account.value) fd.append('source_account_id', row.account.value);
			const event = eventSel ? eventSel.value : eventId;
			if (event) fd.append('event_id', event);
			if (row.amount.value) fd.append('amount', row.amount.value);
			if (row.date.value) fd.append('expense_date', row.date.value);
			if (row.desc.value.trim()) fd.append('description', row.desc.value.trim());
			fd.append('file', row.file);
			try {
				await finApi('/expenses', { method: 'POST', body: fd });
				drop(row);
				sent++;
			} catch (e) {
				row.error.textContent = e.message;
				row.error.hidden = false;
			}
			draw();
		}
		submit.disabled = false;
		input.disabled = false;
		if (sent) toast(_n('%n receipt submitted', '%n receipts submitted', sent), false);
		if (rows.length) toast(_n('%n receipt could not be submitted', '%n receipts could not be submitted', rows.length));
		else if (sent) onDone();
	}
	draw();
	return h('div', {},
		h('div', { class: 'lr-form lr-formgrid' },
			field(_t('Receipts (photos or PDF)'), input, 6, _t('One file per receipt. You can select several at once. If you leave out the amount or the date, the treasury adds it.')),
			eventSel ? field(_t('Event'), eventSel, 6) : null),
		list, actions);
}

/** Reminder for people who expect a refund but have not stored an IBAN. */
export async function bankHint(personId) {
	const bank = await finApi('/bank/' + personId).catch(() => null);
	if (!bank || bank.has_details) return null;
	return h('p', { class: 'lr-small', style: 'margin:8px 0' }, _t('The treasury needs your IBAN for refunds.'), ' ',
		h('a', { href: OC.generateUrl('/apps/' + APP + '/') + '#/auslagen/bankdaten' }, _t('Add bank details')));
}

/** The "Receipts" tab of an event. */
export async function eventTab(c, event, ME) {
	const caps = ME.caps || {};
	const readAll = !!caps['expenses.readAll'];
	const reload = () => eventTab(c, event, ME);
	const [rows, persons, hint, opts] = await Promise.all([
		finApi('/expenses?event_id=' + event.id),
		readAll ? api('leiterrunde', '/persons/options').catch(() => []) : [],
		ME.person && caps['expenses.submitOwn'] ? bankHint(ME.person.id) : null,
		finApi('/books/options').catch(() => ({ accounts: [] })),
	]);
	const name = id => { const p = persons.find(x => x.id === id); return p ? p.first_name + ' ' + p.last_name : '#' + id; };
	const mayDelete = e => ME.person && e.person_id === ME.person.id && e.submitted_by === ME.uid && e.status === 'pending';
	const remove = async (e) => {
		if (!confirm(_t('Delete this receipt?'))) return;
		try { await finApi('/expenses/' + e.id, { method: 'DELETE' }); toast(_t('Deleted'), false); reload(); }
		catch (er) { toast(er.message); }
	};
	const openFinances = () => {
		viewState('list:auslagen').set({ q: '', f: { status: '', event: String(event.id) } });
		location.href = OC.generateUrl('/apps/' + APP + '/') + '#/auslagen';
	};
	const sum = list => list.reduce((s, e) => s + +(e.amount || 0), 0);
	const valid = rows.filter(e => e.status !== 'rejected');
	const refunds = valid.filter(e => e.payment_method === 'personal' && e.status !== 'paid');
	const lv = listView({
		card: e => itemCard({
			title: e.description || e.category || _t('Receipt'),
			trailing: badge(e.status),
			meta: [e.amount != null ? h('strong', { class: 'num' }, formatMoney(e.amount)) : _t('no amount yet'),
				e.expense_date ? formatDate(e.expense_date) : null,
				methodLabel(e.payment_method),
				readAll ? name(e.person_id) : null],
			sub: e.decision_note ? h('div', { class: 'lr-small lr-muted' }, e.decision_note) : null,
			actions: [
				e.file_id ? h('a', { class: 'lr-btn quiet', href: OC.generateUrl('/apps/' + APP + '/api/expenses/' + e.id + '/file'), target: '_blank', rel: 'noopener' }, _t('Open receipt')) : null,
				mayDelete(e) ? h('button', { class: 'lr-btn quiet', type: 'button', onclick: () => remove(e) }, _t('Delete')) : null,
			].filter(Boolean),
		}),
		empty: readAll ? _t('No receipts for this event yet.') : _t('You have not submitted a receipt for this event yet.'),
	});
	lv.setRows(rows);
	put(c,
		!caps['expenses.submitOwn'] ? null
			: ME.person ? h('div', {},
				h('p', { class: 'lr-muted' }, _t('Upload the receipts for this event here. The treasury checks them and refunds what you paid yourself.')),
				hint, uploadForm({ personId: ME.person.id, eventId: event.id, accounts: opts.accounts, onDone: reload }))
				: emptyState(_t('Your account is not linked to a person.')),
		h('h2', { class: 'lr-section' }, readAll ? _t('All receipts for this event') : _t('Your receipts for this event')),
		rows.length ? h('p', {}, _t('Total: {total} · still to be refunded: {refund}', { total: formatMoney(sum(valid)), refund: formatMoney(sum(refunds)) })) : null,
		lv.el,
		readAll && rows.length ? formActions(h('button', { class: 'lr-btn secondary', type: 'button', onclick: openFinances }, _t('Open in Finances'))) : null);
}

window.LeiterrundeReceipts = { uploadForm, bankHint, eventTab, methodLabel };
