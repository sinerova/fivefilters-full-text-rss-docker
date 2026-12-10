$(function () {
	// Filter the list of site config files as the user types.
	$('#search').keyup(function () {
		var query = $(this).val();
		$('#list li').each(function () {
			$(this).toggle($(this).text().indexOf(query) >= 0);
		});
	});

	$('form.ftr-delete-form').submit(function () {
		return confirm('Are you sure?');
	});

	var config = document.getElementById('config');
	if (config) {
		CodeMirror.fromTextArea(config, {lineNumbers: true, theme: 'default', lineWrapping: true});
	}
});
