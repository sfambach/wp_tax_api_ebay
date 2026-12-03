/**
 * The «print label» link from DHL's mail (D-976): the plugin fetches that PDF, the Etiketten module's taxmod-label62 crops it to
 * 62 mm and prints it (D-1507). Nothing is stored.
 */
(function () {
	'use strict';

	document.addEventListener('click', async function (event) {
		var button = event.target.closest('[data-taxebay-link]');

		if (!button) {
			return;
		}

		event.preventDefault();
		var input = document.getElementById(button.getAttribute('data-taxebay-input'));
		var link = input ? input.value.trim() : '';

		// D-1661: the shared button is locked by the modeller's live.js from the click; an older one locks here.
		button.disabled = true;

		try {
			// A label read since the page was built is matched only on the next view (D-1435): the click asks for it now.
			if (!link && input) {
				var match = await fetch(taxebayLabel.match + '&orders=' + encodeURIComponent(button.getAttribute('data-taxebay-orders') || ''), { credentials: 'same-origin' });
				link = match.ok ? String((await match.json()).link || '') : '';
				input.value = link;
			}

			if (!link) {
				window.alert(taxebayLabel.noLink);
				return;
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
			}
		} catch (failure) {
			window.alert(taxebayLabel.failed + ' ' + failure.message);
		} finally {
			button.disabled = false;
			button.dispatchEvent(new CustomEvent('taxmod:done', { bubbles: true }));
		}
	});
}());
