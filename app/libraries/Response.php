<?php
declare(strict_types=1);

/** An HTTP response, after redirects. */
final readonly class Response
{
    /** @param string $headers the final response's status line and headers */
    public function __construct(public string $url, public int $status, public string $headers, public string $body)
    {
    }

    public function isOk(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /** The MIME type in the last Content-Type header, in lower case. */
    public function mime(): ?string
    {
        return self::mimeOf($this->headers);
    }

    public static function mimeOf(string $headers): ?string
    {
        return preg_match_all('!^Content-Type:\s*([-\w]+/[-\w.+]+)!im', $headers, $match) > 0 ? strtolower((string)end($match[1])) : null;
    }
}
