<?php
class DisableSimplePieSanitize extends \SimplePie\Sanitize {
	function sanitize($data, $type, $base = '') {
		return $data;
	}
}