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
				selects.forEach(function (select) {
					pairs.forEach(function (pair) {
						select.add(new Option(pair[1], pair[0]));
					});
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
