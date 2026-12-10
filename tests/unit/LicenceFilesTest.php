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

    /** BSD clause 1: "the above copyright notice" has to be above the conditions. */
    public function testTextLanguageDetectLicenceCarriesTheCopyrightLines(): void
    {
        $text = file_get_contents(FTR_APP_DIR . '/libraries/language-detect/LICENSE-BSD-3-Clause.txt');
        $this->assertStringContainsString('Copyright (c) 2005-2006 Nicholas Pisarro', $text);
        $this->assertStringContainsString('Copyright (c) 2011 Christian Weiske', $text);
    }

    /** FeedWriter is GPL-3.0: section 5(a) asks for a relevant date with the change notice. */
    public function testFeedWriterNoticeDatesItsChanges(): void
    {
        $this->assertMatchesRegularExpression(
            '/Changes made in this repository on \d{4}-\d{2}-\d{2}/',
            file_get_contents(FTR_APP_DIR . '/libraries/feedwriter/upstream/NOTICE.md')
        );
    }

    /**
     * AGPL section 5(a): the modified work carries prominent notices that it was changed, with a
     * relevant date. The changelog is the notice that ships in the image, so every fork release in
     * it is dated, and FiveFilters' own entries follow unchanged.
     */
    public function testChangelogStartsWithDatedNoticesOfThisModifiedVersion(): void
    {
        $changelog = str_replace("\r\n", "\n", file_get_contents(FTR_APP_DIR . '/changelog.txt'));
        $upstreamStart = strpos($changelog, "\n3.8.2 (unreleased)\n");
        $this->assertNotFalse($upstreamStart, "FiveFilters' own entries start at 3.8.2 (unreleased)");
        $fork = substr($changelog, 0, $upstreamStart);

        $this->assertStringContainsString('This is a modified version of Full-Text RSS 3.8', $fork);
        $this->assertMatchesRegularExpression('/Since \d{4}-\d{2}-\d{2} it has been changed/', $fork);

        preg_match_all('/^(\d+\.\d+\.\d+-hardened)\b(.*)$/m', $fork, $releases, PREG_SET_ORDER);
        $this->assertSame(
            ['3.8.3-hardened', '3.8.2-hardened', '3.8.1-hardened'],
            array_slice(array_column($releases, 1), -3),
            'the released versions are listed, newest first'
        );
        foreach ($releases as [, $version, $rest]) {
            $this->assertMatchesRegularExpression('/^ \(\d{4}-\d{2}-\d{2}\)$/', $rest, "$version has a release date");
        }
    }

    /**
     * AGPL section 5(a) for the web UI, which is what network users see. It credits FiveFilters.org
     * as the original developer without saying that FiveFilters.org maintains or supports this copy.
     */
    public function testWebUiSaysThisIsADatedModifiedVersion(): void
    {
        $html = file_get_contents(FTR_APP_DIR . '/index.php');

        $this->assertSame(1, preg_match('/<h1\b.*?<\/h1>/s', $html, $h1));
        $this->assertStringContainsString('modified version', $h1[0]);
        $this->assertMatchesRegularExpression('/since \d{4}-\d{2}-\d{2} it has been changed and maintained at/', $html);
        $this->assertStringNotContainsString('developed and maintained by FiveFilters.org', $html);
        $this->assertStringNotContainsString('mailto:help@fivefilters.org', $html);
    }

    /** AGPL section 13: a modified version must offer its own source to its network users. */
    public function testWebUiLinksToTheSourceOfThisVersion(): void
    {
        $this->assertStringContainsString(
            'https://github.com/sinerova/fivefilters-full-text-rss-docker',
            file_get_contents(FTR_APP_DIR . '/index.php')
        );
    }

    /** The licence tab names a licence for every bundled component the UI or admin pages load. */
    #[DataProvider('webUiComponents')]
    public function testWebUiLicenceTabNamesEachBundledComponent(string $component, string $licence): void
    {
        $this->assertMatchesRegularExpression(
            '/<li>' . preg_quote($component, '/') . '\b[^<]*: <a [^>]*>' . preg_quote($licence, '/') . '</',
            file_get_contents(FTR_APP_DIR . '/index.php')
        );
    }

    public static function webUiComponents(): array
    {
        return [
            'Readability' => ['PHP Readability', 'Apache License v2'],
            'SimplePie' => ['SimplePie', 'BSD'],
            'FeedWriter' => ['FeedWriter', 'GPL v3'],
            'Humble HTTP Agent' => ['Humble HTTP Agent', 'AGPL v3'],
            'Zend' => ['Zend', 'New BSD'],
            'Rolling Curl' => ['Rolling Curl', 'Apache License v2'],
            'HTML5-PHP' => ['HTML5-PHP', 'MIT'],
            'htmLawed' => ['htmLawed', 'LGPL v3'],
            'Text_LanguageDetect' => ['Text_LanguageDetect', 'BSD'],
            'jQuery' => ['jQuery', 'MIT'],
            'Bootstrap' => ['Bootstrap', 'Apache License v2'],
            'CodeMirror' => ['CodeMirror', 'MIT'],
        ];
    }

    /**
     * GPL and LGPL: the image distributes Debian packages and a PHP build, so their source code is published
     * from the same place, as the "-source" image built in the same bake run as the image. The image says so.
     */
    public function testReleaseBuildPublishesTheSourceImageWithTheImage(): void
    {
        $root = __DIR__ . '/../..';
        $bake = str_replace("\r\n", "\n", file_get_contents("$root/docker-bake.hcl"));
        $this->assertMatchesRegularExpression('/group "default" \{\s*targets = \["all", "sources"\]/', $bake);
        $this->assertSame(1, preg_match('/^target "sources" \{\n(.*?)\n\}/ms', $bake, $sources));
        $this->assertStringContainsString('target = "sources"', $sources[1]);
        $this->assertStringContainsString('"${IMAGE}:${VERSION}-source"', $sources[1]);
        $this->assertStringContainsString('"${IMAGE}:latest-source"', $sources[1]);
        $this->assertSame(1, preg_match('/^target "all" \{\n(.*?)\n\}/ms', $bake, $all));
        $this->assertSame(
            preg_match('/platforms = (\[.*\])/', $all[1], $p1) ? $p1[1] : null,
            preg_match('/platforms = (\[.*\])/', $sources[1], $p2) ? $p2[1] : null,
            'the source image has the same platforms as the image'
        );

        $dockerfile = str_replace("\r\n", "\n", file_get_contents("$root/Dockerfile"));
        $this->assertMatchesRegularExpression('/^FROM scratch AS sources$/m', $dockerfile);
        $this->assertStringContainsString('docker/SOURCE-CODE.txt /usr/local/share/doc/SOURCE-CODE.txt', $dockerfile);
        $this->assertStringContainsString('-source', file_get_contents("$root/docker/SOURCE-CODE.txt"));
    }

    /**
     * The base image links PHP against GNU Readline (GPL-3; incompatible with the PHP License of PHP up to 8.5). The image
     * compiles PHP again without any readline library and must not take the base image's PHP or keep GNU Readline.
     */
    public function testImageCompilesPhpWithoutGnuReadline(): void
    {
        $root = __DIR__ . '/../..';
        $dockerfile = str_replace("\r\n", "\n", file_get_contents("$root/Dockerfile"));
        $this->assertSame(1, preg_match('/^FROM --platform=\$BUILDPLATFORM \S+ AS php-build\n(.*?)\n\n/ms', $dockerfile, $build));
        $this->assertStringNotContainsString('libreadline-dev', $build[1]);
        $this->assertStringNotContainsString('libedit-dev', $build[1]);
        $this->assertMatchesRegularExpression("/for opt in [^;]*\"'--with-readline'\"/", $build[1], 'the base image\'s --with-readline is removed');
        $this->assertStringContainsString("'--without-readline'", $build[1]);
        // Compiled on the build platform, but with the configure command of the target platform's base image
        // (its --build and --with-libdir differ per platform), read in a stage that runs on the target platform.
        $this->assertSame(1, preg_match('/^FROM (\S+) AS php-target\n(.*?)\n\n/ms', $dockerfile, $target));
        $this->assertSame('${PHP_IMAGE}', $target[1]);
        $this->assertStringContainsString('> /out/configure-command', $target[2]);
        $this->assertStringContainsString('COPY --from=php-target /out/ /target/', $build[1]);
        $this->assertStringContainsString('cmd="$(cat /target/configure-command)"', $build[1]);
        $this->assertStringNotContainsString('php -i', $build[1], 'php-build must not read the build platform\'s configure command');
        $this->assertSame(1, preg_match('/^FROM \S+ AS runtime-os\n(.*?)\n\n/ms', $dockerfile, $runtime));
        $this->assertStringContainsString('COPY --from=php-build /out/ /', $runtime[1]);
        $this->assertStringNotContainsString('libedit2', $runtime[1]);
        $this->assertStringContainsString('dpkg --purge $readline', $runtime[1]);
        $smoke = file_get_contents("$root/tests/container/smoke.sh");
        $this->assertStringContainsString('php -m | grep -qix readline', $smoke);
    }

    /** docs/, tests/, Readme.md and AGENTS.md are AGPL-3.0-or-later, like the application. */
    public function testTestSuitePackageDeclaresTheSameLicenceAsTheApplication(): void
    {
        $composer = json_decode(file_get_contents(__DIR__ . '/../composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('AGPL-3.0-or-later', $composer['license']);
    }
}
