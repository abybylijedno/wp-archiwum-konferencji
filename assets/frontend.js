(function () {
	'use strict';
	var root = document.querySelector('.ak-archive');
	if (!root) { return; }
	var input = root.querySelector('.ak-filter');
	var recs = root.querySelectorAll('.ak-rec');
	var events = root.querySelectorAll('.ak-event');
	var nomatch = root.querySelector('.ak-nomatch');

	input.addEventListener('input', function () {
		var q = input.value.trim().toLowerCase();
		var shown = 0;
		recs.forEach(function (r) {
			var hit = !q || r.getAttribute('data-search').indexOf(q) !== -1;
			r.hidden = !hit;
			if (hit) { shown++; }
		});
		events.forEach(function (ev) {
			var any = ev.querySelector('.ak-rec:not([hidden])');
			ev.hidden = !any;
			if (q && any) { ev.open = true; }
		});
		nomatch.hidden = shown !== 0;
	});
})();
