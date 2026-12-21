<?php
/**
 * Humble HTTP Agent Dummy
 * 
 * This class is designed to respond to HumbleHttpAgent calls
 * but to return a predefined HTML response rather than
 * actually making HTTP requests.
 * 
 * @version 1.5
 * @date 2014-05-07
 * @author Keyvan Minoukadeh
 * @copyright 2014 Keyvan Minoukadeh
 * @license http://www.gnu.org/licenses/agpl-3.0.html AGPL v3
 */

class HumbleHttpAgentDummy
{
	public $userAgentDefault;
	public $siteConfigBuilder = null;
	public $referer;
	
	protected $body = '';
	protected $headers = "HTTP/1.1 200 OK\r\nContent-Type: text/html; charset=utf-8\r\n\r\n";
	
	function __construct($body, $headers=null) {
		$this->body = $body;
		if (isset($headers)) $this->headers = $headers;
	}
	
	public function isDeadlineExceeded() {
		return false;
	}

	public function fetchAll(array $urls) {
		return;
	}

	// fetch all URLs without following redirects
	public function get($url, $remove=false, $gzdecode=true) {
		return array(
			'body' => $this->body,
			'headers' => $this->headers,
			'status_code' => 200,
			'effective_url' => $url
		);
	}
}