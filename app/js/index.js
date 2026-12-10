$(function () {
	var baseUrl = window.location.protocol + '//' + window.location.host + window.location.pathname.replace(/(\/index\.php|\/)$/, '');

	// Endpoint URLs and the bookmarklet are filled in here: the Content-Security-Policy allows no inline script.
	$('.ftr-base-url').text(baseUrl);
	$('#ftr-bookmarklet')
		.attr('href', "javascript:location.href='" + baseUrl + "/makefulltextfeed.php?url='+encodeURIComponent(document.location.href);")
		.click(function () {
			alert('drag to bookmarks toolbar');
			return false;
		});

	// Remove http scheme from urls before submitting.
	$('#form').submit(function () {
		$('#url').val($('#url').val().replace(/^http:\/\//i, '').replace(/^https:\/\//i, 'sec://'));
	});

	$('#url, #key, #max, #links, #exc').popover({offset: 10, placement: 'left', trigger: 'focus', html: true});
	$('a[rel=tooltip]').tooltip();
});
