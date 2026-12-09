(function () {
	var baseUrl = window.location.protocol + '//' + window.location.host + window.location.pathname.replace(/(\/index\.php|\/)$/, '');
	$(document).ready(function () {
		// Fill in endpoint base URLs without inline scripts or document.write().
		$('.ftr-base-url').text(baseUrl);
		var bookmarklet = $('#ftr-bookmarklet');
		if (bookmarklet.length) {
			bookmarklet.attr('href', "javascript:location.href='" + baseUrl + "/makefulltextfeed.php?url='+encodeURIComponent(document.location.href);");
			bookmarklet.click(function (e) {
				e.preventDefault();
				alert('drag to bookmarks toolbar');
				return false;
			});
		}
		// Remove http scheme from urls before submitting.
		$('#form').submit(function () {
			$('#url').val($('#url').val().replace(/^http:\/\//i, ''));
			$('#url').val($('#url').val().replace(/^https:\/\//i, 'sec://'));
			return true;
		});
		// Popovers.
		$('#url').popover({offset: 10, placement: 'left', trigger: 'focus', html: true});
		$('#key').popover({offset: 10, placement: 'left', trigger: 'focus', html: true});
		$('#max').popover({offset: 10, placement: 'left', trigger: 'focus', html: true});
		$('#links').popover({offset: 10, placement: 'left', trigger: 'focus', html: true});
		$('#exc').popover({offset: 10, placement: 'left', trigger: 'focus', html: true});
		// Tooltips.
		$('a[rel=tooltip]').tooltip();
	});
})();
