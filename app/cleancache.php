<?php
declare(strict_types=1);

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

ini_set('display_errors', '0');
ini_set('log_errors', '1');

if (basename(__FILE__) === 'cleancache.php') die('cleancache.php must be renamed');

require __DIR__ . '/libraries/FileCache.php';
require __DIR__ . '/config.php';
$options = Options::load();
foreach (['rss', 'rss-with-key'] as $folder) {
    new FileCache("$options->cache_dir/$folder", $options->cache_time * 60, $options->cache_directory_level)->clean();
}
