<?php
declare(strict_types=1);

/** Guesses the language of a text. */
final class LanguageGuess
{
    /** It loads its model (335 KiB) once. */
    private static ?Text_LanguageDetect $detector = null;

    /** @return ?string an ISO 639-1 code, such as "en" */
    public static function of(string $text): ?string
    {
        try {
            if (self::$detector === null) {
                self::$detector = new Text_LanguageDetect();
                self::$detector->setNameMode(2); // ISO 639-1
            }
            $found = $text === '' ? [] : self::$detector->detect($text, 1);
        } catch (Exception) {
            return null;
        }
        return is_array($found) && $found !== [] ? (string)array_key_first($found) : null;
    }
}
