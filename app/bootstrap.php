<?php
declare(strict_types=1);

// What both endpoints start with: error handling and class loading.

libxml_use_internal_errors(true);
ini_set('display_errors', '0'); // errors go to the log: in a response they would break the XML and show paths
ini_set('log_errors', '1');

// Each class is in libraries/<name>.php, except those of other projects (SimplePie has its own loader).
spl_autoload_register(static function (string $class): void {
    $file = __DIR__ . '/libraries/' . match ($class) {
        'Readability' => 'readability/Readability',
        'Text_LanguageDetect' => 'language-detect/LanguageDetect',
        default => $class,
    } . '.php';
    if (is_file($file)) {
        require $file;
    }
});
require __DIR__ . '/libraries/simplepie/autoloader.php';
require __DIR__ . '/config.php';
