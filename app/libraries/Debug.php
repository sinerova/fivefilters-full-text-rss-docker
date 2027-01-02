<?php
declare(strict_types=1);

/** What &debug shows: each step, in place of the feed. */
final class Debug
{
    public static bool $on = false;

    public static function log(string $message): void
    {
        if (!self::$on) {
            return;
        }
        echo "* $message\n";
        if (ob_get_level() > 0) {
            ob_flush();
        }
        flush();
    }
}
