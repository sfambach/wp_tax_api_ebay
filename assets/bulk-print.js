/**
 * Matrix no. 4 (stage 1.1): «Print labels 62 mm …» and «Print inserts …» of the shipping list's bar. After the bar's own
 * confirm dialog the ticked parcels print one after the other, each through the function its row's button runs
 * (taxebayPrintLabel in label-link.js, taxebayPrintInsert in insert-picture.js), so the label module's rule decides the
 * printer as for one. Every row says what came of it in the message field; nothing fails quietly.
 */
(function () {
	'use strict';

	var words = window.taxebayBulk;

	function say(text, tone) {
		if (typeof window.taxmodMessage === 'function') {
			window.taxmodMessage(text, tone);
		} else if (tone === 'bad') {
			window.alert(text);
		}
	}

	function fill(text, first, second) {
		return text.replace('%1$s', first).replace('%1$d', first).replace('%2$s', second).replace('%2$d', second).replace('%s', first);
	}

	async function one(chosen, box) {
		var row = box.closest('tr');
		var orders = box.value;

		if (chosen === words.label) {
			var button = row ? row.querySelector('[data-taxebay-link]') : null;

			if (!button) {
				say(fill(words.noLabel, orders), 'bad');
				return false;
			}

			var result = await window.taxebayPrintLabel(button);

			if (result.ok) {
				say(fill(words.printed, orders), 'ok');
			} else {
				say(result.text ? fill(words.failed, orders, result.text) : fill(words.cancelled, orders), 'bad');
			}

			return result.ok;
		}

		var link = row ? row.querySelector('a[data-taxebay-insert]') : null;

		if (!link) {
			say(fill(words.noInsert, orders), 'bad');
			return false;
		}

		try {
			if (await window.taxebayPrintInsert(link.href)) {
				say(fill(words.inserted, orders), 'ok');
				return true;
			}

			say(fill(words.cancelled, orders), 'bad');
		} catch (failure) {
			say(fill(words.failed, orders, failure.message), 'bad');
		}

		return false;
	}

	// On the document, after the bar's own onsubmit: while its confirm dialog asks, the submit is already prevented and left alone;
	// the confirmed submit comes here before live.js on window, which leaves a prevented one alone in turn.
	document.addEventListener('submit', async function (event) {
		var form = event.target;
		var select = form && form.classList && form.classList.contains('bulkactions') ? form.querySelector('select') : null;
		var chosen = select ? select.value : '';

		if (event.defaultPrevented || !words || (chosen !== words.label && chosen !== words.insert)) {
			return;
		}

		event.preventDefault();
		var boxes = Array.prototype.slice.call(document.querySelectorAll('input[name="selected[]"][form="' + form.id + '"]:checked'));

		if (!boxes.length) {
			say(words.none, 'bad');
			return;
		}

		var apply = form.querySelector('[type="submit"]');
		var done = 0;

		if (apply) {
			apply.disabled = true;
		}

		try {
			for (var i = 0; i < boxes.length; i++) {
				// One after the other: each print dialog waits for its answer before the next parcel's opens.
				if (await one(chosen, boxes[i])) {
					done++;
				}
			}
		} finally {
			if (apply) {
				apply.disabled = false;
			}

			say(fill(words.done, String(done), String(boxes.length)), done === boxes.length ? 'ok' : 'info');
		}
	});
}());
