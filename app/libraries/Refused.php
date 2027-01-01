<?php
declare(strict_types=1);

/** Ends the request with a message (HTML) and an HTTP status. */
final class Refused extends Exception
{
    public function __construct(string $message, int $status = 200)
    {
        parent::__construct($message, $status);
    }
}
