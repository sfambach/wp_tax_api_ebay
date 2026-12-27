/**
 * The «print label» link from DHL's mail (D-976): the plugin fetches that PDF, the Etiketten module's taxmod-label62 crops it to
 * 62 mm and prints it (D-1507). Nothing is stored.
 *
 * Matrix no. 4 (stage 1.1): the row's button and the bar's «Print labels 62 mm …» run the one function, taxebayPrintLabel(button)
 * → Promise<{ ok: boolean, text: string }> — text empty when the print dialog was closed, else why it failed.
 */
(function () {
	'use strict';

	async function printLabel(button) {
		var input = document.getElementById(button.getAttribute('data-taxebay-input'));
		var link = input ? input.value.trim() : '';

		try {
			// A label read since the page was built is matched only on the next view (D-1435): the click asks for it now.
			if (!link && input) {
				var match = await fetch(taxebayLabel.match + '&orders=' + encodeURIComponent(button.getAttribute('data-taxebay-orders') || ''), { credentials: 'same-origin' });
				link = match.ok ? String((await match.json()).link || '') : '';
				input.value = link;
			}

			if (!link) {
				return { ok: false, text: taxebayLabel.noLink };
			}

			var response = await fetch(taxebayLabel.fetch + '&url=' + encodeURIComponent(link), { credentials: 'same-origin' });

			if (!response.ok) {
				throw new Error((await response.text()).replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 200));
			}

			// Stefan 30.11. «bis auf die Schnittkanten», «Proportion beibehalten»: the Post stamp's corner crosses are left out, so the
			// label fills the tape; the label module keeps the proportions and drops crosses only where all four corners have one.
			if (await taxmodLabel62.run(new Blob([await response.arrayBuffer()], { type: 'application/pdf' }), button.getAttribute('data-taxebay-link'), { cutMarks: true })) {
				// tax_mail deletes a printed label after 14 days; a failed note only means it waits the full 30.
				fetch(taxebayLabel.printed, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams({ url: link }) }).catch(function () {});

				return { ok: true, text: '' };
			}

			// The label module said itself what went wrong, or the dialog was closed.
			return { ok: false, text: '' };
		} catch (failure) {
			return { ok: false, text: taxebayLabel.failed + ' ' + failure.message };
		}
	}

	window.taxebayPrintLabel = printLabel;

	document.addEventListener('click', async function (event) {
		var button = event.target.closest('[data-taxebay-link]');

		if (!button) {
			return;
		}

		event.preventDefault();
		// D-1661: the shared button is locked by the modeller's live.js from the click; an older one locks here.
		button.disabled = true;

		try {
			var result = await printLabel(button);

			if (!result.ok && result.text) {
				window.alert(result.text);
			}
		} finally {
			button.disabled = false;
			button.dispatchEvent(new CustomEvent('taxmod:done', { bubbles: true }));
		}
	});
}());
