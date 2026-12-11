<?php
// Full-Text RSS: Clear Cache
// Author: Keyvan Minoukadeh
// Copyright (c) 2012 Keyvan Minoukadeh
// License: AGPLv3

/*
This program is free software: you can redistribute it and/or modify
it under the terms of the GNU Affero General Public License as published by
the Free Software Foundation, either version 3 of the License, or
(at your option) any later version.

This program is distributed in the hope that it will be useful,
but WITHOUT ANY WARRANTY; without even the implied warranty of
MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
GNU Affero General Public License for more details.

You should have received a copy of the GNU Affero General Public License
along with this program.  If not, see <http://www.gnu.org/licenses/>.
*/

// Usage
// -----
// Set up your scheduler (e.g. cron) to request this file periodically.
// Note: this file must _not_ be named cleancache.php so please rename it.
// We ask you to do this to prevent others from initiating
// the cache cleanup process. It will not run if it's called cleancache.php.

error_reporting(E_ALL ^ E_NOTICE);
ini_set("display_errors", 0);
ini_set("log_errors", 1);

// check file name
if (basename(__FILE__) == 'cleancache.php') die('cleancache.php must be renamed');

require_once dirname(__FILE__).'/libraries/FileCache.php';
require_once dirname(__FILE__).'/config.php';
if (!$options->caching) die('Caching is disabled');

// clean APC cache
if ($options->apc && function_exists('apc_delete')) {
	$_apc_data = apc_cache_info('user');
	foreach ($_apc_data['cache_list'] as $_apc_item) {
		//var_dump($_apc_item); exit;
		// APCu keys incompatible with original APC keys, apparently fixed in newer versions, but not in 4.0.4
		// So let's look for those keys and fix here (ctime -> creation_time, key -> info).
		if (isset($_apc_item['ctime'])) $_apc_item['creation_time'] = $_apc_item['ctime'];
		if (isset($_apc_item['key'])) $_apc_item['info'] = $_apc_item['key'];
		if ($_apc_item['ttl'] > 0 && ($_apc_item['ttl'] + $_apc_item['creation_time'] < time())) {
			apc_delete($_apc_item['info']);
		}
	}
}

// clean the rss (non-key) and rss (key) caches: expired entries, and the files of earlier versions' Zend_Cache
foreach (array('rss', 'rss-with-key') as $_dir) {
	$cache = new FileCache($options->cache_dir.'/'.$_dir, $options->cache_time*60, (int)$options->cache_directory_level);
	$cache->clean();
}