<?php
declare(strict_types=1);

// Full-Text RSS: Simple extraction - results in JSON
// Author: Keyvan Minoukadeh
// Copyright (c) 2014 Keyvan Minoukadeh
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

// Usage: extract.php?url=example.org/article.html, with the address of a page, as a GET or POST request.
// The answer is a JSON object with the title, content, author, excerpt, date, language and more.
// The parameters are in docs/CONFIGURATION.md.

require __DIR__ . '/bootstrap.php';
$options = Options::load();
if (is_file(__DIR__ . '/custom_init.php')) {
    require __DIR__ . '/custom_init.php';
}
// A page, never a feed, as JSON with an excerpt. Without &lang=, the language is guessed if the page does not declare it.
Service::answer($options, ['accept' => 'html', 'format' => 'json', 'summary' => '1'] + $_POST + $_GET + ['lang' => $_POST['l'] ?? $_GET['l'] ?? '2'], true);
