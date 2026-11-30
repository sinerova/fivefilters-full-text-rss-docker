# Text_LanguageDetect (vendored)

- Package: Text_LanguageDetect, PEAR (https://pear.php.net/package/Text_LanguageDetect,
  source at https://github.com/pear/Text_LanguageDetect).
- Files: `LanguageDetect.php`, `LanguageDetect/*.php`, `lang.dat`, `unicode_blocks.dat`.
- Copyright: Nicholas Pisarro, 2005-2006 (`LanguageDetect.php`, `LanguageDetect/Parser.php`);
  Christian Weiske, 2011 (`LanguageDetect/ISO639.php`). These are the lines in the file headers.
- Licence: BSD. The text is in `LICENSE-BSD-3-Clause.txt`, with the copyright lines above it.

## What upstream says about the licence

Checked on 2026-11-29 against the upstream repository and the links in the files:

- `LanguageDetect.php` says `@license http://www.debian.org/misc/bsd.license BSD`. That address
  now redirects to the OSI page for the 3-Clause BSD licence.
- The other three PHP files and PEAR's `package.xml` link `http://www.opensource.org/licenses/bsd-license.php`,
  where OSI now shows the 2-Clause BSD licence.
- Upstream `composer.json` declares `BSD-2-Clause`.
- The upstream repository has no LICENSE file.

So upstream says BSD, but its references point to both the 2-clause and the 3-clause wording.
The bundled file is the 3-clause text. Its conditions include all of the 2-clause conditions,
so keeping it meets either reading.

## Data: `lang.dat` and `unicode_blocks.dat`

- PEAR's `package.xml` lists both files (`role="data"`) in the package it releases under BSD.
  They are covered by the same licence as the code.
- Both files are byte-identical to upstream (git blobs `c2a44f56e363` and `1f66cac728d7`), and
  to the copies in FiveFilters' Full-Text RSS 3.8.
- `lang.dat` holds statistics only: the 300 most frequent 3-character sequences, by rank, for
  each of 52 languages, and Unicode block counts for 13 of them. It contains no running text.
- The source of the training text is unknown. The upstream README says: "I don't recall where I
  got the original data set." It adds that the data "could be generated from a few random
  wikipedia pages from each language."

When you redistribute this code, keep the copyright lines and the licence text.
