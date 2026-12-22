/* WDL Rezervace – rezervační formulář (bez jQuery). */
(function () {
	'use strict';

	if (typeof window.WDLR === 'undefined') {
		return;
	}

	var cfg = window.WDLR;
	var t = cfg.i18n;

	function post(action, data) {
		var body = new FormData();
		body.append('action', 'wdlr_' + action);
		body.append('nonce', cfg.nonce);
		Object.keys(data).forEach(function (k) {
			body.append(k, data[k]);
		});
		return fetch(cfg.ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin' })
			.then(function (r) {
				return r.json().catch(function () {
					return { success: false, data: { message: t.error } };
				});
			});
	}

	function pad(n) {
		return (n < 10 ? '0' : '') + n;
	}

	function init(root) {
		var state = {
			serviceId: root.querySelector('input[name="service_id"]').value || '',
			serviceLabel: '',
			lockStaff: parseInt(root.dataset.lockStaff || '0', 10),
			staffId: parseInt(root.dataset.lockStaff || '0', 10),
			staffName: '',
			staffList: [],
			year: 0,
			month: 0,
			date: '',
			dateLabel: '',
			time: '',
			available: [],
			minMonth: '',
			maxMonth: ''
		};

		var steps = root.querySelectorAll('.wdlr-step');
		var cal = root.querySelector('[data-calendar]');
		var slotsBox = root.querySelector('[data-slots]');
		var slotsDay = root.querySelector('[data-slots-day]');
		var form = root.querySelector('.wdlr-form');
		var errorBox = root.querySelector('[data-error]');
		var live = root.querySelector('.wdlr-live');

		var staffPicker = root.querySelector('[data-staff-picker]');
		var staffListEl = root.querySelector('[data-staff-list]');

		function setStaffList(btn) {
			try {
				state.staffList = JSON.parse(btn.dataset.staff || '[]');
			} catch (e) {
				state.staffList = [];
			}
			state.staffId = state.lockStaff;
			state.staffName = '';
			if (state.lockStaff && state.staffList.length) {
				state.staffName = state.staffList[0].name;
			}
			renderStaff();
		}

		function renderStaff() {
			if (state.lockStaff || state.staffList.length < 2) {
				staffPicker.hidden = true;
				return;
			}
			var html = '<button type="button" class="wdlr-chip" role="radio" data-staff-id="0" aria-checked="' + (state.staffId === 0) + '">' + escapeHtml(t.anyStaff) + '</button>';
			state.staffList.forEach(function (p) {
				html += '<button type="button" class="wdlr-chip" role="radio" data-staff-id="' + p.id + '" aria-checked="' + (state.staffId === p.id) + '">' + escapeHtml(p.name) + '</button>';
			});
			staffListEl.innerHTML = html;
			staffPicker.hidden = false;
			staffListEl.querySelectorAll('.wdlr-chip').forEach(function (b) {
				b.addEventListener('click', function () {
					state.staffId = parseInt(b.dataset.staffId, 10);
					state.staffName = state.staffId ? b.textContent : '';
					form.elements.staff_id.value = state.staffId;
					state.date = '';
					state.time = '';
					slotsBox.innerHTML = '';
					slotsDay.textContent = t.pickDay;
					renderStaff();
					loadMonth(state.year, state.month);
				});
			});
		}

		var preselected = root.querySelector('.wdlr-service.is-selected');
		if (preselected) {
			state.serviceLabel = preselected.dataset.name + ' · ' + preselected.dataset.meta;
			setStaffList(preselected);
		}

		function show(step) {
			root.dataset.step = step;
			steps.forEach(function (s) {
				s.hidden = String(s.dataset.step) !== String(step);
			});
			var target = root.querySelector('.wdlr-step[data-step="' + step + '"]');
			if (target && step !== 1) {
				var title = target.querySelector('.wdlr-step-title');
				if (title) {
					title.setAttribute('tabindex', '-1');
					title.focus({ preventScroll: true });
				}
			}
			var rect = root.getBoundingClientRect();
			if (rect.top < 0) {
				root.scrollIntoView({ behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'start' });
			}
		}

		/* ---------- Krok 1: služba ---------- */
		root.querySelectorAll('.wdlr-service').forEach(function (btn) {
			btn.addEventListener('click', function () {
				root.querySelectorAll('.wdlr-service').forEach(function (b) {
					b.classList.remove('is-selected');
				});
				btn.classList.add('is-selected');
				state.serviceId = btn.dataset.id;
				state.serviceLabel = btn.dataset.name + ' · ' + btn.dataset.meta;
				form.elements.service_id.value = state.serviceId;
				root.querySelector('[data-chosen-service]').textContent = state.serviceLabel;
				setStaffList(btn);
				form.elements.staff_id.value = state.staffId;
				state.date = '';
				state.time = '';
				slotsBox.innerHTML = '';
				slotsDay.textContent = t.pickDay;
				show(2);
				var now = new Date();
				loadMonth(now.getFullYear(), now.getMonth() + 1);
			});
		});

		/* ---------- Krok 2: kalendář ---------- */
		function loadMonth(year, month) {
			state.year = year;
			state.month = month;
			cal.classList.add('is-loading');
			renderCalendar();
			post('days', { service_id: state.serviceId, staff_id: state.staffId, year: year, month: month }).then(function (res) {
				cal.classList.remove('is-loading');
				if (!res.success) {
					cal.innerHTML = '<p class="wdlr-error">' + escapeHtml((res.data && res.data.message) || t.error) + '</p>';
					return;
				}
				state.available = res.data.days;
				state.minMonth = res.data.minMonth;
				state.maxMonth = res.data.maxMonth;
				renderCalendar();
			}).catch(function () {
				cal.classList.remove('is-loading');
				cal.innerHTML = '<p class="wdlr-error">' + escapeHtml(t.error) + '</p>';
			});
		}

		function renderCalendar() {
			var y = state.year, m = state.month;
			var key = y + '-' + pad(m);
			var first = new Date(y, m - 1, 1);
			var daysInMonth = new Date(y, m, 0).getDate();
			var offset = (first.getDay() + 6) % 7; // pondělí = 0
			var canPrev = state.minMonth && key > state.minMonth;
			var canNext = state.maxMonth && key < state.maxMonth;

			var html = '<div class="wdlr-cal-head">' +
				'<button type="button" class="wdlr-cal-nav" data-nav="-1" aria-label="' + t.prevMonth + '"' + (canPrev ? '' : ' disabled') + '>‹</button>' +
				'<span class="wdlr-cal-month">' + t.months[m - 1] + ' ' + y + '</span>' +
				'<button type="button" class="wdlr-cal-nav" data-nav="1" aria-label="' + t.nextMonth + '"' + (canNext ? '' : ' disabled') + '>›</button>' +
				'</div><div class="wdlr-cal-grid" role="grid">';

			t.weekdays.forEach(function (w) {
				html += '<span class="wdlr-cal-wd">' + w + '</span>';
			});
			for (var i = 0; i < offset; i++) {
				html += '<span></span>';
			}
			for (var d = 1; d <= daysInMonth; d++) {
				var date = key + '-' + pad(d);
				var ok = state.available.indexOf(date) !== -1;
				var cls = 'wdlr-day' + (ok ? ' is-free' : '') + (date === state.date ? ' is-selected' : '');
				html += '<button type="button" class="' + cls + '" data-date="' + date + '"' + (ok ? '' : ' disabled') +
					' aria-pressed="' + (date === state.date) + '">' + d + '</button>';
			}
			html += '</div>';
			cal.innerHTML = html;

			cal.querySelectorAll('[data-nav]').forEach(function (b) {
				b.addEventListener('click', function () {
					var nm = state.month + parseInt(b.dataset.nav, 10), ny = state.year;
					if (nm < 1) { nm = 12; ny--; }
					if (nm > 12) { nm = 1; ny++; }
					loadMonth(ny, nm);
				});
			});
			cal.querySelectorAll('.wdlr-day.is-free').forEach(function (b) {
				b.addEventListener('click', function () {
					state.date = b.dataset.date;
					state.time = '';
					renderCalendar();
					loadSlots();
				});
			});
		}

		function loadSlots(notice) {
			slotsDay.textContent = t.loading;
			slotsBox.innerHTML = '';
			slotsBox.classList.add('is-loading');
			post('slots', { service_id: state.serviceId, staff_id: state.staffId, date: state.date }).then(function (res) {
				slotsBox.classList.remove('is-loading');
				if (!res.success) {
					slotsDay.textContent = (res.data && res.data.message) || t.error;
					return;
				}
				state.dateLabel = res.data.label;
				slotsDay.textContent = notice ? notice + ' ' + res.data.label : res.data.label;
				if (!res.data.slots.length) {
					slotsBox.innerHTML = '<p class="wdlr-muted">' + escapeHtml(t.noSlots) + '</p>';
					return;
				}
				slotsBox.innerHTML = res.data.slots.map(function (s, i) {
					return '<button type="button" role="listitem" class="wdlr-slot" style="--i:' + i + '" data-time="' + s + '">' + s + '</button>';
				}).join('');
				live.textContent = res.data.label + ': ' + res.data.slots.length;
				slotsBox.querySelectorAll('.wdlr-slot').forEach(function (b) {
					b.addEventListener('click', function () {
						state.time = b.dataset.time;
						form.elements.date.value = state.date;
						form.elements.time.value = state.time;
						root.querySelector('[data-summary]').textContent = state.serviceLabel + ' · ' + state.dateLabel + ', ' + state.time +
							(state.staffName ? ' · ' + state.staffName : '');
						errorBox.hidden = true;
						show(3);
					});
				});
			}).catch(function () {
				slotsBox.classList.remove('is-loading');
				slotsDay.textContent = t.error;
			});
		}

		/* ---------- Zpět ---------- */
		root.querySelectorAll('[data-back]').forEach(function (b) {
			b.addEventListener('click', function () {
				show(parseInt(b.dataset.back, 10));
			});
		});

		/* ---------- Krok 3: odeslání ---------- */
		form.addEventListener('submit', function (e) {
			e.preventDefault();
			errorBox.hidden = true;

			if (!form.checkValidity()) {
				form.reportValidity();
				return;
			}

			var submit = form.querySelector('.wdlr-submit');
			var label = submit.textContent;
			submit.disabled = true;
			submit.textContent = t.sending;

			var data = {};
			['service_id', 'staff_id', 'date', 'time', 'name', 'email', 'phone', 'note', 'website'].forEach(function (k) {
				data[k] = form.elements[k].value;
			});
			data.consent = form.elements.consent.checked ? '1' : '';

			post('book', data).then(function (res) {
				submit.disabled = false;
				submit.textContent = label;
				if (res.success) {
					var done = root.querySelector('.wdlr-done');
					if (res.data.title) {
						done.querySelector('[data-done-title]').textContent = res.data.title;
					}
					var when = res.data.when || '';
					done.querySelector('[data-done-when]').textContent = when.charAt(0).toUpperCase() + when.slice(1) +
						(res.data.staff ? ' · ' + res.data.staff : '');
					done.querySelector('[data-done-text]').textContent = res.data.message;
					show(4);
					done.focus({ preventScroll: true });
					form.reset();
					form.elements.staff_id.value = state.staffId;
					return;
				}
				var msg = (res.data && res.data.message) || t.error;
				if (res.data && res.data.code === 'taken') {
					show(2);
					loadMonth(state.year, state.month);
					loadSlots(msg);
					return;
				}
				errorBox.textContent = msg;
				errorBox.hidden = false;
			}).catch(function () {
				submit.disabled = false;
				submit.textContent = label;
				errorBox.textContent = t.error;
				errorBox.hidden = false;
			});
		});

		/* ---------- Start ---------- */
		if (root.dataset.step === '2') {
			var now = new Date();
			loadMonth(now.getFullYear(), now.getMonth() + 1);
		}
	}

	function escapeHtml(s) {
		var d = document.createElement('div');
		d.textContent = s;
		return d.innerHTML;
	}

	function boot() {
		document.querySelectorAll('.wdlr').forEach(init);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', boot);
	} else {
		boot();
	}
})();
