<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Licence obligations of the bundled code: the licence texts that must travel with it,
 * change notices in modified third-party files, and the AGPL section 13 source offer.
 * The licence files are easy to lose when a library is upgraded (SimplePie's was).
 */
final class LicenceFilesTest extends TestCase
{
    #[DataProvider('licenceFiles')]
    public function testLicenceTextIsBundled(string $path, string $marker): void
    {
        $file = FTR_APP_DIR . '/' . $path;
        $this->assertFileExists($file);
        $this->assertStringContainsString($marker, file_get_contents($file), $path);
    }

    public static function licenceFiles(): array
    {
        return [
            'application, AGPL-3.0' => ['license.txt', 'GNU AFFERO GENERAL PUBLIC LICENSE'],
            'Readability, Rolling Curl, Bootstrap: Apache-2.0' => ['LICENSE-Apache-2.0.txt', 'Apache License'],
            'SimplePie: BSD-3-Clause' => ['libraries/simplepie/LICENSES/BSD-3-Clause.txt', 'Redistributions of source code must retain'],
            'SimplePie src/HTTP/Response.php: MIT' => ['libraries/simplepie/LICENSES/MIT.txt', 'Permission is hereby granted'],
            'htmLawed: LGPL-3' => ['libraries/htmLawed/LICENSE-LGPL3', 'GNU LESSER GENERAL PUBLIC LICENSE'],
            'htmLawed: GPL-2' => ['libraries/htmLawed/LICENSE-GPL2', 'GNU GENERAL PUBLIC LICENSE'],
            'CodeMirror: MIT' => ['admin/codemirror/LICENSE', 'Marijn Haverbeke'],
            'html5php: MIT' => ['libraries/html5php/LICENSE.txt', 'Permission is hereby granted'],
            'Zend: BSD' => ['libraries/Zend/LICENSE.txt', 'Redistributions of source code must retain'],
            'FeedWriter: GPL-3.0' => ['libraries/feedwriter/upstream/COPYING', 'GNU GENERAL PUBLIC LICENSE'],
            'Text_LanguageDetect: BSD' => ['libraries/language-detect/LICENSE-BSD-3-Clause.txt', 'Redistributions of source code must retain'],
        ];
    }

    /** Apache-2.0 section 4(b) and GPL/LGPL section 5(a): modified files say that they were changed. */
    #[DataProvider('modifiedThirdPartyFiles')]
    public function testModifiedThirdPartyFileCarriesAChangeNotice(string $path): void
    {
        $head = substr(file_get_contents(FTR_APP_DIR . '/' . $path), 0, 4096);
        $this->assertStringContainsString('Changed in this fork', $head, $path);
    }

    public static function modifiedThirdPartyFiles(): array
    {
        return [
            'Readability, Apache-2.0' => ['libraries/readability/Readability.php'],
            'JSLikeHTMLElement' => ['libraries/readability/JSLikeHTMLElement.php'],
            'Rolling Curl, Apache-2.0' => ['libraries/humble-http-agent/RollingCurl.php'],
            'htmLawed, LGPL-3 / GPL-2+' => ['libraries/htmLawed/htmLawed.php'],
        ];
    }

    /** AGPL section 13: a modified version must offer its own source to its network users. */
    public function testWebUiLinksToTheSourceOfThisVersion(): void
    {
        $this->assertStringContainsString(
            'https://github.com/sinerova/fivefilters-full-text-rss-docker',
            file_get_contents(FTR_APP_DIR . '/index.php')
        );
    }
}
