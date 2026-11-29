/**
 * «Send again» (D-1168): the stock lots come when the first resend dialog opens, not with the page — the stock module
 * reads its whole book for them (live checks 50/52).
 */
(function () {
	'use strict';

	var loading = null;

	function load() {
		var selects = document.querySelectorAll('select[data-taxebay-lots]');

		if (loading || selects.length === 0) {
			return;
		}

		loading = fetch(taxebayLots.url, { credentials: 'same-origin' })
			.then(function (answer) { return answer.ok ? answer.json() : []; })
			.then(function (pairs) {
				if (!Array.isArray(pairs) || pairs.length === 0) {
					return;
				}

				selects.forEach(function (select) {
					pairs.forEach(function (pair) {
						select.add(new Option(pair[1], pair[0]));
					});
					// With one option the modeller draws the select greyed, disabled and a hidden field of the same name
					// beside it (D-1504); with the lots it is a choice again, and the hidden field would outvote it.
					select.disabled = false;
					select.style.opacity = '';
					var hidden = select.parentNode.querySelector('input[type="hidden"][name="' + select.name + '"]');

					if (hidden) {
						hidden.remove();
					}
				});
			})
			.catch(function () { loading = null; });
	}

	document.addEventListener('change', function (event) {
		var target = event.target;

		if (target.type === 'checkbox' && target.checked && /-resend$/.test(target.id)) {
			load();
		}
	});

	document.addEventListener('focusin', function (event) {
		if (event.target.matches && event.target.matches('select[data-taxebay-lots]')) {
			load();
		}
	});
})();
