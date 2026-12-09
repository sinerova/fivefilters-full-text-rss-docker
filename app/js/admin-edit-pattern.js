(function () {
	$(document).ready(function () {
		$('input#search').bind('keyup', function () {
			var inputString = $(this).val();
			var items = $('ul#list li');
			items.hide();
			items.each(function () {
				var item = $(this).text().toString();
				if (item.indexOf(inputString) >= 0) {
					$(this).show();
				}
			});
		});

		$('form.ftr-delete-form').submit(function () {
			return confirm('Are you sure?');
		});

		var configArea = document.getElementById('config');
		if (configArea && typeof CodeMirror !== 'undefined') {
			CodeMirror.fromTextArea(configArea, {
				lineNumbers: true,
				theme: 'default',
				lineWrapping: true
			});
		}
	});
})();
