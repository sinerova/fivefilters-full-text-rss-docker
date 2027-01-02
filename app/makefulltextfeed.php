<?php
declare(strict_types=1);

// Full-Text RSS: Create Full-Text Feeds
// Author: Keyvan Minoukadeh
// Copyright (c) 2017 Keyvan Minoukadeh
// License: AGPLv3
// More info: http://fivefilters.org/content-only/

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

// Usage: makefulltextfeed.php?url=example.org/feed.xml, with the address of a feed or of a page.
// The parameters are in docs/CONFIGURATION.md.

require __DIR__ . '/bootstrap.php';
$options = Options::load();
if (is_file(__DIR__ . '/custom_init.php')) {
    require __DIR__ . '/custom_init.php';
}
Service::answer($options, $_GET, false);
