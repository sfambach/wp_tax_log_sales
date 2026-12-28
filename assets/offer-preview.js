/**
 * The preview row of an offer follows its description while it is typed (Stefan 28.12.2026, offer 147582). The same rules as
 * OffersPage::preview(): blocks split at empty lines, **bold**, a block of «- » lines is a list, other lines break with <br>.
 * The preview names its field (`data-taxmod-preview-of`); the description is the textarea of that field in the same form.
 */
(function () {
	'use strict';

	function escape(text) {
		return text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
	}

	function bold(line) {
		return escape(line).replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>');
	}

	function render(text) {
		return text.trim().split(/(?:\r\n|\r|\n){2,}/).map(function (block) {
			var lines = block.split(/\r\n|\r|\n/).map(function (l) { return l.trim(); }).filter(function (l) { return l !== ''; });

			if (lines.length === 0) {
				return '';
			}
			if (lines.every(function (l) { return l.indexOf('- ') === 0; })) {
				return '<ul>' + lines.map(function (l) { return '<li>' + bold(l.slice(2)) + '</li>'; }).join('') + '</ul>';
			}

			return '<p>' + lines.map(bold).join('<br>') + '</p>';
		}).join('');
	}

	function previewOf(field) {
		var form = field.form || field.closest('form');
		if (! form) {
			return null;
		}
		var previews = form.querySelectorAll('[data-taxmod-preview-of]');
		for (var i = 0; i < previews.length; i++) {
			if (field.name.indexOf('[' + previews[i].getAttribute('data-taxmod-preview-of') + ']') !== -1) {
				return previews[i];
			}
		}

		return null;
	}

	document.addEventListener('input', function (event) {
		var field = event.target;
		if (! (field instanceof HTMLTextAreaElement) || ! field.name) {
			return;
		}
		var preview = previewOf(field);
		if (preview) {
			preview.innerHTML = render(field.value);
		}
	});
}());

/** «Anpassen» (Stefan 28.12.2026): opens the description field of its form, puts the cursor in it and goes away. */
document.addEventListener('taxmod:action', function (event) {
	'use strict';

	if (event.detail.action !== 'taxmod-offer-adapt') {
		return;
	}
	var button = event.detail.button;
	var form   = button.form || button.closest('form');
	var text   = form ? form.querySelector('.taxmod-offer-text') : null;

	event.detail.done();
	if (! text) {
		return;
	}
	text.hidden = false;
	button.hidden = true;
	var field = text.querySelector('textarea');
	if (field) {
		field.dispatchEvent(new Event('input', { bubbles: true }));
		field.focus();
		field.setSelectionRange(field.value.length, field.value.length);
	}
});
