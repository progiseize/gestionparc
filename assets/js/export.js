// Export pop-up (thirdparty tab and intervention card): organs to export, then format.
// Markup printed by GestionParcPrintExportModal() (lib/gestionparc.lib.php).
jQuery(function ($) {
	var $overlay = $('#gp-export-modal-overlay');
	if (!$overlay.length) return;

	function selection() {
		var $boxes = $overlay.find('.gp-export-section');
		var $checked = $boxes.filter(':checked');
		return {
			all: $checked.length === $boxes.length,
			none: $boxes.length > 0 && $checked.length === 0,
			values: $checked.map(function () { return this.value; }).get()
		};
	}

	function refresh() {
		var sel = selection();
		var $toggle = $overlay.find('.gp-export-sections-toggle');
		$toggle.text(sel.all ? $toggle.attr('data-label-none') : $toggle.attr('data-label-all'));
		$overlay.find('.gp-export-card').toggleClass('disabled', sel.none);
		$overlay.find('.gp-export-sections-error').toggle(sel.none);
		$overlay.find('.gp-export-sections-note').toggle(!sel.all && !sel.none);
	}

	function closeModal() {
		$overlay.fadeOut(200);
		$('body').css('overflow', '');
	}

	// Every organ ticked again at each opening
	$(document).on('click', '.gp-open-export-modal', function (e) {
		e.preventDefault();
		$overlay.find('.gp-export-section').prop('checked', true);
		refresh();
		$overlay.fadeIn(200);
		$('body').css('overflow', 'hidden');
	});

	$overlay.on('change', '.gp-export-section', refresh);

	$overlay.on('click', '.gp-export-sections-toggle', function (e) {
		e.preventDefault();
		$overlay.find('.gp-export-section').prop('checked', !selection().all);
		refresh();
	});

	// No parameter when every organ is ticked: complete report, as before
	$overlay.on('click', '.gp-export-card', function (e) {
		e.preventDefault();
		var sel = selection();
		if (sel.none) return;
		var url = $(this).attr('data-url');
		if (!sel.all) url += '&sections=' + sel.values.join(',');
		closeModal();
		window.location.href = url;
	});

	$overlay.on('click', '.gp-modal-close, .gp-modal-close-btn', closeModal);
	$overlay.on('click', function (e) {
		if (e.target === this) closeModal();
	});
});
